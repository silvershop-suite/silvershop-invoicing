<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Core\Config\Config;
use SilverStripe\i18n\i18n;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * A shop in Belgium, Germany, France, Luxembourg or Austria with what an invoice there needs, for phase B of the invoicing plan
 * (2026-12). With silvershop-suite/store-profile the details are in the store profile too.
 */
trait CountryTestHelpers
{
    use LegalTestHelpers {
        tearDown as private tearDownLegal;
    }

    protected function tearDown(): void
    {
        i18n::set_locale('en_US');
        $this->tearDownLegal();
    }

    /**
     * Legal name, VAT number, registration number, street, postcode, city.
     */
    private const SELLERS = [
        'BE' => ['Koffie Antwerpen BV', 'BE0123456749', '0123.456.749', 'Meir 1', '2000', 'Antwerpen'],
        'DE' => ['Röstkontor Berlin GmbH', 'DE123456789', 'HRB 12345 B', 'Torstraße 1', '10119', 'Berlin'],
        'FR' => ['Torréfaction Lyon SAS', 'FR12345678901', '345 678 901', 'Rue de la République 1', '69002', 'Lyon'],
        'LU' => ['Café Luxembourg SARL', 'LU12345678', 'B123456', 'Grand-Rue 1', '1660', 'Luxembourg'],
        'AT' => ['Kaffeerösterei Wien GmbH', 'ATU12345678', '123456a', 'Graben 1', '1010', 'Wien'],
        'NL' => ['Old Shop B.V.', 'NL000000000B01', '11111111', 'Old Street 1', '1000 AA', 'Oldtown'],
        'US' => ['Old Shop Inc.', '', '', 'Main Street 1', '10001', 'New York'],
    ];

    /**
     * @param array<string, mixed> $settings
     */
    private function countryShop(string $country, array $settings = []): void
    {
        [$name, $vat, $registration, $street, $postcode, $city] = self::SELLERS[$country];
        // Without silvershop-suite/store-profile (1.3) the settings of the store profile aren't there.
        $settings = array_filter(
            $settings,
            static fn (string $field): bool => SiteConfig::singleton()->hasField($field),
            ARRAY_FILTER_USE_KEY
        );
        $this->dutchShop($settings + [
            'InvoiceSellerCountry' => $country,
            'InvoiceSellerName' => $name,
            'InvoiceSellerAddress' => $street . "\n" . $postcode . ' ' . $city,
            'InvoiceVatNumber' => $vat,
            'InvoiceRegistrationNumber' => $registration,
        ] + (SiteConfig::singleton()->hasField('StoreCountryCode') ? [
            'ShopName' => $name,
            'LegalName' => $name,
            'VatNumber' => $vat,
            'RegistrationNumber' => $registration,
            'StoreStreet' => $street,
            'StorePostcode' => $postcode,
            'StoreCity' => $city,
            'StoreCountryCode' => $country,
        ] : []));
    }

    /**
     * Documents in this language from now on.
     */
    private function inLanguage(string $locale): void
    {
        Config::modify()->set(i18n::class, 'default_locale', $locale);
        i18n::set_locale($locale);
    }

    /**
     * The issued credit memo for one of a product.
     */
    private function creditOne(ShopInvoice $invoice, string $title): ShopCreditMemo
    {
        $memo = CreditMemoService::creditMemoForItems(
            $invoice,
            [$this->item($invoice->Order(), $title)->ID => 1],
            null,
            true
        );
        $this->assertNotNull($memo);
        $this->assertTrue($memo->isIssued(), (string) $memo->IssueProblem);

        return $memo;
    }
}
