<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Checkout\OrderProcessor;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\InvoicesToCheckReport;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * Since 1.7: `issue_on: placement` (Settings → Shop → Invoicing → "When the order is placed"). The invoice is issued when the
 * order is placed, also when it isn't paid yet; a payment later is counted on it, and an online payment that comes before the
 * placement makes the one invoice. A cancelled order that nobody paid for gets a credit memo for its invoice.
 */
class IssueAtPlacementTest extends SapphireTest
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

    public function testInvoiceWhenAnUnpaidOrderIsPlaced(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $this->assertSame('placement', CountryProfile::current()->issueOn());
        $order = $this->place($this->cart());

        $this->assertSame('Unpaid', $order->Status);
        $invoices = $this->invoices($order);
        $this->assertCount(1, $invoices, 'issued at placement, not paid yet');
        $this->assertSame(50.0, (float) $invoices[0]->Total);
        $this->assertNull($invoices[0]->SupplyDate, 'neither sent nor paid: not known, and not printed');
        $this->assertFalse($invoices[0]->ShowSupplyDate());

        // The payment later is counted on that invoice: no second one.
        $this->purchase($order, 50);
        $this->assertCount(1, $this->invoices($order));
        $this->assertSame([], InvoicesToCheckReport::orderIDs());
    }

    /**
     * An online payment captures before core places the order: the payment makes the invoice, the placement nothing more.
     */
    public function testOnlinePaymentMakesOneInvoice(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $order = $this->cart();
        $this->withController(fn () => $this->purchase($order, 50));

        $order = $this->reload($order);
        $this->assertSame('Paid', $order->Status);
        $this->assertCount(1, $this->invoices($order));
    }

    /**
     * Germany and Austria print the date of supply on every invoice. At placement it isn't known yet: the invoice comes at the
     * payment or at dispatch, whichever is first, with that date.
     */
    public function testWaitsForTheDateOfSupplyInGermany(): void
    {
        $this->countryShop('DE', ['InvoiceIssueOn' => 'placement']);
        $paid = $this->place($this->cart());
        $this->assertSame([], $this->invoices($paid));
        $this->assertSame([], $this->invoices($paid, 'Draft'));

        $this->purchase($paid, 50);
        $invoices = $this->invoices($paid);
        $this->assertCount(1, $invoices, 'at the payment');
        $this->assertSame(['2026-12-10', 'payment'], [$invoices[0]->SupplyDate, $invoices[0]->SupplyDateType]);

        $sent = $this->place($this->cart());
        $this->assertSame([], $this->invoices($sent));
        $sent->Status = 'Sent';
        $sent->write();
        $invoices = $this->invoices($sent);
        $this->assertCount(1, $invoices, 'on account: at dispatch');
        $this->assertSame(['2026-12-10', 'delivery'], [$invoices[0]->SupplyDate, $invoices[0]->SupplyDateType]);
        $this->purchase($this->reload($sent), 50);
        $this->assertCount(1, $this->invoices($sent), 'the payment later is counted on it');
    }

    public function testNotAtPlacementByDefault(): void
    {
        $this->dutchShop();
        $order = $this->place($this->cart());

        $this->assertSame('Unpaid', $order->Status);
        $this->assertSame([], $this->invoices($order), 'at payment: an unpaid order has none');
    }

    public function testNotWhenAutomaticInvoicesAreOff(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement', 'InvoiceAutoOnCapture' => false]);
        $order = $this->place($this->cart());

        $this->assertSame([], $this->invoices($order));
    }

    public function testTheProfileCanSayPlacement(): void
    {
        \SilverStripe\Core\Config\Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['issue_on' => 'placement']]);
        $this->dutchShop();
        $this->assertSame('placement', CountryProfile::current()->profileIssueOn());
        $order = $this->place($this->cart());

        $this->assertCount(1, $this->invoices($order));
    }

    /**
     * A cancelled order that nobody paid for: its invoice is cancelled with a credit memo, emailed like the invoice. Once.
     */
    public function testCancelledUnpaidOrderIsCredited(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement', 'InvoiceEmailOnIssue' => true]);
        $order = $this->place($this->cart());
        [$invoice] = $this->invoices($order);

        $order->Status = 'AdminCancelled';
        $order->write();
        $memos = $this->memos($order);
        $this->assertCount(1, $memos);
        $this->assertSame($invoice->ID, (int) $memos[0]->InvoiceID);
        $this->assertSame(50.0, abs((float) $memos[0]->Total), 'the whole invoice');
        $this->assertTrue(\SilverShop\Invoicing\OrderBalance::ofInvoice($this->reload($invoice))->isCancelled($this->reload($invoice)));
        $this->assertEmailSent('anna@example.com', null, '/' . preg_quote((string) $memos[0]->Number, '/') . '/');

        $order = $this->reload($order);
        $order->Status = 'MemberCancelled';
        $order->write();
        $this->assertCount(1, $this->memos($order), 'cancelled already: nothing more');
    }

    public function testCancelledPaidOrderIsLeftToTheRefund(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $order = $this->place($this->cart());
        $this->purchase($order, 50);

        $order = $this->reload($order);
        $order->Status = 'AdminCancelled';
        $order->write();
        $this->assertSame([], $this->memos($order), 'money was paid: the refund makes the credit memo');
    }

    public function testNotCreditedWhenAutomaticInvoicesAreOff(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $order = $this->place($this->cart());
        $this->assertCount(1, $this->invoices($order));
        $this->shop(['InvoiceAutoOnCapture' => false]);

        $order = $this->reload($order);
        $order->Status = 'AdminCancelled';
        $order->write();
        $this->assertSame([], $this->memos($order));
    }

    /**
     * Silverstripe makes one instance of an extension for all orders. A placement whose save never completed (an error after
     * core's `onPlaceOrder`) may not invoice the next order that is saved.
     */
    public function testAFailedPlacementInvoicesNoOtherOrder(): void
    {
        $this->dutchShop();
        $other = $this->place($this->cart());
        $this->assertSame([], $this->invoices($other), 'placed while invoices came at the payment');
        $this->shop(['InvoiceIssueOn' => 'placement']);

        $failed = $this->cart();
        $failed->extend('onPlaceOrder');

        $other = $this->reload($other);
        $other->Notes = 'Leave at the door';
        $other->write();
        $this->assertSame([], $this->invoices($other), 'placed before: not now');
    }

    /**
     * The same for a dispatch: the status change was noted, the save failed, and another order is saved.
     */
    public function testAFailedDispatchInvoicesNoOtherOrder(): void
    {
        $this->dutchShop();
        \SilverStripe\Core\Config\Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['issue_on' => 'dispatch']]);
        $failed = $this->mugs();
        $this->purchase($failed, 50);
        $other = $this->mugs();
        $this->purchase($other, 50);
        $this->assertSame([], $this->invoices($other), 'waits for the dispatch');

        [$from, $to] = ['Paid', 'Sent'];
        $this->reload($failed)->extend('onStatusChange', $from, $to);

        $other = $this->reload($other);
        $other->Notes = 'Leave at the door';
        $other->write();
        $this->assertSame([], $this->invoices($other), 'not sent: no invoice');
    }

    /**
     * And for a cancellation: another order's invoice is not cancelled.
     */
    public function testAFailedCancellationCreditsNoOtherOrder(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $failed = $this->place($this->cart());
        $other = $this->place($this->cart());
        $this->assertCount(1, $this->invoices($other));

        [$from, $to] = ['Unpaid', 'AdminCancelled'];
        $failed->extend('onStatusChange', $from, $to);

        $other = $this->reload($other);
        $other->Notes = 'Leave at the door';
        $other->write();
        $this->assertSame([], $this->memos($other), 'not cancelled: its invoice stands');
    }

    /**
     * A save of the order itself starts clean: a cancellation noted by a save that failed doesn't count when the order is
     * saved again without being cancelled.
     */
    public function testAFailedCancellationIsForgottenByTheNextSave(): void
    {
        $this->dutchShop(['InvoiceIssueOn' => 'placement']);
        $order = $this->place($this->cart());
        $this->assertCount(1, $this->invoices($order));

        [$from, $to] = ['Unpaid', 'AdminCancelled'];
        $order->extend('onStatusChange', $from, $to);
        $order->Notes = 'Leave at the door';
        $order->write();
        $this->assertSame([], $this->memos($order), 'still Unpaid: its invoice stands');
    }

    /**
     * An order that is still a cart.
     */
    private function cart(): Order
    {
        $order = $this->mugs();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', ['Cart', $order->ID]);

        return $this->reload($order);
    }

    private function place(Order $order): Order
    {
        $placed = $this->withController(fn () => OrderProcessor::create($order)->placeOrder());
        $this->assertTrue($placed, 'the order is placed');

        return $this->reload($order);
    }

    /**
     * Core's placement reads the customer's IP from the current request.
     */
    private function withController(callable $job): mixed
    {
        $request = new HTTPRequest('GET', '/checkout');
        $request->setSession(new Session([]));
        $controller = new Controller();
        $controller->setRequest($request);
        $controller->pushCurrent();
        try {
            return $job();
        } finally {
            $controller->popCurrent();
        }
    }
}
