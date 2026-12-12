<?php

namespace SilverShop\Invoicing\Tests;

use RuntimeException;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentNumberSequence;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Ledger\ShopPostingEntry;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use TypeError;

/**
 * All invoices of an order, minus its credit memos, are never more than the order.
 */
class InvoicedOnceTest extends SapphireTest
{
    use AmountTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [ExclusiveTaxTestModifier::class, NamedTestModifier::class, TestDetailedOrderItem::class];

    public function testInvoiceByHandAndPaidLater(): void
    {
        $order = $this->mugs();
        $invoice = InvoiceService::invoiceForOrder($order);
        $page = $invoice->forTemplate();
        $payment = $this->purchase($order, 50);

        $this->assertCount(1, $this->invoices($order));
        $this->assertInvoiced($order, 50);
        $this->assertSame($page, $this->reload($invoice)->forTemplate());
        $this->assertSame('Paid', $this->reload($invoice)->PaymentNow());
        $this->assertSame((int) $invoice->ID, (int) InvoiceService::invoiceForPayment($payment)->ID);
        $entry = ShopPostingEntry::get()->filter(['PaymentID' => $payment->ID, 'Type' => 'Captured'])->first();
        $this->assertSame((int) $invoice->ID, (int) $entry->DocumentID, 'the ledger knows which invoice the payment is for');
    }

    /**
     * Also a deposit: the first part is small.
     */
    public function testPaidInParts(): void
    {
        foreach ([[20, 30], [10, 20, 20], [5, 45]] as $parts) {
            $order = $this->mugs(['Shipping' => 4.95, 'Discount' => -4.95]);
            foreach ($parts as $amount) {
                $this->purchase($order, $amount);
                $this->assertInvoiced($order, 50);
            }

            $this->assertSame([[
                'Mug' => [5.0, '50.00'],
                'Shipping' => '4.95',
                'Discount' => '-4.95',
                'VAT 21%' => '7.82',
                '=' => '50.00',
            ]], $this->linesOf($this->invoices($order)));
            [$invoice] = $this->invoices($order);
            $this->assertSame('PartlyPaid', $invoice->PaymentStatus);
            $this->assertEqualsWithDelta($parts[0], (float) $invoice->AmountPaid, 0.001);
            $this->assertEqualsWithDelta(50 - $parts[0], (float) $invoice->AmountDue, 0.001);
            $this->assertSame('Paid', $invoice->PaymentNow());
            $this->assertSame('Paid', $this->reload($order)->Status);
        }
    }

    public function testPaidInPartsWithoutAutomaticInvoices(): void
    {
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $this->purchase($order, 20);
        $this->purchase($order, 30);
        $this->assertCount(0, $this->invoices($order));

        $draft = $this->createInCMS($order);
        $draft->issue();
        $this->assertInvoiced($order, 50);
        $this->assertSame('Paid', $this->reload($draft)->PaymentStatus);

        $this->assertEmpty($this->createInCMS($order)->Lines()->column('ID'), 'nothing is left');
    }

    public function testPartByHandAndThenPaid(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->purchase($order, 54.95);

        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00'],
            ['Mug' => [3.0, '30.00'], 'Shipping' => '4.95', 'VAT 21%' => '5.21', '=' => '34.95'],
        ], $this->linesOf($this->invoices($order)));
        $this->assertInvoiced($order, 54.95);
        foreach ($this->invoices($order) as $invoice) {
            $this->assertSame('Paid', $invoice->PaymentNow());
        }
    }

    public function testPartByHandAndThenPaidInParts(): void
    {
        $order = $this->mugs();
        $first = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $payment = $this->purchase($order, 20);
        $this->assertInvoiced($order, 20);
        $this->assertSame((int) $first->ID, (int) InvoiceService::invoiceForPayment($payment)->ID);

        $this->purchase($order, 10);
        $this->assertInvoiced($order, 50);
        $this->purchase($order, 20);
        $this->assertInvoiced($order, 50);
        $this->assertCount(2, $this->invoices($order));
    }

    public function testDraftBecomesTheInvoice(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $draft = $this->createInCMS($order);
        $draft->CustomerNote = 'Leave it with the neighbours';
        $draft->write();
        $payment = $this->purchase($order, 54.95);

        $this->assertCount(0, $this->invoices($order, 'Draft'));
        [$invoice] = $this->invoices($order);
        $this->assertInvoiced($order, 54.95);
        $this->assertSame((int) $draft->ID, (int) $invoice->ID);
        $this->assertSame((int) $payment->ID, (int) $invoice->PaymentID);
        $this->assertStringEndsWith('-00001', $invoice->Number);
        $this->assertStringContainsString('Leave it with the neighbours', $invoice->forTemplate());
        $this->assertStringContainsString('Paid via Dummy', $invoice->forTemplate());
    }

    public function testDraftForAPart(): void
    {
        $order = $this->mugs();
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2]);
        $this->purchase($order, 50);

        $this->assertCount(0, $this->invoices($order, 'Draft'));
        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00'],
            ['Mug' => [3.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
        ], $this->linesOf($this->invoices($order)));
    }

    /**
     * The order was changed after the draft was made, so the draft is too much.
     */
    public function testDraftThatNoLongerFits(): void
    {
        $order = $this->mugs();
        $draft = $this->createInCMS($order);
        $this->changeItem($order, 'Mug', 3);
        $this->changeTotal($order, 30);
        $this->purchase($order, 30);

        $this->assertInvoiced($order, 30);
        $this->assertCount(1, $this->invoices($order, 'Draft'));
        $this->assertCantIssue($draft, 'only $0.00 of the order is not invoiced yet');
        $this->assertSame(2, $this->nextNumber(), 'the draft used no number');
        $this->assertCount(1, $this->invoices($order, 'Draft'));
    }

    public function testCancelledAndThenPaid(): void
    {
        $order = $this->mugs();
        CreditMemoService::creditMemoForInvoice(InvoiceService::invoiceForOrder($order));
        $this->assertInvoiced($order, 0);
        $this->purchase($order, 50);

        $this->assertInvoiced($order, 50);
        $this->assertCount(2, $this->invoices($order));
        $this->assertSame('Paid', $this->invoices($order)[1]->PaymentNow());
    }

    /**
     * To correct something: the new invoice is for the same payment.
     */
    public function testPaidAndThenCancelledAndInvoicedAgain(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $payment = $this->purchase($order, 54.95);
        CreditMemoService::creditMemoForInvoice($this->invoices($order)[0]);
        $payment->TransactionReference = 'Saved again';
        $payment->write();
        $this->assertInvoiced($order, 0);

        $draft = $this->createInCMS($order);
        $draft->issue();
        $this->assertSame(
            ['Mug' => [5.0, '50.00'], 'Shipping' => '4.95', 'VAT 21%' => '8.68', '=' => '54.95'],
            $this->linesOf([$this->reload($draft)])[0]
        );
        $this->assertSame('Paid', $this->reload($draft)->PaymentNow());
    }

    public function testOnlyTheCancelledPartIsInvoicedAgain(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $item = $this->item($order, 'Mug')->ID;
        $first = InvoiceService::invoiceForItems($order, [$item => 2], null, true);
        InvoiceService::invoiceForItems($order, [$item => 3], null, true);
        CreditMemoService::creditMemoForInvoice($first);
        $this->assertSame([$item => 2.0], InvoiceService::remainingQuantities($this->reload($order)));
        $this->purchase($order, 54.95);

        $this->assertInvoiced($order, 54.95);
        $this->assertSame(
            ['Mug' => [2.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00'],
            $this->linesOf($this->invoices($order))[2]
        );
    }

    public function testExtraLineAfterTheInvoice(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $this->purchase($order, 54.95);
        $this->addItem($order, 'Plate', 12.5, 1, 0.21);
        $this->changeTotal($order, 67.45);
        $this->purchase($order, 12.5);

        $this->assertSame(
            ['Plate' => [1.0, '12.50'], 'VAT 21%' => '2.17', '=' => '12.50'],
            $this->linesOf($this->invoices($order))[1]
        );
        $this->assertInvoiced($order, 67.45);
    }

    public function testExtraLineByHand(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        InvoiceService::invoiceForOrder($order);
        $this->addItem($order, 'Plate', 12.5, 1, 0.21);
        $draft = $this->createInCMS($this->changeTotal($order, 67.45));
        $draft->issue();

        $this->assertInvoiced($order, 67.45);
        $this->assertCount(2, $this->invoices($order));
    }

    public function testOrderBecameCheaperAfterTheInvoice(): void
    {
        $order = $this->mugs();
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->changeItem($order, 'Mug', 4);
        $this->changeTotal($order, 40);
        $this->purchase($order, 40);

        $this->assertCount(1, $this->invoices($order));
        $this->assertSame('Paid', $this->reload($invoice)->PaymentNow());
        $this->assertSame((int) $invoice->ID, (int) InvoiceService::invoiceForOrder($this->reload($order))->ID);
    }

    /**
     * The extra line alone is more than what can still be invoiced. Staff first have to credit what was taken off.
     */
    public function testOneProductReplacedByAnother(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->changeItem($order, 'Mug', 3);
        $this->addItem($order, 'Teapot', 30, 1, 0.21);
        $this->changeTotal($order, 60);
        $this->purchase($order, 10);
        $this->assertInvoiced($order, 50);

        [$invoice] = $this->invoices($order);
        CreditMemoService::creditMemoForItems($invoice, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->createInCMS($order)->issue();
        $this->assertInvoiced($order, 60);
        $this->assertSame(
            ['Teapot' => [1.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
            $this->linesOf($this->invoices($order))[1]
        );
    }

    public function testPaidTooMuch(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 60);
        $this->assertInvoiced($order, 50);

        // The surplus was never invoiced, so there is nothing to credit.
        $this->refund($payment, 10);
        $this->assertCount(0, $this->memos($order));
        $this->assertInvoiced($order, 50);
        $this->assertSame('Paid', $this->invoices($order)[0]->PaymentNow());

        // The rest was.
        $this->refund($payment, 50);
        $this->assertInvoiced($order, 0);
        $this->assertCount(1, $this->memos($order));
    }

    public function testPaidTwice(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 50);
        $second = $this->purchase($order, 50);
        $this->assertInvoiced($order, 50);

        $this->refund($second);
        $this->assertCount(0, $this->memos($order));
        $this->assertInvoiced($order, 50);
        $this->assertSame('Paid', $this->invoices($order)[0]->PaymentNow());
    }

    /**
     * By the payment provider and by the customer who returns. For two processes at the same moment: {@see ConcurrentPaymentsTest}.
     */
    public function testOnePaymentConfirmedTwice(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $again = fn (): bool => $this->service($this->reload($payment), ServiceFactory::INTENT_PURCHASE)
            ->complete(['transactionReference' => $payment->TransactionReference], true)->isError();
        $this->assertFalse($again());
        // Somebody who read it before it was confirmed.
        DB::prepared_query('UPDATE "Omnipay_Payment" SET "Status" = ? WHERE "ID" = ?', ['PendingPurchase', $payment->ID]);
        $this->assertFalse($again());

        $this->assertCount(1, $this->invoices($order));
        $this->assertInvoiced($order, 50);
    }

    public function testInvoiceByHandAndThenAPartIsRefunded(): void
    {
        $order = $this->mugs();
        InvoiceService::invoiceForOrder($order);
        $payment = $this->purchase($order, 50);
        // Omnipay saves the first payment again, as captured.
        $this->refund($payment, 20);

        $this->assertCount(1, $this->invoices($order));
        $this->assertInvoiced($order, 30);
    }

    public function testInvoiceForOrderTwice(): void
    {
        $order = $this->mugs();
        $first = InvoiceService::invoiceForOrder($order);

        $this->assertSame((int) $first->ID, (int) InvoiceService::invoiceForOrder($order)->ID);
        $this->assertInvoiced($order, 50);
    }

    /**
     * The draft has the shipping costs. Version 1.2 put them on the next invoice as well.
     */
    public function testStaffLowerTheQuantityOfADraft(): void
    {
        $order = $this->mugs(['Shipping' => 4.95, 'Discount' => -10]);
        $draft = $this->createInCMS($order);
        $line = $draft->ItemLines()->first();
        $line->Quantity = 2;
        $line->write();
        $this->reload($draft)->issue();
        $this->purchase($order, 44.95);

        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'Shipping' => '4.95', 'Discount' => '-4.00', 'VAT 21%' => '2.78', '=' => '20.95'],
            ['Mug' => [3.0, '30.00'], 'Discount' => '-6.00', 'VAT 21%' => '4.17', '=' => '24.00'],
        ], $this->linesOf($this->invoices($order)));
        $this->assertInvoiced($order, 44.95);
    }

    public function testStaffCantRaiseTheQuantityAboveTheOrder(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Plate' => [20, 1, 0.21]]);
        $draft = $this->createInCMS($order);
        foreach ($draft->ItemLines() as $line) {
            if ($line->Title === 'Mug') {
                $line->Quantity = 6;
                $this->expectException(ValidationException::class);
                $this->expectExceptionMessage('There are only 5 left for this document.');
                $line->write();
            }
        }
    }

    public function testInvoiceWrittenByOwnCodeCantBeTooMuch(): void
    {
        $order = $this->mugs();
        InvoiceService::invoiceForOrder($order);
        $invoice = ShopInvoice::create(['OrderID' => $order->ID, 'Status' => 'Issued', 'Total' => 50]);
        $invoice->skipLineSnapshot = true;
        try {
            $invoice->write();
            $this->fail('It was issued');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('only $0.00 of the order is not invoiced yet', $e->getMessage());
        }

        $this->assertInvoiced($order, 50);
        $this->assertSame(2, $this->nextNumber());
    }

    /**
     * 5 × 10 with a discount of 25: three pieces are not 30, because the whole order is only 25.
     */
    public function testPartialInvoicesShareTheDiscount(): void
    {
        $order = $this->mugs(['Discount' => -25]);
        $item = $this->item($order, 'Mug')->ID;
        InvoiceService::invoiceForItems($order, [$item => 3], null, true);
        $this->assertInvoiced($order, 15);
        InvoiceService::invoiceForItems($order, [$item => 2], null, true);

        $this->assertSame([
            ['Mug' => [3.0, '30.00'], 'Discount' => '-15.00', 'VAT 21%' => '2.60', '=' => '15.00'],
            ['Mug' => [2.0, '20.00'], 'Discount' => '-10.00', 'VAT 21%' => '1.74', '=' => '10.00'],
        ], $this->linesOf($this->invoices($order)));
        $this->assertInvoiced($order, 25);
    }

    /**
     * Each part is rounded, and the last one gets what is left.
     */
    public function testPartsAddUpToTheCent(): void
    {
        $order = $this->sale(['Bolt' => [0.33, 10, 0.21], 'Nut' => [1.99, 3, 0.09]], ['Discount' => -1]);
        $bolt = $this->item($order, 'Bolt')->ID;
        $nut = $this->item($order, 'Nut')->ID;
        foreach ([[$bolt => 3], [$bolt => 3, $nut => 1], [$bolt => 4, $nut => 2]] as $quantities) {
            $this->assertNotNull(InvoiceService::invoiceForItems($this->reload($order), $quantities, null, true));
        }

        $lines = $this->linesOf($this->invoices($order));
        $this->assertSame(['-0.11', '-0.32', '-0.57'], array_column($lines, 'Discount'));
        $this->assertInvoiced($order, 8.27);
        $this->assertTrue(InvoiceService::isFullyInvoiced($this->reload($order)));
    }

    /**
     * One rate on top of everything that core counted before the tax, as core's FlatTax does without tax classes. The summary
     * has that rate too.
     */
    public function testVatOnTopOfThePrices(): void
    {
        $order = $this->sale(
            ['Mug' => [10, 5]],
            ['Shipping' => 5, 'Tax' => [ExclusiveTaxTestModifier::class, 11.55]]
        );
        $item = $this->item($order, 'Mug')->ID;
        InvoiceService::invoiceForItems($order, [$item => 2], null, true);
        $this->purchase($order, 66.55);

        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'VAT on top' => '4.20', 'VAT 21%' => '4.20', '=' => '24.20'],
            ['Mug' => [3.0, '30.00'], 'Shipping' => '5.00', 'VAT on top' => '7.35', 'VAT 21%' => '7.35', '=' => '42.35'],
        ], $this->linesOf($this->invoices($order)));
        $this->assertInvoiced($order, 66.55);
    }

    /**
     * Two rates in one line of the order. The summary says what each of them is.
     */
    public function testVatOnTopWithTwoRates(): void
    {
        $order = $this->sale(
            ['Mug' => [100, 1, 0.21], 'Book' => [100, 1, 0.09]],
            ['Tax' => [ExclusiveTaxTestModifier::class, 30]]
        );
        $mug = $this->item($order, 'Mug')->ID;
        InvoiceService::invoiceForItems($order, [$mug => 1], null, true);
        $this->purchase($order, 230);

        $this->assertSame([
            ['Mug' => [1.0, '100.00'], 'VAT on top' => '21.00', 'VAT 21%' => '21.00', '=' => '121.00'],
            ['Book' => [1.0, '100.00'], 'VAT on top' => '9.00', 'VAT 9%' => '9.00', '=' => '109.00'],
        ], $this->linesOf($this->invoices($order)));
    }

    /**
     * Core rounds the total once and each line on its own: 33.35 - 3.335 is 30.015.
     */
    public function testRoundingIsOnTheInvoice(): void
    {
        $order = $this->sale(['Lamp' => [33.35, 1, 0.21]], ['Discount' => -3.34], 30.02);
        $this->purchase($order, 30.02);

        $this->assertSame([[
            'Lamp' => [1.0, '33.35'],
            'Discount' => '-3.34',
            'Rounding' => '0.01',
            'VAT 21%' => '5.21',
            '=' => '30.02',
        ]], $this->linesOf($this->invoices($order)));
        $this->assertCount(1, $this->invoices($order));
    }

    public function testQuantityWithThreeDecimals(): void
    {
        $order = $this->sale(['Cheese' => [19.95, 1.234, 0.09]]);
        $item = $this->item($order, 'Cheese')->ID;
        $this->purchase($order, 24.62);
        $this->assertTrue(InvoiceService::isFullyInvoiced($this->reload($order)));
        $this->assertSame([$item => 1.234], InvoiceService::invoicedQuantities($this->reload($order)));
        $this->assertEqualsWithDelta(1.23, (float) $this->invoices($order)[0]->ItemLines()->first()->getField('Quantity'), 0.0051);

        // As it is in the database of 1.2: MySQL made 1.23 of it.
        DB::query('UPDATE "SilverShop_InvoiceLine" SET "ExactQuantity" = 0, "Quantity" = 1.23 WHERE "Kind" = \'Item\'');
        $this->assertTrue(InvoiceService::isFullyInvoiced($this->reload($order)));
    }

    public function testPartsOfAQuantityWithDecimals(): void
    {
        $order = $this->sale(['Cheese' => [19.95, 2.468, 0.09]]);
        $item = $this->item($order, 'Cheese')->ID;
        InvoiceService::invoiceForItems($order, [$item => 1.234], null, true);
        // MySQL has two decimals here.
        DB::query('UPDATE "SilverShop_InvoiceLine" SET "Quantity" = 1.23 WHERE "Kind" = \'Item\'');
        $this->assertSame([$item => 1.234], InvoiceService::remainingQuantities($this->reload($order)));
        InvoiceService::invoiceForItems($this->reload($order), [$item => 5], null, true);

        $this->assertTrue(InvoiceService::isFullyInvoiced($this->reload($order)));
        $this->assertSame(
            [[1.234, '24.62'], [1.234, '24.62']],
            array_column($this->linesOf($this->invoices($order)), 'Cheese')
        );
        $this->assertInvoiced($order, 49.24);
    }

    public function testCurrencyWithoutCents(): void
    {
        Config::modify()->set(Order::class, 'rounding_precision', 0);
        $order = $this->sale(['Tea' => [333, 3, 0.1]], ['Discount' => -100]);
        $item = $this->item($order, 'Tea')->ID;
        InvoiceService::invoiceForItems($order, [$item => 1], null, true);
        $this->purchase($order, 899);

        $this->assertSame([
            ['Tea' => [1.0, '333.00'], 'Discount' => '-33.00', 'VAT 10%' => '27.00', '=' => '300.00'],
            ['Tea' => [2.0, '666.00'], 'Discount' => '-67.00', 'VAT 10%' => '54.00', '=' => '599.00'],
        ], $this->linesOf($this->invoices($order)));
    }

    /**
     * Core places the order after the payment is saved. An Error (not an Exception) leaves a transaction of Silverstripe open,
     * and then nothing after it would be saved.
     */
    public function testProblemWithTheInvoiceDoesntStopThePayment(): void
    {
        foreach ([RuntimeException::class, TypeError::class] as $class) {
            $depth = DB::get_conn()->transactionDepth();
            $next = $this->nextNumber();
            FailingLineTestExtension::$error = $class;
            ShopInvoiceLine::add_extension(FailingLineTestExtension::class);
            try {
                $order = $this->mugs();
                DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', ['Cart', $order->ID]);
                $payment = $this->purchase($order, 50);
            } finally {
                ShopInvoiceLine::remove_extension(FailingLineTestExtension::class);
            }

            $this->assertSame($depth, DB::get_conn()->transactionDepth());
            $this->assertSame('Paid', $this->reload($order)->Status);
            $this->assertCount(0, $this->invoices($order));
            $this->assertCount(0, $this->invoices($order, 'Draft'));
            $this->assertSame($next, $this->nextNumber(), 'no number used');

            // Made when the payment is saved again, or by hand.
            $payment = $this->reload($payment);
            $payment->TransactionReference = 'Saved again';
            $payment->write();
            $this->assertInvoiced($order, 50);
            $this->assertSame($next + 1, $this->nextNumber());
        }
    }

    /**
     * A module can change the total with the hook updateDocumentFromOrder. The lines are still the total.
     */
    public function testModuleChangesTheTotal(): void
    {
        ShopInvoice::add_extension(TotalTestExtension::class);
        try {
            $order = $this->mugs();
            InvoiceService::invoiceForOrder($order);
        } finally {
            ShopInvoice::remove_extension(TotalTestExtension::class);
        }

        $this->assertSame(
            [['Mug' => [5.0, '50.00'], 'Difference with the total' => '-5.00', 'VAT 21%' => '7.81', '=' => '45.00']],
            $this->linesOf($this->invoices($order))
        );
    }

    public function testFailingDraftStaysADraft(): void
    {
        $order = $this->mugs();
        $draft = $this->createInCMS($order);
        InvoiceService::invoiceForOrder($order);
        $this->assertCantIssue($draft, 'only $0.00');

        $this->assertFalse($draft->isIssued());
        $this->assertEmpty($draft->Number);
        $this->assertFalse($this->reload($draft)->isIssued());
    }

    /**
     * Two people have the same draft open.
     */
    public function testDraftIsIssuedOnce(): void
    {
        $draft = $this->createInCMS($this->mugs());
        $other = ShopInvoice::get()->byID($draft->ID);
        $other->issue();
        $this->assertCantIssue($draft, 'already issued');

        $this->assertSame($other->Number, $this->reload($draft)->Number);
        $this->assertSame(2, $this->nextNumber());
    }

    public function testStaffDeleteLinesOfADraft(): void
    {
        $draft = $this->createInCMS($this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]], ['Discount' => -10]));
        $lines = fn (): array => $this->linesOf([$this->reload($draft)])[0];
        $this->assertSame('90.00', $lines()['=']);
        foreach ([['Book', '45.00'], ['Mug', '0.00']] as [$title, $total]) {
            $this->reload($draft)->Lines()->filter('Title', $title)->first()->delete();
            $this->assertSame($total, $lines()['=']);
            $this->assertArrayNotHasKey($title, $lines());
        }
        $this->assertSame(['Discount' => '0.00', '=' => '0.00'], $lines());
    }

    public function testEmptyDraftCantBeIssued(): void
    {
        $order = $this->mugs();
        InvoiceService::invoiceForOrder($order);
        $this->assertCantIssue($this->createInCMS($order), 'There is nothing on this document');
        $this->assertSame(2, $this->nextNumber());
    }

    private function assertCantIssue(ShopInvoice $draft, string $message): void
    {
        try {
            $draft->issue();
            $this->fail('It was issued');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
    }

    private function nextNumber(): int
    {
        return (int) (DocumentNumberSequence::get()->filter('SeriesKey', 'INV-2026')->first()?->NextNumber ?? 1);
    }

    /**
     * The button "Create invoice" on an order.
     */
    private function createInCMS(Order $order): ShopInvoice
    {
        DBDatetime::set_mock_now(date('Y-m-d H:i:s', strtotime((string) DBDatetime::now()->getValue()) + 60));
        $this->reload($order);
        $draft = ShopInvoice::create(['OrderID' => $order->ID]);
        $draft->write();

        return $this->reload($draft);
    }
}
