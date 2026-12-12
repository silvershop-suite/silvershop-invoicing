<?php

namespace SilverShop\Invoicing\Check;

use SilverShop\Invoicing\Amount;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\Tax\ProductTaxClassDecider;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverStripe\ORM\FieldType\DBDate;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The default {@link DocumentValidator}: what the country profile asks of a document.
 *
 * Errors:
 * - details of the shop that the profile requires (`required_seller_fields`: LegalName, Address, VatNumber,
 *   RegistrationNumber). The VAT number must have the format of the shop's country when silvershop-suite/vat-compliance
 *   knows it. Not with the small business scheme. With `tax_number_instead_of_vat` (Germany) a tax number will do instead,
 *   except for an intra-Community supply or reverse charge.
 * - for a business customer, its address (`required_buyer_fields`: Address).
 * - an intra-Community supply or reverse charge without the customer's VAT number.
 * - a credit memo that refers to no invoice: the number and date of the original invoice.
 *
 * Warnings:
 * - details of the shop that the profile recommends (`recommended_seller_fields`), such as the bank account in Belgium;
 * - for a business customer without a VAT number, an invoice above the profile's `buyer_vat_threshold` (Austria: 10,000 with
 *   VAT);
 * - an invoice that has to print its date of supply (`supply_date: always`) while it isn't known: the order is neither sent nor
 *   paid;
 * - a document to a business with a VAT number of the shop's own country, where that has to be a structured e-invoice
 *   (`domestic_business_einvoice`, Belgium): the PDF is not the legal invoice;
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

    /** The company details of silvershop-suite/store-profile 1.3. */
    private const COMPANY_DETAILS = [
        'LegalForm', 'RegisteredOffice', 'RegisterCourt', 'Directors', 'ShareCapital', 'BankAccount',
    ];

    public function check(ShopInvoice|ShopCreditMemo $document): DocumentCheck
    {
        $profile = CountryProfile::current();
        $check = $this->checkSeller($profile)
            ->merge($this->recommendSeller($profile))
            ->merge($this->checkBuyer($document, $profile))
            ->merge($this->checkSupplyDate($document, $profile))
            ->merge($this->checkEInvoice($document, $profile))
            ->merge($this->checkReference($document))
            ->merge($this->checkVat($document, $profile));
        $document->extend('updateDocumentCheck', $check, $document);

        return $check;
    }

    private function checkSeller(CountryProfile $profile): DocumentCheck
    {
        $check = new DocumentCheck();
        $labels = $this->sellerLabels();
        $values = $this->sellerValues();
        $missing = [];
        $taxNumber = trim((string) SiteConfig::current_site_config()->InvoiceTaxNumberOrDefault());
        $isTaxNumberEnough = (bool) $profile->get('tax_number_instead_of_vat');
        foreach ($profile->enabled('required_seller_fields') as $field) {
            if ($field === 'VatNumber' && ($profile->isSmallBusiness() || ($isTaxNumberEnough && $taxNumber !== ''))) {
                continue;
            }
            if (isset($values[$field], $labels[$field]) && trim($values[$field]) === '') {
                $missing[] = $field === 'VatNumber' && $isTaxNumberEnough
                    ? _t(self::class . '.VAT_OR_TAX_NUMBER', 'the VAT number or the tax number of the shop')
                    : $labels[$field];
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

    /**
     * What the profile recommends: a warning, which doesn't stop the document. The company details come from
     * silvershop-suite/store-profile 1.3.
     */
    private function recommendSeller(CountryProfile $profile): DocumentCheck
    {
        $labels = $this->sellerLabels();
        $values = $this->sellerValues();
        $missing = [];
        $config = SiteConfig::current_site_config();
        foreach ($profile->enabled('recommended_seller_fields') as $field) {
            // A company detail of the store profile only when it is installed (1.3): else there is no field for it.
            $isThere = !in_array($field, self::COMPANY_DETAILS, true) || $config->hasField($field);
            if ($isThere && isset($labels[$field]) && trim($values[$field] ?? '') === '') {
                $missing[] = $labels[$field];
            }
        }

        return $missing ? new DocumentCheck([], [_t(
            self::class . '.SELLER_RECOMMENDED',
            'The rules of {country} ask for {missing} on documents. Fill it in under Settings → Shop.',
            ['country' => (string) $profile->country(), 'missing' => implode(', ', $missing)]
        )]) : new DocumentCheck();
    }

    /**
     * What each detail of the shop is called in a message.
     *
     * @return array<string, string>
     */
    private function sellerLabels(): array
    {
        return [
            'LegalName' => _t(self::class . '.LEGAL_NAME', 'the legal name of the shop'),
            'Address' => _t(self::class . '.ADDRESS', 'the address of the shop'),
            'VatNumber' => _t(self::class . '.VAT_NUMBER', 'the VAT number of the shop'),
            'RegistrationNumber' => _t(self::class . '.REGISTRATION', 'the registration number of the shop ({label})', [
                'label' => (string) SiteConfig::current_site_config()->InvoiceRegistrationLabel(),
            ]),
            'LegalForm' => _t(self::class . '.LEGAL_FORM', 'the legal form'),
            'RegisteredOffice' => _t(self::class . '.SEAT', 'the registered office'),
            'RegisterCourt' => _t(self::class . '.COURT', 'the register court'),
            'Directors' => _t(self::class . '.DIRECTORS', 'the managing directors'),
            'ShareCapital' => _t(self::class . '.CAPITAL', 'the share capital'),
            'BankAccount' => _t(self::class . '.BANK_ACCOUNT', 'the bank account'),
        ];
    }

    /**
     * The details of the shop: of the store profile when installed, else of the settings of this module. The company details
     * only with silvershop-suite/store-profile 1.3.
     *
     * @return array<string, string>
     */
    private function sellerValues(): array
    {
        $config = SiteConfig::current_site_config();
        $values = [
            'LegalName' => (string) $config->InvoiceSellerLegalName(),
            'Address' => $config->InvoiceSellerHasAddress() ? 'yes' : '',
            'VatNumber' => (string) $config->InvoiceVatNumberOrDefault(),
            'RegistrationNumber' => (string) $config->InvoiceRegistrationNumberOrDefault(),
        ];
        foreach (self::COMPANY_DETAILS as $field) {
            $values[$field] = $config->hasField($field) ? (string) $config->getField($field) : '';
        }

        return $values;
    }

    /**
     * An invoice that has to print its date of supply while nobody knows it yet.
     */
    private function checkSupplyDate(ShopInvoice|ShopCreditMemo $document, CountryProfile $profile): DocumentCheck
    {
        $isKnown = !$document instanceof ShopInvoice || $document->SupplyDate || $document->expectedSupplyDate();
        if ($isKnown || !$profile->showsSupplyDateAlways()) {
            return new DocumentCheck();
        }

        return new DocumentCheck([], [_t(
            self::class . '.SUPPLY_DATE',
            'The rules of {country} ask for the date of supply on every invoice, and it isn\'t known yet: the order is not '
            . 'sent or paid. Fill in the date of supply.',
            ['country' => (string) $profile->country()]
        )]);
    }

    /**
     * A business with a VAT number of the shop's own country has to get a structured e-invoice from the date in the profile
     * (`domestic_business_einvoice`). This module makes PDFs: the PDF is then not the legal invoice. For staff only.
     */
    private function checkEInvoice(ShopInvoice|ShopCreditMemo $document, CountryProfile $profile): DocumentCheck
    {
        $rule = (array) $profile->get('domestic_business_einvoice', []);
        $from = trim((string) ($rule['from'] ?? ''));
        $country = (string) $profile->country();
        $date = date('Y-m-d', strtotime((string) ($document->Issued ?: DBDatetime::now()->getValue())));
        $prefix = strtoupper(substr((string) preg_replace('/[^A-Za-z0-9]/', '', (string) $document->BuyerVat()), 0, 2));
        $buyerCountry = $prefix === 'EL' ? 'GR' : $prefix;
        if ($from === '' || $country === '' || $date < $from || $buyerCountry !== $country) {
            return new DocumentCheck();
        }
        $injection = ['country' => $country, 'date' => DBDate::create()->setValue($from)->Nice()];
        $text = CountryProfile::text((string) ($rule['text'] ?? ''), $injection);

        return new DocumentCheck([], [$text !== '' ? $text : _t(
            self::class . '.EINVOICE',
            'Since {date} a document to a business with a VAT number of {country} has to be a structured e-invoice. This PDF is '
            . 'not the legal invoice: send an e-invoice as well.',
            $injection
        )]);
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
        $isReversed = DocumentVat::hasReversedCategory($document->Lines());
        $sellerVat = trim((string) SiteConfig::current_site_config()->InvoiceVatNumberOrDefault());
        if ($isReversed && $sellerVat === '' && $profile->get('tax_number_instead_of_vat')) {
            // Article 226(3) and (4): both VAT numbers. A tax number is not enough here.
            $check = $check->withError(_t(
                self::class . '.SELLER_VAT_REVERSED',
                'An intra-Community supply or reverse charge needs the VAT number of the shop on the document, a tax number is not '
                . 'enough. Fill in the VAT number under Settings → Shop.'
            ));
        }
        if ($isReversed && trim((string) $document->BuyerVat()) === '') {
            $check = $check->withError(_t(
                self::class . '.BUYER_VAT',
                'The customer pays the VAT (intra-Community supply or reverse charge), so the document needs its VAT number.'
            ));
        }
        $threshold = (float) $profile->get('buyer_vat_threshold', 0);
        $isAbove = $threshold > 0 && Amount::cents($document->Total) > Amount::cents($threshold);
        $hasNoVat = trim((string) $document->BuyerVat()) === '';
        if ($document instanceof ShopInvoice && $isAbove && $hasNoVat && $document->IsBusinessBuyer()) {
            $check = $check->withWarning(_t(
                self::class . '.BUYER_VAT_THRESHOLD',
                'This invoice to a business is more than {amount}, so the rules of {country} ask for the customer\'s VAT number '
                . 'on it. Add it to the order, unless the customer has none.',
                ['amount' => Amount::nice($threshold), 'country' => (string) $profile->country()]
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
