<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\DocumentNumberSequence;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Numbering since 1.5: a series per calendar year or per fiscal year (the month it starts), a pattern of the shop's own, and never
 * a number twice. Without settings it is as before: INV-2026-00001, CM-2026-00001.
 */
class NumberingTest extends SapphireTest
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

    public function testAsBefore(): void
    {
        $this->countryShop('BE');
        $invoice = $this->invoiceOn('2026-12-10');
        $memo = $this->creditOne($invoice, 'Mug');

        $this->assertSame(['INV-2026-00001', 'CM-2026-00001'], [$invoice->Number, $memo->Number]);
        $this->assertSame(['CM-2026', 'INV-2026'], DocumentNumberSequence::get()->sort('SeriesKey')->column('SeriesKey'));

        Config::modify()->set(ShopInvoice::class, 'number_series', 'continuous');
        $this->assertSame('INV-00001', $this->invoiceOn('2026-12-11')->Number);
    }

    /**
     * A fiscal year from April to March: an invoice of February 2027 is in the series of 2026.
     */
    public function testFiscalYear(): void
    {
        $this->countryShop('BE');
        Config::modify()->merge(CountryProfile::class, 'profiles', ['BE' => ['number_year_start_month' => 4]]);

        $this->assertSame('INV-2026-00001', $this->invoiceOn('2026-12-10')->Number);
        $this->assertSame('INV-2026-00002', $this->invoiceOn('2027-02-10')->Number);
        $this->assertSame('INV-2027-00001', $this->invoiceOn('2027-04-01')->Number);

        // The shop's own setting wins over the profile's.
        Config::modify()->set(ShopInvoice::class, 'number_year_start_month', 1);
        $this->assertSame('INV-2027-00002', $this->invoiceOn('2027-03-31')->Number);
        $this->assertSame([2026, '2026-27'], ShopInvoice::numberYear('2027-03-31', 4));
        $this->assertSame([2027, '2027'], ShopInvoice::numberYear('2027-03-31', 1));
    }

    /**
     * A pattern of the shop's own: the series starts again when what is around the number changes.
     */
    public function testOwnPattern(): void
    {
        $this->countryShop('DE');
        Config::modify()->set(ShopInvoice::class, 'number_pattern', 'R{number}/{fy}');
        Config::modify()->set(ShopInvoice::class, 'number_year_start_month', 7);
        Config::modify()->set(ShopInvoice::class, 'number_padding', 4);

        $this->assertSame('R0001/2026-27', $this->invoiceOn('2026-12-10')->Number);
        $this->assertSame('R0002/2026-27', $this->invoiceOn('2027-06-30')->Number);
        $this->assertSame('R0001/2027-28', $this->invoiceOn('2027-07-01')->Number);
    }

    /**
     * A number that exists already, from before or from another pattern, is never given again.
     */
    public function testNeverTwice(): void
    {
        $this->countryShop('BE');
        $first = $this->invoiceOn('2026-12-10');
        // As if the counter were lost: the series starts at 1 again.
        DB::prepared_query('DELETE FROM "SilverShop_DocumentNumberSequence"', []);

        $this->assertSame('INV-2026-00001', $first->Number);
        $this->assertSame('INV-2026-00002', $this->invoiceOn('2026-12-11')->Number);
    }

    /**
     * Credit memos in the series of the invoices: give them the same prefix.
     */
    public function testOneSeriesForBoth(): void
    {
        $this->countryShop('FR');
        Config::modify()->set(ShopCreditMemo::class, 'number_prefix', 'INV-');
        $invoice = $this->invoiceOn('2026-12-10');
        $memo = $this->creditOne($invoice, 'Mug');
        $second = $this->invoiceOn('2026-12-10');

        $this->assertSame(['INV-2026-00001', 'INV-2026-00002', 'INV-2026-00003'], [$invoice->Number, $memo->Number, $second->Number]);
    }

    private function invoiceOn(string $date): ShopInvoice
    {
        DBDatetime::set_mock_now($date . ' 12:00:00');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL'));
        $this->assertTrue($invoice->isIssued(), (string) $invoice->IssueProblem);

        return $invoice;
    }
}
