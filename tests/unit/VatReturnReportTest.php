<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\TaxClass;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Gap 7 of the invoicing plan: silvershop-suite/vat-compliance's "VAT by rate" from the documents: per period, per category and
 * rate, the amount without VAT and the VAT, of the invoices minus the credit memos by date of issue, with the box of the Dutch
 * return (1a, 1b, 1e, 3a, 3b; Belastingdienst, Toelichting bij de btw-aangifte 2026). And the list for the ICP return.
 */
class VatReturnReportTest extends SapphireTest
{
    use LegalTestHelpers;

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

    private const ICP = 'SilverShop\\VatCompliance\\Report\\IntraCommunitySuppliesReport';

    public function testInvoicesMinusCreditMemosPerBox(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->documents();
        $class = self::REPORT;

        $this->assertSame([
            ['2026-Q3', '1a', '21%', '41.32', '8.68', ''],
            ['2026-Q4', '1a', '21%', '24.80', '5.20', ''],
            ['2026-Q4', '1e', '0%', '6.00', '0.00', ''],
            ['2026-Q4', '3a', 'Export, 0% (article 146 Directive 2006/112/EC)', '121.00', '0.00', ''],
            ['2026-Q4', '3b', 'Reverse charge', '10.00', '0.00', ''],
            ['2026-Q4', '3b', 'Intra-Community supply, article 138(1) Directive 2006/112/EC', '110.00', '0.00', ''],
            ['2026-Q4', '', 'Exempt from VAT', '100.00', '0.00', 'Exempt: not in the return.'],
        ], $this->rows((new $class())->sourceRecords([])));

        $months = $this->rows((new $class())->sourceRecords(['Period' => 'month', 'StartDate' => '2026-10-01']));
        $this->assertSame(['2026-12'], array_values(array_unique(array_column($months, 0))));
        $this->assertCount(6, $months);
    }

    public function testIntraCommunitySuppliesList(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->documents();
        $class = self::ICP;
        $rows = [];
        foreach ((new $class())->sourceRecords([]) as $row) {
            $rows[] = [$row->Period, $row->Country, $row->VATNumber, $row->Goods, $row->Services, $row->Unknown];
        }

        $this->assertSame([
            ['2026-Q4', 'BE', 'BE0123456789', '110.00', '0.00', '0.00'],
            ['2026-Q4', 'DE', 'DE123456789', '0.00', '10.00', '0.00'],
        ], $rows);
    }

    /**
     * Q3: mugs. Q4: books and mugs with shipping (and a credit memo for the book and the shipping), goods to Belgium, a download
     * to Germany, an export to Switzerland, a newspaper at 0% and an exempt course.
     */
    private function documents(): void
    {
        $this->dutchShop();
        DBDatetime::set_mock_now('2026-09-15 10:00:00');
        InvoiceService::invoiceForOrder($this->mugs());
        DBDatetime::set_mock_now('2026-12-10 12:00:00');

        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]);
        $invoice = InvoiceService::invoiceForOrder($order);
        CreditMemoService::creditMemoForItems($invoice, [$this->item($order, 'Book')->ID => 1], null, true, true);

        InvoiceService::invoiceForOrder($this->euSale(['Lamp' => [121, 1, 0.21]], ['Shipping' => 12.1], 'BE', 'BE0123456789'));
        InvoiceService::invoiceForOrder($this->euSale(['Ebook' => [12.1, 1, 0.21]], [], 'DE', 'DE123456789', ['Ebook']));
        InvoiceService::invoiceForOrder($this->euSale(['Chair' => [121, 1, 0.21]], [], 'CH', ''));

        $order = $this->sale(['Newspaper' => [3, 2], 'Course' => [100, 1]]);
        foreach (['Newspaper' => ['zero', ''], 'Course' => ['exempt', 'Article 11(1)(o) Wet OB']] as $title => [$kind, $text]) {
            $class = TaxClass::create(['Title' => $title, 'Rate' => 0]);
            $class->VatCategory = $kind;
            $class->VatExemptionText = $text;
            $class->write();
            $product = $this->item($order, $title)->Buyable();
            $product->TaxClassID = $class->ID;
            $product->write();
            $product->publishRecursive();
        }
        InvoiceService::invoiceForOrder($order);
    }

    /**
     * @return list<list<string>>
     */
    private function rows(iterable $records): array
    {
        $rows = [];
        foreach ($records as $row) {
            $rows[] = [$row->Period, $row->Box, $row->What, $row->Net, $row->Vat, $row->Note];
        }

        return $rows;
    }
}
