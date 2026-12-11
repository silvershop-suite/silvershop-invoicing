<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShippedNotInvoicedReport;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * The date of supply (article 226(7) of Directive 2006/112/EC; article 35a(1)(g) Wet OB): printed when it is not the date of the
 * invoice. The profile's `issue_on` says when an invoice is made by itself, and the report "Shipped, not yet invoiced" has the
 * last day for it (Netherlands: the 15th of the month after the supply, article 34g Wet OB).
 */
class SupplyDateTest extends SapphireTest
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

    /**
     * Invoiced at the payment: the same day, so not printed.
     */
    public function testNotPrintedOnTheDayOfTheInvoice(): void
    {
        $this->dutchShop();
        $order = $this->mugs();
        $this->purchase($order, 50);
        [$invoice] = $this->invoices($order);

        $this->assertSame(['2026-12-10', 'payment'], [$invoice->SupplyDate, $invoice->SupplyDateType]);
        $this->assertFalse($invoice->ShowSupplyDate());
        $this->assertStringNotContainsString('Date of', $this->page($invoice));
    }

    /**
     * Sent on 1 December, invoiced by hand on the 10th.
     */
    public function testPrintedWhenSentBefore(): void
    {
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Dispatched" = ? WHERE "ID" = ?', ['2026-12-01 15:30:00', $order->ID]);
        $invoice = InvoiceService::invoiceForOrder($this->reload($order));

        $this->assertSame(['2026-12-01', 'delivery'], [$invoice->SupplyDate, $invoice->SupplyDateType]);
        $this->assertStringContainsString('<p class="doc__ref">Date of supply Dec 1, 2026</p>', $this->page($invoice));
    }

    public function testStaffCanFillItIn(): void
    {
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);
        $draft->doIssue(['SupplyDate' => '2026-11-28']);

        $this->assertStringContainsString('<p class="doc__ref">Date of supply Nov 28, 2026</p>', $this->page($this->reload($draft)));
    }

    /**
     * issue_on: dispatch. The payment makes no invoice; sending the order does, with the date of supply. An order with nothing
     * to send is invoiced at the payment.
     */
    public function testInvoiceWhenTheOrderIsSent(): void
    {
        $this->dutchShop();
        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['issue_on' => 'dispatch']]);
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->assertSame([], $this->invoices($order));
        $this->assertSame([], \SilverShop\Invoicing\InvoicesToCheckReport::orderIDs(), 'not a problem: it waits for dispatch');

        $order = $this->reload($order);
        $order->Status = 'Sent';
        $order->write();
        [$invoice] = $this->invoices($order);
        $this->assertSame('2026-12-10 12:00:00', (string) $this->reload($order)->Dispatched);
        $this->assertSame(['2026-12-10', 'delivery'], [$invoice->SupplyDate, $invoice->SupplyDateType]);

        $this->useTestDecider();
        TestTaxDecider::$categories = ['EBOOK' => [null, true]];
        $download = $this->sale(['Ebook' => [12.5, 1, 0.09]]);
        $this->purchase($download, 12.5);
        $this->assertCount(1, $this->invoices($download), 'nothing to send: at the payment');
    }

    /**
     * The setting under Settings → Shop → Invoicing wins over the profile.
     */
    public function testTheSettingWinsOverTheProfile(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'dispatch']);
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->assertSame([], $this->invoices($order), 'the setting says dispatch');

        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['issue_on' => 'dispatch']]);
        $this->dutchShop(['InvoiceIssueOn' => 'payment']);
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->assertCount(1, $this->invoices($order), 'the setting says payment');
        $this->assertSame('dispatch', CountryProfile::current()->profileIssueOn());
    }

    public function testShippedNotInvoicedReport(): void
    {
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $late = $this->mugs();
        $recent = $this->mugs();
        $invoiced = $this->mugs();
        foreach ([[$late, '2026-10-03 09:00:00'], [$recent, '2026-11-20 09:00:00'], [$invoiced, '2026-11-21 09:00:00']] as [$order, $sent]) {
            DB::prepared_query('UPDATE "SilverShop_Order" SET "Dispatched" = ?, "Status" = ? WHERE "ID" = ?', [$sent, 'Sent', $order->ID]);
        }
        InvoiceService::invoiceForOrder($this->reload($invoiced));

        $rows = [];
        foreach (ShippedNotInvoicedReport::create()->sourceRecords() as $row) {
            $rows[$row->Reference] = [$row->Sent, $row->InvoiceBy, $row->Late, $row->NotInvoiced];
        }
        $this->assertSame([
            'ORDER-' . $late->ID => ['2026-10-03', '2026-11-15', 'Late', '$50.00'],
            'ORDER-' . $recent->ID => ['2026-11-20', '2026-12-15', '', '$50.00'],
        ], $rows);
    }
}
