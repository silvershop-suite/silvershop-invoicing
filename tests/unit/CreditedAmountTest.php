<?php

namespace SilverShop\Invoicing\Tests;

use ReflectionMethod;
use RuntimeException;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentLineSnapshotter;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Ledger\ShopPostingEntry;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\Omnipay\Service\ServiceResponse;
use SilverStripe\ORM\DB;

/**
 * The lines, the VAT and the total of a credit memo are the same amount, and that is what was refunded.
 */
class CreditedAmountTest extends SapphireTest
{
    use AmountTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [ExclusiveTaxTestModifier::class, NamedTestModifier::class, TestDetailedOrderItem::class];

    private const PART = 'Partial refund of invoice INV-2026-00001';

    private const REST = 'Rest of invoice INV-2026-00001';

    public function testEverythingIsRefunded(): void
    {
        $order = $this->mugs(['Shipping' => 4.95, 'Discount' => -2.5]);
        $payment = $this->purchase($order, 52.45);
        $this->refund($payment);

        $invoice = $this->linesOf($this->invoices($order));
        $this->assertSame(
            [['Mug' => [5.0, '50.00'], 'Shipping' => '4.95', 'Discount' => '-2.50', 'VAT 21%' => '8.24', '=' => '52.45']],
            $invoice
        );
        $this->assertSame($invoice, $this->linesOf($this->memos($order)));
        $this->assertInvoiced($order, 0);
        $this->assertSame('Refunded', $this->memos($order)[0]->PaymentStatus);
        $this->assertSame((int) $payment->ID, (int) $this->memos($order)[0]->PaymentID);
    }

    /**
     * The order was changed after it was invoiced. The memo is for the invoice.
     */
    public function testEverythingIsRefundedOfAnOrderThatChanged(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->changeItem($order, 'Mug', 1);
        $this->changeTotal($order, 10);
        $this->refund($payment);

        $this->assertSame([['Mug' => [5.0, '50.00'], 'VAT 21%' => '8.68', '=' => '50.00']], $this->linesOf($this->memos($order)));
    }

    public function testPartIsRefunded(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->refund($payment, 20);

        $this->assertSame([[self::PART => [1.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00']], $this->linesOf($this->memos($order)));
        $this->assertInvoiced($order, 30);
        [$memo] = $this->memos($order);
        $this->assertSame('Refunded', $memo->PaymentStatus);
        $this->assertSame((int) $this->invoices($order)[0]->ID, (int) $memo->InvoiceID);
        $this->assertStringNotContainsString('Mug', $memo->forTemplate());
        $this->assertSame('Paid', $this->invoices($order)[0]->PaymentNow());
        $entry = ShopPostingEntry::get()->filter(['PaymentID' => $memo->PaymentID, 'Type' => 'Refunded'])->first();
        $this->assertSame((int) $memo->ID, (int) $entry->DocumentID);
    }

    /**
     * 33.33 + 33.33 + 33.34 has 5.78 + 5.78 + 5.79 VAT, which is a cent less than 100.00 has. The last one gets it.
     */
    public function testSeveralPartsAreRefunded(): void
    {
        $order = $this->sale(['Lamp' => [100, 1, 0.21]]);
        $payment = $this->purchase($order, 100);
        foreach ([33.33, 33.33, null] as $amount) {
            $this->refund($payment, $amount);
        }

        $this->assertSame([
            [self::PART => [1.0, '33.33'], 'VAT 21%' => '5.78', '=' => '33.33'],
            [self::PART => [1.0, '33.33'], 'VAT 21%' => '5.78', '=' => '33.33'],
            [self::REST => [1.0, '33.34'], 'VAT 21%' => '5.80', '=' => '33.34'],
        ], $this->linesOf($this->memos($order)));
        $this->assertSame('17.36', $this->linesOf($this->invoices($order))[0]['VAT 21%']);
        $this->assertInvoiced($order, 0);
    }

    /**
     * The same with the last one as a draft. After a refund of an amount, the draft is an amount too.
     */
    public function testDraftForWhatIsLeft(): void
    {
        $order = $this->sale(['Lamp' => [100, 1, 0.21]]);
        $payment = $this->purchase($order, 100);
        $this->refund($payment, 33.33);
        $this->refund($payment, 33.33);
        $draft = CreditMemoService::draftForInvoice($this->invoices($order)[0]);
        $this->assertSame((int) $draft->ID, (int) CreditMemoService::draftForInvoice($this->invoices($order)[0])->ID);
        $draft->issue();

        $this->assertSame(
            [self::REST => [1.0, '33.34'], 'VAT 21%' => '5.80', '=' => '33.34'],
            $this->linesOf($this->memos($order))[2]
        );
    }

    public function testProductsThatTheShopNames(): void
    {
        $order = $this->mugs(['Shipping' => 4.95, 'Discount' => -5]);
        $payment = $this->purchase($order, 49.95);
        [$invoice] = $this->invoices($order);
        $mug = $this->item($order, 'Mug')->ID;
        CreditMemoService::creditMemoForItems($invoice, [$mug => 2], null, true);
        $this->assertInvoiced($order, 31.95);
        $this->assertSame('Credited', $this->memos($order)[0]->PaymentStatus);

        // The money goes back after that. It belongs to the memo that is there.
        $this->refund($payment, 18);
        $this->assertCount(1, $this->memos($order));
        $this->assertCount(0, $this->memos($order, 'Draft'));
        $this->assertInvoiced($order, 31.95);

        // The rest is known by product.
        $this->refund($payment);
        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'Discount' => '-2.00', 'VAT 21%' => '3.12', '=' => '18.00'],
            ['Mug' => [3.0, '30.00'], 'Shipping' => '4.95', 'Discount' => '-3.00', 'VAT 21%' => '4.69', '=' => '31.95'],
        ], $this->linesOf($this->memos($order)));
        $this->assertSame('7.81', $this->linesOf($this->invoices($order))[0]['VAT 21%']);
        $this->assertInvoiced($order, 0);
    }

    /**
     * The button "Credit a part" on an invoice gives a draft. The refund of that amount issues it.
     */
    public function testDraftThatIsReadyBeforeTheRefund(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]], ['Shipping' => 4.95]);
        $payment = $this->purchase($order, 104.95);
        $this->invoices($order)[0]->doCreditPart();
        [$draft] = $this->memos($order, 'Draft');
        $this->assertSame([[
            'Mug' => [5.0, '50.00'],
            'Book' => [2.0, '50.00'],
            'Shipping' => '4.95',
            'VAT 9%' => '4.13',
            'VAT 21%' => '8.68',
            '=' => '104.95',
        ]], $this->linesOf([$draft]));
        foreach ($draft->Lines()->exclude('Kind', 'Tax') as $line) {
            if ($line->Title === 'Book') {
                $line->Quantity = 1;
                $line->write();
            } else {
                $line->delete();
            }
        }
        $this->refund($payment, 25);

        $this->assertCount(0, $this->memos($order, 'Draft'));
        $this->assertSame([['Book' => [1.0, '25.00'], 'VAT 9%' => '2.06', '=' => '25.00']], $this->linesOf($this->memos($order)));
        $this->assertSame('Refunded', $this->memos($order)[0]->PaymentStatus);
        $this->assertInvoiced($order, 79.95);
    }

    public function testRefundBeforeTheMemoByHand(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $payment = $this->purchase($order, 100);
        $this->refund($payment, 25);
        $this->memos($order, 'Draft')[0]->delete();
        $memo = CreditMemoService::creditMemoForItems($this->invoices($order)[0], [$this->item($order, 'Book')->ID => 1]);
        $memo->issue();

        $this->assertSame('Refunded', $this->reload($memo)->PaymentStatus);
        $this->assertInvoiced($order, 75);
        $payment = $this->reload($payment);
        $payment->TransactionReference = 'Saved again';
        $payment->write();
        $this->assertCount(0, $this->memos($order, 'Draft'));
    }

    /**
     * The customer paid twice and got that back. A credit memo for the same amount has nothing to do with it.
     */
    public function testMemoIsNotForTheRefundOfADoublePayment(): void
    {
        $order = $this->mugs();
        $this->purchase($order, 50);
        $this->refund($this->purchase($order, 50));
        $memo = CreditMemoService::creditMemoForItems($this->invoices($order)[0], [$this->item($order, 'Mug')->ID => 5]);
        $memo->issue();

        $this->assertSame('Credited', $this->reload($memo)->PaymentStatus);
    }

    public function testTwoVatRatesNeedTheShop(): void
    {
        $this->shop(['InvoiceEmailOnIssue' => true]);
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $payment = $this->purchase($order, 100);
        $this->clearEmails();
        $this->refund($payment, 20);

        $this->assertCount(0, $this->memos($order));
        [$draft] = $this->memos($order, 'Draft');
        $this->assertSame([[
            self::PART . ' (VAT 9%)' => [1.0, '10.00'],
            self::PART . ' (VAT 21%)' => [1.0, '10.00'],
            'VAT 9%' => '0.83',
            'VAT 21%' => '1.74',
            '=' => '20.00',
        ]], $this->linesOf([$draft]));
        $this->assertEmpty($draft->Number);
        $this->assertNull($this->findEmail('anna@example.com'));
        $this->assertSame('Paid', $this->invoices($order)[0]->PaymentNow(), 'the customer doesn\'t have to pay it again');
        $entry = ShopPostingEntry::get()->filter(['PaymentID' => $draft->PaymentID, 'Type' => 'Refunded'])->first();
        $this->assertEmpty($entry->DocumentID, 'a draft can still be thrown away');

        // The shop knows better. It has to stay what was refunded.
        $this->setAmount($draft, 'VAT 21%', 12);
        $this->assertCantIssue($draft, 'The lines add up to $22.00, but $20.00 was refunded.');
        $this->setAmount($draft, 'VAT 9%', 8);
        $this->reload($draft)->issue();

        $this->assertSame([[
            self::PART . ' (VAT 9%)' => [1.0, '8.00'],
            self::PART . ' (VAT 21%)' => [1.0, '12.00'],
            'VAT 9%' => '0.66',
            'VAT 21%' => '2.08',
            '=' => '20.00',
        ]], $this->linesOf($this->memos($order)));
        $this->assertStringEndsWith('-00001', $this->memos($order)[0]->Number);
        $this->assertSame((int) $draft->ID, (int) $this->reload($entry)->DocumentID);

        // What is left is known again, per rate: 42 and 38.
        $this->refund($payment);
        $this->assertSame([
            self::REST . ' (VAT 9%)' => [1.0, '42.00'],
            self::REST . ' (VAT 21%)' => [1.0, '38.00'],
            'VAT 9%' => '3.47',
            'VAT 21%' => '6.60',
            '=' => '80.00',
        ], $this->linesOf($this->memos($order))[1]);
        $this->assertInvoiced($order, 0);
    }

    public function testSplitOverThreeRatesAddsUp(): void
    {
        $order = $this->sale(['Mug' => [10, 1, 0.21], 'Book' => [10, 1, 0.09], 'Stamp' => [10, 1]]);
        $this->refund($this->purchase($order, 30), 10);

        $this->assertSame([[
            self::PART . ' (no VAT)' => [1.0, '3.34'],
            self::PART . ' (VAT 9%)' => [1.0, '3.33'],
            self::PART . ' (VAT 21%)' => [1.0, '3.33'],
            'VAT 9%' => '0.27',
            'VAT 21%' => '0.58',
            '=' => '10.00',
        ]], $this->linesOf($this->memos($order, 'Draft')));
    }

    public function testNotMoreOfARateThanThereIs(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $this->refund($this->purchase($order, 100), 60);
        [$draft] = $this->memos($order, 'Draft');
        $this->setAmount($draft, 'VAT 21%', 55);
        $this->setAmount($draft, 'VAT 9%', 5);

        $this->assertCantIssue($draft, 'There is more on this credit memo with VAT 21% than is left of that');
    }

    /**
     * Each refund waits for the shop. Together they aren't more than was refunded.
     */
    public function testSecondRefundWhileTheFirstOneWaits(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $payment = $this->purchase($order, 100);
        $this->refund($payment, 20);
        $this->refund($payment);
        $this->assertSame(['20.00', '80.00'], array_column($this->linesOf($this->memos($order, 'Draft')), '='));
        $this->assertSame('Paid', $this->invoices($order)[0]->PaymentNow());

        foreach ($this->memos($order, 'Draft') as $draft) {
            $draft->issue();
        }
        $this->assertInvoiced($order, 0);
    }

    public function testShippingCosts(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $this->purchase($order, 54.95);
        [$invoice] = $this->invoices($order);
        $mug = $this->item($order, 'Mug')->ID;

        $this->assertSame(
            [
                ['Mug' => [5.0, '50.00'], 'VAT 21%' => '8.68', '=' => '50.00'],
                ['Mug' => [1.0, '10.00'], 'VAT 21%' => '1.74', '=' => '10.00'],
                ['Mug' => [5.0, '50.00'], 'Shipping' => '4.95', 'VAT 21%' => '8.68', '=' => '54.95'],
                ['Shipping' => '4.95', '=' => '4.95'],
            ],
            $this->linesOf([
                CreditMemoService::creditMemoForItems($invoice, [$mug => 5], null, false, false),
                CreditMemoService::creditMemoForItems($invoice, [$mug => 1]),
                CreditMemoService::creditMemoForItems($invoice, [$mug => 9]),
                CreditMemoService::creditMemoForItems($invoice, [], null, false, true),
            ])
        );
        $this->assertNull(CreditMemoService::creditMemoForItems($invoice, []));
    }

    /**
     * Without silvershop-suite/vat-compliance the shipping costs have no VAT rate, so it matters what was refunded.
     */
    public function testShippingCostsWithoutARateNeedTheShop(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        $this->refund($this->purchase($order, 54.95), 20);

        $this->assertSame([[
            self::PART . ' (no VAT)' => [1.0, '1.80'],
            self::PART . ' (VAT 21%)' => [1.0, '18.20'],
            'VAT 21%' => '3.16',
            '=' => '20.00',
        ]], $this->linesOf($this->memos($order, 'Draft')));
    }

    public function testVatOnTopOfThePrices(): void
    {
        $modifiers = ['Shipping' => 5, 'Tax' => [ExclusiveTaxTestModifier::class, 11.55]];
        $order = $this->sale(['Mug' => [10, 5]], $modifiers);
        $payment = $this->purchase($order, 66.55);
        $this->refund($payment, 20);
        $this->refund($payment);
        $this->assertSame([
            ['VAT on top' => '3.47', self::PART => [1.0, '16.53'], 'VAT 21%' => '3.47', '=' => '20.00'],
            ['VAT on top' => '8.08', self::REST => [1.0, '38.47'], 'VAT 21%' => '8.08', '=' => '46.55'],
        ], $this->linesOf($this->memos($order)));

        $other = $this->sale(['Mug' => [10, 5]], $modifiers);
        $this->purchase($other, 66.55);
        CreditMemoService::creditMemoForItems($this->invoices($other)[0], [$this->item($other, 'Mug')->ID => 2], null, true);
        CreditMemoService::creditMemoForInvoice($this->invoices($other)[0]);
        $this->assertSame([
            ['Mug' => [2.0, '20.00'], 'VAT on top' => '4.20', 'VAT 21%' => '4.20', '=' => '24.20'],
            ['Mug' => [3.0, '30.00'], 'Shipping' => '5.00', 'VAT on top' => '7.35', 'VAT 21%' => '7.35', '=' => '42.35'],
        ], $this->linesOf($this->memos($other)));
    }

    public function testMoreRefundedThanInvoiced(): void
    {
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->refund($this->purchase($order, 50));

        $this->assertSame([['Mug' => [2.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00']], $this->linesOf($this->memos($order)));
        $this->assertInvoiced($order, 0);
    }

    /**
     * For example one from before the shop had this module. A credit memo has to name the invoice it corrects (article 219 of
     * Directive 2006/112/EC), which this module doesn't know: the memo waits as a draft until staff fill in its number and date.
     */
    public function testOrderWithoutAnInvoice(): void
    {
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $this->refund($this->purchase($order, 50));
        $this->assertSame([], $this->memos($order));
        [$draft] = $this->memos($order, 'Draft');
        $this->assertStringContainsString('Fill in the number and the date of the invoice', (string) $draft->IssueProblem);
        $this->issueWithOriginal($draft);
        $this->assertSame([['Mug' => [5.0, '50.00'], 'VAT 21%' => '8.68', '=' => '50.00']], $this->linesOf($this->memos($order)));
        $this->assertStringContainsString('OLD-2025-0042 &middot; ', $this->memos($order)[0]->DocumentPage());

        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->refund($payment, 20);
        $this->refund($payment);
        foreach ($this->memos($order, 'Draft') as $draft) {
            $this->issueWithOriginal($draft);
        }
        $part = 'Partial refund of order ORDER-' . $order->ID;
        $this->assertSame([
            [$part => [1.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00'],
            [$part => [1.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
        ], $this->linesOf($this->memos($order)));
        $this->assertEmpty($this->memos($order)[0]->InvoiceID);
    }

    /**
     * Staff fill in the invoice that was made elsewhere, and issue the memo.
     */
    private function issueWithOriginal(ShopCreditMemo $draft): void
    {
        $this->reload($draft)->doIssue(['OriginalInvoiceNumber' => 'OLD-2025-0042', 'OriginalInvoiceDate' => '2025-11-03']);
        $this->assertTrue($this->reload($draft)->isIssued());
    }

    /**
     * A credit memo refers to one invoice.
     */
    public function testEverythingOfTwoInvoices(): void
    {
        $order = $this->mugs(['Shipping' => 4.95]);
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $payment = $this->purchase($order, 54.95);
        $this->refund($payment);

        $this->assertSame($this->linesOf($this->invoices($order)), $this->linesOf($this->memos($order)));
        $this->assertSame(
            array_map(static fn ($invoice): int => (int) $invoice->ID, $this->invoices($order)),
            array_map(static fn ($memo): int => (int) $memo->InvoiceID, $this->memos($order))
        );
        CreditMemoService::creditMemoForPayment($this->reload($payment));
        $this->assertCount(2, $this->memos($order));
        $this->assertInvoiced($order, 0);
    }

    /**
     * It isn't known for which of the two it was.
     */
    public function testPartOfTwoInvoicesNeedsTheShop(): void
    {
        $order = $this->mugs();
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->refund($this->purchase($order, 50), 35);

        $this->assertCount(0, $this->memos($order));
        $this->assertSame([
            ['Partial refund of invoice INV-2026-00001' => [1.0, '5.00'], 'VAT 21%' => '0.87', '=' => '5.00'],
            ['Mug' => [3.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
        ], $this->linesOf($this->memos($order, 'Draft')));
    }

    public function testDepositIsReturned(): void
    {
        $order = $this->mugs();
        $this->refund($this->purchase($order, 20));

        $this->assertSame([[self::PART => [1.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00']], $this->linesOf($this->memos($order)));
        $this->assertStringContainsString('30.00 to pay', $this->invoices($order)[0]->PaymentNow());
    }

    /**
     * The invoice was cancelled first, then the money was returned.
     */
    public function testRefundOfACancelledInvoice(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        CreditMemoService::creditMemoForInvoice($this->invoices($order)[0]);
        $this->refund($payment);

        $this->assertCount(1, $this->memos($order));
        $this->assertInvoiced($order, 0);
        $entry = ShopPostingEntry::get()->filter(['PaymentID' => $payment->ID, 'Type' => 'Refunded'])->first();
        $this->assertSame((int) $this->memos($order)[0]->ID, (int) $entry->DocumentID);
    }

    public function testCancelWhatARefundLeft(): void
    {
        $order = $this->mugs();
        $this->refund($this->purchase($order, 50), 20);
        [$invoice] = $this->invoices($order);
        $this->assertTrue($invoice->canBeCancelled());
        CreditMemoService::creditMemoForInvoice($invoice);

        $this->assertSame(
            [self::REST => [1.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
            $this->linesOf($this->memos($order))[1]
        );
        $this->assertFalse($this->reload($invoice)->canBeCancelled());
        $this->assertNull(CreditMemoService::creditMemoForInvoice($invoice));
    }

    /**
     * Own code can have made an invoice of which the lines aren't the total. The memo is for the total.
     */
    public function testInvoiceThatDoesntAddUp(): void
    {
        $order = $this->mugs();
        $invoice = InvoiceService::invoiceForOrder($order);
        DB::query('DELETE FROM "SilverShop_InvoiceLine"');
        CreditMemoService::creditMemoForInvoice($this->reload($invoice));

        $this->assertSame([[self::REST => [1.0, '50.00'], '=' => '50.00']], $this->linesOf($this->memos($order)));
    }

    /**
     * Version 1.2 put all the lines on a memo of 20. That one stays what it is, and the next one is right.
     */
    public function testMemoOfVersion12(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->refund($payment, 20);
        [$old] = $this->memos($order);
        ShopCreditMemoLine::get()->filter('CreditMemoID', $old->ID)->removeAll();
        DocumentLineSnapshotter::snapshot($order, ShopCreditMemoLine::class, 'CreditMemoID', $old->ID);
        $before = $this->reload($old)->Lines()->map('Title', 'Amount')->toArray();
        $this->assertFalse($this->reload($old)->addsUp());

        $this->assertSame([], InvoiceService::remainingQuantities($this->reload($order)));
        $this->refund($payment);
        $this->assertSame(
            [self::REST => [1.0, '30.00'], 'VAT 21%' => '5.21', '=' => '30.00'],
            $this->linesOf([$this->memos($order)[1]])[0]
        );
        $this->assertSame($before, $this->reload($old)->Lines()->map('Title', 'Amount')->toArray());
        $this->assertInvoiced($order, 0);
    }

    /**
     * The customer approved 50 and the shop collected 30. Omnipay calls the rest "Refunded", but nobody got money back.
     */
    public function testShopCollectsLessThanWasApproved(): void
    {
        Config::modify()->set(GatewayInfo::class, 'Dummy', ['can_capture' => 'partial', 'use_authorize' => true]);
        $order = $this->mugs();
        $payment = Payment::create()->init('Dummy', 50, 'EUR');
        $payment->OrderID = $order->ID;
        $payment->write();
        $this->service($payment, ServiceFactory::INTENT_PAYMENT)->initiate([
            'number' => '4242424242424242',
            'expiryMonth' => '12',
            'expiryYear' => '2035',
            'firstName' => 'Anna',
            'lastName' => 'Old',
        ]);
        $this->assertSame('Authorized', $this->reload($payment)->Status);
        $this->service($this->reload($payment), ServiceFactory::INTENT_CAPTURE)->initiate(['amount' => 30]);
        $this->assertSame('Refunded', $this->reload($payment)->Status);

        $this->assertInvoiced($order, 50);
        $this->assertCount(0, $this->memos($order));
        [$draft] = $this->memos($order, 'Draft');
        $this->assertSame(
            ['Part of invoice INV-2026-00001' => [1.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00'],
            $this->linesOf([$draft])[0]
        );
        $this->assertStringContainsString('we did not collect it', $draft->Reason);
        $draft->issue();
        $this->assertSame('Credited', $this->reload($draft)->PaymentStatus);
    }

    /**
     * Some providers confirm a refund later.
     */
    public function testRefundThatIsConfirmedLater(): void
    {
        Config::modify()->merge(GatewayInfo::class, 'Dummy', ['can_refund' => 'multiple']);
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->service($payment, ServiceFactory::INTENT_REFUND);
        Config::modify()->merge(GatewayInfo::class, 'Dummy', ['use_async_notification' => true]);
        $this->refund($payment, 20);
        $this->assertSame('PendingRefund', $this->reload($payment)->Status);
        $this->assertCount(0, $this->memos($order));

        $service = $this->service($this->reload($payment), ServiceFactory::INTENT_REFUND);
        $done = new ReflectionMethod($service, 'markCompleted');
        $done->invoke($service, 'Refunded', new ServiceResponse($this->reload($payment)), null);
        $this->assertSame('Captured', $this->reload($payment)->Status);
        $this->assertSame([[self::PART => [1.0, '20.00'], 'VAT 21%' => '3.47', '=' => '20.00']], $this->linesOf($this->memos($order)));
        $this->assertCount(1, $this->invoices($order));
    }

    public function testQuantityWithThreeDecimals(): void
    {
        $order = $this->sale(['Cheese' => [19.95, 2.468, 0.09]]);
        $this->purchase($order, 49.24);
        [$invoice] = $this->invoices($order);
        $cheese = $this->item($order, 'Cheese')->ID;
        CreditMemoService::creditMemoForItems($invoice, [$cheese => 1.234], null, true);
        CreditMemoService::creditMemoForInvoice($invoice);

        $this->assertSame([[1.234, '24.62'], [1.234, '24.62']], array_column($this->linesOf($this->memos($order)), 'Cheese'));
        $this->assertStringContainsString('1.234 m²', $this->memos($order)[0]->forTemplate());
        $this->assertInvoiced($order, 0);
    }

    public function testProblemWithTheMemoDoesntStopTheRefund(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        FailingLineTestExtension::$error = RuntimeException::class;
        ShopCreditMemoLine::add_extension(FailingLineTestExtension::class);
        try {
            $this->refund($payment);
        } finally {
            ShopCreditMemoLine::remove_extension(FailingLineTestExtension::class);
        }
        $this->assertSame('Refunded', $this->reload($payment)->Status);
        $this->assertCount(0, $this->memos($order));

        CreditMemoService::creditMemoForPayment($this->reload($payment));
        $this->assertStringEndsWith('-00001', $this->memos($order)[0]->Number);
    }

    public function testStaffCanChangeADraftButNotAnIssuedMemo(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $this->refund($this->purchase($order, 100), 20);
        [$draft] = $this->memos($order, 'Draft');
        $this->assertTrue($draft->canEdit());
        $line = $draft->ItemLines()->first();
        $this->assertTrue($line->canEdit());
        $this->assertFalse($line->getCMSFields()->dataFieldByName('Amount')->isReadonly());
        $this->assertTrue($line->getCMSFields()->dataFieldByName('Quantity')->isReadonly());
        $this->assertStringContainsString('The customer got $20.00 back', $draft->draftHint());
        $this->assertNotNull(ShopCreditMemo::notice());
        $actions = $draft->getCMSActions();
        $this->assertNotNull($actions->fieldByName('action_doCustomAction[doIssue]'));
        $this->assertStringContainsString('draft-banner', $draft->forTemplate());

        $draft->doIssue(['Reason' => 'One book was damaged']);
        $draft = $this->reload($draft);
        $this->assertStringContainsString('One book was damaged', $draft->forTemplate());
        $this->assertFalse($draft->canEdit());
        $this->assertFalse($draft->ItemLines()->first()->canEdit());
        $this->assertNull(ShopCreditMemo::notice());
    }

    private function setAmount(ShopCreditMemo $memo, string $rate, float $amount): void
    {
        foreach ($this->reload($memo)->ItemLines() as $line) {
            if (str_contains($line->Title, '(' . $rate . ')')) {
                $line->Amount = $amount;
                $line->write();
            }
        }
    }

    private function assertCantIssue(ShopCreditMemo $draft, string $message): void
    {
        try {
            $this->reload($draft)->issue();
            $this->fail('It was issued');
        } catch (ValidationException $e) {
            $this->assertStringContainsString($message, $e->getMessage());
        }
        $this->assertFalse($this->reload($draft)->isIssued());
    }
}
