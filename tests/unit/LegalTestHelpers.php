<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\Tax\TaxDecider;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Model\TaxClass;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * A Dutch shop with all its details, orders with an address, the VAT table as rows of text, and the profile settings of phase A
 * of the invoicing plan (2026-12).
 */
trait LegalTestHelpers
{
    use AmountTestHelpers {
        tearDown as private tearDownAmounts;
    }

    protected function tearDown(): void
    {
        RatedCostTestExtension::$rates = [];
        if (class_exists('SilverShop\\Invoicing\\Tax\\ProductTaxClassDecider')) {
            TestTaxDecider::$categories = [];
        }
        $this->tearDownAmounts();
    }

    /**
     * A shop in the Netherlands, with what an invoice needs. With silvershop-suite/store-profile the details are there.
     *
     * @param array<string, mixed> $settings
     */
    private function dutchShop(array $settings = []): void
    {
        $this->shop($settings + [
            'InvoiceSellerCountry' => 'NL',
            'InvoiceSellerName' => 'Old Shop B.V.',
            'InvoiceVatNumber' => 'NL000000000B01',
            'InvoiceRegistrationNumber' => '11111111',
        ] + (SiteConfig::singleton()->hasField('StoreCountryCode') ? [
            'ShopName' => 'Old Shop',
            'LegalName' => 'Old Shop B.V.',
            'VatNumber' => 'NL000000000B01',
            'RegistrationNumber' => '11111111',
            'StoreStreet' => 'Old Street 1',
            'StorePostcode' => '1000 AA',
            'StoreCity' => 'Oldtown',
            'StoreCountryCode' => 'NL',
        ] : []));
        // The shipping costs of these tests.
        Config::modify()->merge(CountryProfile::class, 'profiles', [
            'generic' => ['ancillary_modifiers' => [NamedTestModifier::class => true]],
        ]);
    }

    /**
     * The order gets an address (and optionally a company and a VAT number of silvershop-suite/vat-compliance).
     */
    private function withAddress(Order $order, string $country = 'NL', string $company = '', string $vatNumber = ''): Order
    {
        $address = Address::create([
            'FirstName' => 'Anna',
            'Surname' => 'Old',
            'Company' => $company,
            'Address' => 'Customer Street 1',
            'City' => 'Customertown',
            'PostalCode' => ['NL' => '1011 AB', 'BE' => '2000', 'DE' => '10115', 'CH' => '8001', 'FR' => '69002', 'LU' => '1660',
                'AT' => '1010'][$country] ?? '12345',
            // Core requires a state, whatever the country (silvershop-suite/address-formats makes that per country).
            'State' => ['NL' => 'Noord-Holland', 'BE' => 'Antwerpen', 'DE' => 'Berlin', 'CH' => 'Zürich', 'FR' => 'Rhône',
                'LU' => 'Luxembourg', 'AT' => 'Wien'][$country] ?? 'Region',
            'Country' => $country,
        ]);
        if ($address->hasField('HouseNumber')) {
            // silvershop-suite/address-formats (with silvershop-suite/store-profile) asks for it in these countries.
            $address->HouseNumber = '1';
        }
        $address->write();
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "ShippingAddressID" = ?, "BillingAddressID" = ? WHERE "ID" = ?',
            [$address->ID, $address->ID, $order->ID]
        );
        if ($vatNumber !== '' && $order->hasField('VATNumber')) {
            DB::prepared_query(
                'UPDATE "SilverShop_Order" SET "VATNumber" = ?, "VATNumberStatus" = ?, "IsBusiness" = 1 WHERE "ID" = ?',
                [$vatNumber, 'valid', $order->ID]
            );
        }

        return $this->reload($order);
    }

    /**
     * An order of a business in another country (silvershop-suite/vat-compliance): its VAT number as VIES confirmed it, the
     * delivery address, and the reverse-charge line of the checkout with what it takes off.
     *
     * @param array<string, array{float|int, float|int, 2?: float}> $items
     * @param array<string, float> $modifiers
     * @param list<string> $services titles of products that are services
     */
    private function euSale(array $items, array $modifiers, string $country, string $vatNumber, array $services = []): Order
    {
        $order = $this->sale($items, $modifiers);
        foreach ($services as $title) {
            $product = $this->item($order, $title)->Buyable();
            $class = TaxClass::create(['Title' => 'Services ' . $title, 'Rate' => $product->getTaxRate()]);
            $class->SupplyKind = 'services';
            $class->write();
            $product->TaxClassID = $class->ID;
            $product->write();
            $product->publishRecursive();
        }
        $order = $this->withAddress($order, $country, $vatNumber !== '' ? 'Kunde GmbH' : '', $vatNumber);
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "VATNumberRequestIdentifier" = ?, "VATNumberCheckedAt" = ? WHERE "ID" = ?',
            ['WAPIAAAAZD4kmcrL', '2026-12-09 14:02:00', $order->ID]
        );
        $order = $this->reload($order);
        $isReversed = $order->hasReverseCharge();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "ReverseCharge" = ? WHERE "ID" = ?', [(int) $isReversed, $order->ID]);
        $order = $this->reload($order);
        if ($isReversed) {
            $class = 'SilverShop\\VatCompliance\\Modifier\\ReverseChargeModifier';
            $line = $class::create(['OrderID' => $order->ID, 'Sort' => $order->Modifiers()->count() + 1]);
            $line->Amount = $line->value(0);
            $line->write();
            DB::prepared_query('UPDATE "SilverShop_Order" SET "Total" = "Total" - ? WHERE "ID" = ?', [$line->Amount, $order->ID]);
        }

        return $this->reload($order);
    }

    private function useTestDecider(): void
    {
        Injector::inst()->registerService(new TestTaxDecider(), TaxDecider::class);
    }

    private function taxClass(string $title, float $rate, string $kind = 'standard', string $text = ''): TaxClass
    {
        $class = TaxClass::create(['Title' => $title, 'Rate' => $rate]);
        $class->VatCategory = $kind;
        $class->VatExemptionText = $text;
        $class->write();

        return $class;
    }

    /**
     * The rows of the VAT table: label (with its note) => [without VAT, VAT], '=' => the totals, and 'texts' => the texts
     * without VAT (margin scheme, small business scheme).
     *
     * @return array<string, mixed>
     */
    private function rowsOf(ShopInvoice|ShopCreditMemo $document): array
    {
        $table = $document->VatTable();
        $this->assertNotNull($table, 'There is a VAT table');
        $money = static fn ($amount): string => number_format((float) $amount->getValue(), 2, '.', '');
        $rows = [];
        foreach ($table->Rows as $row) {
            $rows[trim($row->Rate . ' ' . $row->Note)] = [$money($row->Net), $money($row->Vat)];
        }
        // Before 1.4 a table always had rows.
        if (!$table->hasField('HasRows') || $table->HasRows) {
            $rows['='] = [$money($table->Net), $money($table->Vat)];
        }
        foreach ($table->Notes ?? [] as $note) {
            $rows['texts'][$note->Text] = $money($note->Amount);
        }

        return $rows;
    }

    /**
     * The VAT summary lines of a document: rate => VAT.
     *
     * @return array<string, string>
     */
    private function summaryOf(ShopInvoice|ShopCreditMemo $document): array
    {
        $summary = [];
        foreach ($document->Lines()->filter('Kind', 'Tax') as $line) {
            $summary[$line->Title] = number_format((float) $line->Amount, 2, '.', '');
        }

        return $summary;
    }

    /**
     * The page as it is given, with all white space as one space.
     */
    private function page(ShopInvoice|ShopCreditMemo $document): string
    {
        return (string) preg_replace('/\s+/', ' ', $document->DocumentPage());
    }

    private function requireModule(string $name): void
    {
        if (!ModuleLoader::inst()->getManifest()->moduleExists($name)) {
            $this->markTestSkipped($name . ' is not installed');
        }
    }
}
