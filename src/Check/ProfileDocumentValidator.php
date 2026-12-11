<?php

namespace SilverShop\Invoicing\Check;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\Tax\ProductTaxClassDecider;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The default {@link DocumentValidator}: what the country profile asks of a document.
 *
 * Errors:
 * - details of the shop that the profile requires (`required_seller_fields`: LegalName, Address, VatNumber,
 *   RegistrationNumber). The VAT number must have the format of the shop's country when silvershop-suite/vat-compliance
 *   knows it. Not with the small business scheme.
 * - for a business customer, its address (`required_buyer_fields`: Address).
 * - an intra-Community supply or reverse charge without the customer's VAT number.
 * - a credit memo that refers to no invoice: the number and date of the original invoice.
 *
 * Warnings:
 * - the small business scheme is on while a product still has a tax class with a rate, or VAT is added to the prices;
 * - a tax modifier added VAT that doesn't fit the rates of the document, such as none on shipping that follows the goods.
 *
 * An extension can add its own with `updateDocumentCheck(DocumentCheck &$check, $document)`.
 */
class ProfileDocumentValidator implements DocumentValidator
{
    /** silvershop-suite/vat-compliance, when installed. */
    private const VAT_NUMBER = 'SilverShop\\VatCompliance\\Vat\\VatNumber';

    private const VAT_FORMAT = 'SilverShop\\VatCompliance\\Vat\\VatNumberFormat';

    public function check(ShopInvoice|ShopCreditMemo $document): DocumentCheck
    {
        $profile = CountryProfile::current();
        $check = $this->checkSeller($profile)
            ->merge($this->checkBuyer($document, $profile))
            ->merge($this->checkReference($document))
            ->merge($this->checkVat($document, $profile));
        $document->extend('updateDocumentCheck', $check, $document);

        return $check;
    }

    private function checkSeller(CountryProfile $profile): DocumentCheck
    {
        $check = new DocumentCheck();
        $config = SiteConfig::current_site_config();
        $labels = [
            'LegalName' => _t(self::class . '.LEGAL_NAME', 'the legal name of the shop'),
            'Address' => _t(self::class . '.ADDRESS', 'the address of the shop'),
            'VatNumber' => _t(self::class . '.VAT_NUMBER', 'the VAT number of the shop'),
            'RegistrationNumber' => _t(self::class . '.REGISTRATION', 'the registration number of the shop ({label})', [
                'label' => (string) $config->InvoiceRegistrationLabel(),
            ]),
        ];
        $values = [
            'LegalName' => (string) $config->InvoiceSellerLegalName(),
            'Address' => $config->InvoiceSellerHasAddress() ? 'yes' : '',
            'VatNumber' => (string) $config->InvoiceVatNumberOrDefault(),
            'RegistrationNumber' => (string) $config->InvoiceRegistrationNumberOrDefault(),
        ];
        $missing = [];
        foreach ($profile->enabled('required_seller_fields') as $field) {
            if ($field === 'VatNumber' && $profile->isSmallBusiness()) {
                continue;
            }
            if (isset($values[$field]) && trim($values[$field]) === '') {
                $missing[] = $labels[$field];
            }
        }
        if ($missing) {
            $check = $check->withError(_t(
                self::class . '.SELLER_MISSING',
                'Fill in {missing} first, under Settings → Shop.',
                ['missing' => implode(', ', $missing)]
            ));
        }

        $vat = trim($values['VatNumber']);
        $country = (string) $profile->country();
        if ($vat !== '' && $country !== '' && $profile->isEu() && class_exists(self::VAT_FORMAT)) {
            $class = self::VAT_NUMBER;
            $format = self::VAT_FORMAT;
            $number = $class::parse($vat);
            $isRight = $number && $number->country() === $class::prefix($country) && $format::matches($number);
            if (!$isRight) {
                $check = $check->withError(_t(
                    self::class . '.SELLER_VAT_FORMAT',
                    'The VAT number of the shop, {number}, does not look like a VAT number of {country} (e.g. {example}).',
                    ['number' => $vat, 'country' => $country, 'example' => $format::example($country)]
                ));
            }
        }

        return $check;
    }

    private function checkBuyer(ShopInvoice|ShopCreditMemo $document, CountryProfile $profile): DocumentCheck
    {
        $check = new DocumentCheck();
        $required = $profile->enabled('required_buyer_fields');
        if (in_array('Address', $required, true) && $document->IsBusinessBuyer() && !$document->HasBuyerAddress()) {
            $check = $check->withError(_t(
                self::class . '.BUYER_ADDRESS',
                'The customer is a business, so the document needs its address. Add it to the order first.'
            ));
        }
        if (DocumentVat::hasReversedCategory($document->Lines()) && trim((string) $document->BuyerVat()) === '') {
            $check = $check->withError(_t(
                self::class . '.BUYER_VAT',
                'The customer pays the VAT (intra-Community supply or reverse charge), so the document needs its VAT number.'
            ));
        }

        return $check;
    }

    private function checkReference(ShopInvoice|ShopCreditMemo $document): DocumentCheck
    {
        if (!$document instanceof ShopCreditMemo || $document->InvoiceID || $document->hasOriginalInvoice()) {
            return new DocumentCheck();
        }

        return new DocumentCheck([_t(
            self::class . '.NO_REFERENCE',
            'This order has no invoice in this module. Fill in the number and the date of the invoice this credit memo '
            . 'corrects, then issue it.'
        )]);
    }

    private function checkVat(ShopInvoice|ShopCreditMemo $document, CountryProfile $profile): DocumentCheck
    {
        $check = new DocumentCheck();
        $lines = $document->Lines()->toArray();
        if ($profile->isSmallBusiness()) {
            $rated = [];
            foreach ($document->ItemLines() as $line) {
                $item = $line->OrderItem();
                $buyable = $item->exists() && $item->hasMethod('Buyable') ? $item->Buyable() : null;
                $class = ProductTaxClassDecider::taxClassOf($buyable);
                if ($class && (float) $class->Rate > 0) {
                    $rated[$class->Title] = true;
                }
            }
            $added = array_filter($lines, static fn ($line): bool => DocumentVat::isAddedVat($line));
            if ($rated || $added) {
                $check = $check->withWarning(_t(
                    self::class . '.SMALL_BUSINESS_RATE',
                    'The small business scheme is on, so documents show no VAT. Set the rate of these tax classes to 0% too, so '
                    . 'the checkout charges none: {classes}.',
                    ['classes' => implode(', ', array_keys($rated)) ?: _t(self::class . '.TAX_MODIFIER', 'the VAT on top of the prices')]
                ));
            }
        }
        if (!DocumentVat::addedVatFits($lines)) {
            $check = $check->withWarning(_t(
                self::class . '.ADDED_VAT',
                'The VAT that was charged is not what the rates of this document give, for example because shipping costs '
                . 'were charged without VAT. The document shows what was charged. Check the tax settings of the shop.'
            ));
        }
        foreach ($lines as $line) {
            $hasNoVat = in_array((string) $line->TaxCategory, [VatCategory::ZERO, VatCategory::EXEMPT], true);
            if ($hasNoVat && (float) $line->TaxRate > 0 && !$profile->isSmallBusiness()) {
                $check = $check->withWarning(_t(
                    self::class . '.CATEGORY_RATE',
                    '{title} has a tax class without VAT, but with a rate. Set the rate to 0%.',
                    ['title' => $line->Title]
                ));
            }
        }

        return $check;
    }
}
