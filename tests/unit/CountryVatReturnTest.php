<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Dev\SapphireTest;

/**
 * silvershop-suite/vat-compliance's "VAT by rate" with the boxes of the Belgian, French and German returns. Belgium and France
 * have boxes of their own for credit notes (BE 49 with the VAT in 64; FR B5 with the VAT in line 21), which get the credit memos
 * as positive amounts. Germany subtracts them in the same Kennzahl.
 */
class CountryVatReturnTest extends SapphireTest
{
    use CountryTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ExclusiveTaxTestModifier::class,
        NamedTestModifier::class,
        TestDetailedOrderItem::class,
    ];

    protected static $required_extensions = [
        ShopInvoiceLine::class => [RatedCostTestExtension::class],
        ShopCreditMemoLine::class => [RatedCostTestExtension::class],
    ];

    private const REPORT = 'SilverShop\\VatCompliance\\Report\\VatByRateReport';

    public function testBelgium(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->countryShop('BE');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress(
            $this->sale(['Coffee' => [12.50, 2, 0.06], 'Mug' => [9.95, 3, 0.21]], ['Shipping' => 6.95]),
            'BE'
        ));
        $this->creditOne($invoice, 'Mug');
        InvoiceService::invoiceForOrder($this->euSale(['Lamp' => [121, 1, 0.21]], ['Shipping' => 12.1], 'DE', 'DE123456789'));
        InvoiceService::invoiceForOrder($this->euSale(['Chair' => [121, 1, 0.21]], [], 'CH', ''));

        $this->assertSame([
            ['2026-Q4', '01', '6%', '26.58', '1.59', '54', ''],
            ['2026-Q4', '03', '21%', '27.79', '5.84', '54', ''],
            ['2026-Q4', '46', 'Intra-Community supply, article 138(1) Directive 2006/112/EC', '110.00', '0.00', '', ''],
            ['2026-Q4', '47', 'Export, 0% (article 146 Directive 2006/112/EC)', '121.00', '0.00', '', ''],
            ['2026-Q4', '49', '21%', '8.22', '1.73', '64', ''],
        ], $this->rows());
        $class = self::REPORT;
        $this->assertArrayHasKey('VatBox', (new $class())->columns());
    }

    public function testFrance(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->countryShop('FR');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress(
            $this->sale(['Coffee' => [7.50, 2, 0.055], 'Mug' => [14.00, 2, 0.20]], ['Shipping' => 5.90]),
            'FR'
        ));
        $this->creditOne($invoice, 'Mug');

        $this->assertSame([
            ['2026-Q4', '08', '20%', '26.53', '5.31', '', ''],
            ['2026-Q4', '09', '5.5%', '16.17', '0.89', '', ''],
            ['2026-Q4', 'B5', '20%', '11.67', '2.33', '21', ''],
        ], $this->rows());
    }

    public function testGermanyAndTheNetherlands(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->countryShop('DE');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress(
            $this->sale(['Coffee' => [8.99, 2, 0.07], 'Mug' => [12.90, 1, 0.19]], ['Shipping' => 4.90]),
            'DE'
        ));
        $this->creditOne($invoice, 'Mug');

        // The credit memo (10.84 and 2.06) is subtracted from Kennzahl 81.
        $this->assertSame([
            ['2026-Q4', '81', '19%', '1.72', '0.33', '', ''],
            ['2026-Q4', '86', '7%', '19.47', '1.36', '', ''],
        ], $this->rows());

        // The Netherlands has no box for the VAT: no column for it, as before.
        $this->countryShop('NL');
        $class = self::REPORT;
        $this->assertArrayNotHasKey('VatBox', (new $class())->columns());
    }

    /**
     * @return list<list<string>>
     */
    private function rows(): array
    {
        $class = self::REPORT;
        $rows = [];
        foreach ((new $class())->sourceRecords([]) as $row) {
            $rows[] = [$row->Period, $row->Box, $row->What, $row->Net, $row->Vat, (string) $row->VatBox, $row->Note];
        }

        return $rows;
    }
}
