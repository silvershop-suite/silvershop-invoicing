<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentLineSnapshotter;
use SilverShop\Invoicing\InvoicesToCheckReport;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\ORM\DB;

/**
 * A shop can find the orders that version 1.2 invoiced twice. The module only says which they are.
 */
class InvoicesToCheckTest extends SapphireTest
{
    use AmountTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [ExclusiveTaxTestModifier::class, NamedTestModifier::class, TestDetailedOrderItem::class];

    public function testOrderThatWasInvoicedTwice(): void
    {
        $this->assertNull(InvoicesToCheckReport::notice());
        $good = $this->mugs();
        $this->purchase($good, 20);
        $this->purchase($good, 30);
        $double = $this->mugs();
        $this->purchase($double, 20);
        $second = $this->invoiceOfVersion12($double, $this->purchase($double, 30)->ID);
        $before = $this->documents();

        $this->assertSame([[
            'Reference' => $double->Reference,
            'Customer' => 'Anna Old',
            'Problem' => '$50.00 too much invoiced',
            'Total' => '$50.00',
            'Invoiced' => '$100.00',
            'Paid' => '$50.00',
            'Invoices' => $this->invoices($double)[0]->Number . ' ($50.00), ' . $second->Number . ' ($50.00)',
        ]], $this->records());
        $this->assertSame($before, $this->documents(), 'it changes nothing');
        $this->assertStringContainsString('invoiced: 1.', (string) InvoicesToCheckReport::notice()->getContent());
        $this->assertStringContainsString('That is $50.00 too much invoiced.', $this->invoicesTab($double));
        $this->assertStringNotContainsString('too much', $this->invoicesTab($good));

        // What the shop does: the button "Cancel invoice" on the second one.
        $this->assertStringContainsString('Issued credit memo', $second->doCancelInvoice());
        $this->assertSame([], $this->records());
        $this->assertNull(InvoicesToCheckReport::notice());
        $this->assertInvoiced($double, 50);
        [$first, $second] = $this->invoices($double);
        $this->assertSame(['Paid', 'Credited'], [$first->PaymentNow(), $second->PaymentNow()]);
    }

    /**
     * A double invoice from before the update doesn't get worse when the customer pays again.
     */
    public function testPaymentForAnOrderThatWasInvoicedTwice(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 20);
        $this->invoiceOfVersion12($order, 0);
        $this->purchase($order, 30);

        $this->assertCount(2, $this->invoices($order));
    }

    public function testOrderThatBecameCheaper(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->changeItem($order, 'Mug', 4);
        $this->changeTotal($order, 40);

        $this->assertSame(['$10.00 too much invoiced'], array_column($this->records(), 'Problem'));
        CreditMemoService::creditMemoForItems($this->invoices($order)[0], [$this->item($order, 'Mug')->ID => 1], null, true);
        $this->assertSame([], $this->records());
    }

    public function testPaidAndNotInvoiced(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->changeItem($order, 'Mug', 3);
        $this->addItem($order, 'Teapot', 30, 1);
        $this->changeTotal($order, 60);
        $this->purchase($order, 10);
        $this->assertSame(['$10.00 paid and not invoiced'], array_column($this->records(), 'Problem'));

        // A shop that invoices by hand does that when it wants.
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $this->assertSame([], $this->records());
    }

    public function testNormalOrdersAreNotListed(): void
    {
        $this->purchase($this->mugs(), 20);
        $this->refund($this->purchase($this->mugs(), 50), 20);
        $this->refund($this->purchase($this->mugs(), 50));
        $this->purchase($this->mugs(), 60);
        InvoiceService::invoiceForOrder($this->mugs());
        $order = $this->mugs();
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $this->purchase($this->mugs(), 50);
        $this->shop(['InvoiceAutoOnCapture' => true]);

        $this->assertSame([], $this->records());
    }

    public function testNothingLeftToInvoice(): void
    {
        $order = $this->mugs();
        $hasButton = function () use ($order): bool {
            $fields = $this->reload($order)->getCMSFields();
            $grid = $fields->dataFieldByName('Invoices');
            $this->assertInstanceOf(GridField::class, $grid);

            return (bool) $grid->getConfig()->getComponentByType(GridFieldAddNewButton::class);
        };
        $this->assertTrue($hasButton());
        InvoiceService::invoiceForOrder($order);
        $this->assertFalse($hasButton());
    }

    /**
     * As version 1.2 did: one more for the whole order.
     */
    private function invoiceOfVersion12(Order $order, int $paymentID): ShopInvoice
    {
        $invoice = ShopInvoice::create(['Currency' => 'EUR', 'Total' => 50]);
        $invoice->skipLineSnapshot = true;
        $invoice->write();
        DocumentLineSnapshotter::snapshot($order, ShopInvoiceLine::class, 'InvoiceID', $invoice->ID);
        $number = 'INV-2026-1' . str_pad((string) $invoice->ID, 4, '0', STR_PAD_LEFT);
        DB::prepared_query(
            'UPDATE "SilverShop_Invoice" SET "OrderID" = ?, "PaymentID" = ?, "Status" = ?, "Number" = ?, "Issued" = ? WHERE "ID" = ?',
            [$order->ID, $paymentID, 'Issued', $number, '2026-12-10 13:00:00', $invoice->ID]
        );

        return $this->reload($invoice);
    }

    private function records(): array
    {
        $report = InvoicesToCheckReport::create();
        $columns = array_keys($report->columns());
        $records = [];
        foreach ($report->sourceRecords() as $record) {
            $this->assertStringContainsString('admin/orders/', $record->Link);
            $records[] = array_combine($columns, array_map(static fn (string $column) => $record->$column, $columns));
        }
        $this->assertInstanceOf(FieldList::class, $report->getCMSFields());

        return $records;
    }

    private function invoicesTab(Order $order): string
    {
        return (string) $this->reload($order)->getCMSFields()->fieldByName('Root.Invoices.InvoicesSummary')?->getContent();
    }

    private function documents(): array
    {
        $rows = [];
        foreach (['Invoice', 'InvoiceLine', 'CreditMemo', 'CreditMemoLine', 'DocumentNumberSequence'] as $table) {
            $rows[$table] = iterator_to_array(DB::query('SELECT * FROM "SilverShop_' . $table . '" ORDER BY "ID"'));
        }

        return $rows;
    }
}
