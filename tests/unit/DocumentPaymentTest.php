<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentEmailService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Model\Order;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * A document says what was true when it was issued. What is true now is next to it.
 */
class DocumentPaymentTest extends SapphireTest
{
    use DocumentTestHelpers;

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        TestAssetStore::activate('DocumentPaymentTest');
        $this->setUpShop();
        $this->shop(['InvoiceAutoOnCapture' => false]);
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testPaid(): void
    {
        $this->shop(['InvoiceAutoOnCapture' => true, 'InvoicePaymentDays' => 30, 'InvoicePaymentText' => 'IBAN NL00']);
        $payment = $this->pay($this->order(), 50);
        $invoice = ShopInvoice::get()->filter('PaymentID', $payment->ID)->first();

        $this->assertPrints($invoice, 'Paid', null, null);
        $this->assertStringContainsString('Paid via Manual', $invoice->forTemplate());
        $this->assertStringNotContainsString('IBAN NL00', $invoice->forTemplate());
        $this->assertStringNotContainsString('Please pay', $invoice->forTemplate());
    }

    /**
     * On account or by bank transfer: the payment is there, but the money isn't.
     */
    public function testUnpaid(): void
    {
        $order = $this->order();
        $payment = $this->pay($order, 50, 'Authorized');
        $invoice = InvoiceService::invoiceForOrder($this->reload($order), $payment);

        $this->assertPrints($invoice, 'Not yet paid', null, '50.00');
        $html = $invoice->forTemplate();
        $this->assertStringNotContainsString('>Paid', $html);
        $this->assertStringNotContainsString('Paid via', $html);
        $this->assertStringNotContainsString('Please pay', $html, 'the shop has no term');
        $this->assertStringNotContainsString('class="doc__note"', $html);
    }

    public function testShopSaysHowToPay(): void
    {
        $this->shop(['InvoicePaymentDays' => 30, 'InvoicePaymentText' => "IBAN NL00 <b>\nMention the number"]);
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $this->shop(['InvoicePaymentDays' => 8, 'InvoicePaymentText' => 'Another account']);

        $html = $this->reload($invoice)->forTemplate();
        $this->assertStringContainsString('Please pay by Jan 9, 2027.', $html);
        $this->assertStringContainsString("IBAN NL00 &lt;b&gt;<br>\nMention the number", $html);
        $this->assertStringNotContainsString('Another account', $html);
        $this->assertSame('2027-01-09', $this->reload($invoice)->PayBy);
        $this->assertMatchesRegularExpression('/^\D?50\.00 to pay by Jan 9, 2027$/u', $this->reload($invoice)->PaymentNow());
    }

    public function testPaidAfterItWasIssued(): void
    {
        $order = $this->order();
        $invoice = InvoiceService::invoiceForOrder($order);
        $before = $invoice->forTemplate();
        $this->pay($order, 50);

        $invoice = $this->reload($invoice);
        $this->assertSame($before, $invoice->forTemplate());
        $this->assertPrints($invoice, 'Not yet paid', null, '50.00');
        $this->assertSame('Paid', $invoice->PaymentNow());

        $this->logInWithPermission('ADMIN');
        $fields = $invoice->getCMSFields();
        $this->assertSame('Paid', $fields->dataFieldByName('SummaryPayment')->getValue());
        $this->assertSame('Not yet paid', $fields->dataFieldByName('SummaryPrinted')->getValue());
        $this->assertNull($fields->dataFieldByName('AmountDue'));
        $this->assertArrayHasKey('PaymentNow', $invoice->summaryFields());
    }

    public function testPartlyPaid(): void
    {
        $order = $this->order();
        $this->pay($order, 20);
        $invoice = InvoiceService::invoiceForOrder($this->reload($order));

        $this->assertPrints($invoice, 'Partly paid', '20.00', '30.00');
    }

    /**
     * The shop can also say it itself, with the status of the order.
     */
    public function testMarkedAsPaidByTheShop(): void
    {
        $order = $this->order();
        $this->pay($order, 20);
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ?, "Paid" = ? WHERE "ID" = ?', [
            'Processing',
            '2026-12-09 12:00:00',
            $order->ID,
        ]);

        $this->assertPrints(InvoiceService::invoiceForOrder($this->reload($order)), 'Paid', null, null);
    }

    /**
     * The customer doesn't have to pay again when the shop collects the money when it sends the parcel.
     */
    public function testApprovedButNotCollected(): void
    {
        $this->shop(['InvoicePaymentText' => 'IBAN NL00']);
        $order = $this->order();
        $payment = $this->pay($order, 50, 'Authorized', 'PayPal_Express');
        $invoice = InvoiceService::invoiceForOrder($this->reload($order), $payment);

        $this->assertPrints($invoice, 'Payment approved', null, null);
        $this->assertStringContainsString('We collect the amount later', $invoice->forTemplate());
        $this->assertStringNotContainsString('IBAN NL00', $invoice->forTemplate());
        $this->assertStringNotContainsString('Paid via', $invoice->forTemplate());
    }

    public function testPartialInvoices(): void
    {
        $order = $this->order();
        $this->pay($order, 30);
        $item = $order->Items()->first()->ID;
        $invoice = fn (int $quantity): ShopInvoice
            => InvoiceService::invoiceForItems($this->reload($order), [$item => $quantity], null, true);

        $first = $invoice(2);
        DBDatetime::set_mock_now('2026-12-11 12:00:00');
        $second = $invoice(2);
        DBDatetime::set_mock_now('2026-12-12 12:00:00');
        $third = $invoice(1);
        $this->assertPrints($first, 'Paid', null, null);
        $this->assertPrints($second, 'Partly paid', '10.00', '10.00');
        $this->assertPrints($third, 'Not yet paid', null, '10.00');

        $this->pay($order, 10);
        $now = array_map(fn (ShopInvoice $each): string => $this->reload($each)->PaymentNow(), [$first, $second, $third]);
        $this->assertSame(['Paid', 'Paid'], array_slice($now, 0, 2));
        $this->assertStringContainsString('10.00 to pay', $now[2]);
    }

    /**
     * The second payment is for the same invoice, which keeps what it said.
     */
    public function testTwoPaymentsForOneOrder(): void
    {
        $this->shop(['InvoiceAutoOnCapture' => true]);
        $order = $this->order();
        $this->pay($order, 20);
        $invoice = ShopInvoice::get()->filter('OrderID', $order->ID)->first();
        $this->assertPrints($invoice, 'Partly paid', '20.00', '30.00');

        $this->pay($order, 30);
        $this->assertCount(1, ShopInvoice::get()->filter('OrderID', $order->ID));
        $this->assertPrints($this->reload($invoice), 'Partly paid', '20.00', '30.00');
        $this->assertSame('Paid', $this->reload($invoice)->PaymentNow());
    }

    public function testDraftShowsWhatItWouldSay(): void
    {
        $order = $this->order();
        $draft = InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 5]);
        $this->assertStringContainsString('badge--draft', $draft->forTemplate());
        $this->assertStringContainsString('<tr class="due">', $draft->forTemplate());

        $this->pay($order, 50);
        $draft = $this->reload($draft);
        $this->assertStringNotContainsString('<tr class="due">', $draft->forTemplate());
        $this->assertEmpty($draft->PaymentStatus);
        $draft->issue();
        $this->assertPrints($draft, 'Paid', null, null);
    }

    /**
     * Staff can type a note and press "Issue" without saving first.
     */
    public function testNoteThatWasNotSavedYet(): void
    {
        $order = $this->order();
        $draft = InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 5]);
        $draft->doIssue(['CustomerNote' => 'See you soon']);

        $this->assertStringContainsString('See you soon', $this->reload($draft)->forTemplate());
    }

    public function testFreeOrder(): void
    {
        $order = $this->order();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Total" = 0 WHERE "ID" = ?', [$order->ID]);

        $this->assertPrints(InvoiceService::invoiceForOrder($this->reload($order)), 'Nothing to pay', null, null);
    }

    public function testCreditMemoOfARefund(): void
    {
        $order = $this->order();
        $payment = $this->pay($order, 50);
        $invoice = InvoiceService::invoiceForOrder($this->reload($order), $payment);
        $payment->Status = 'Refunded';
        $payment->write();
        $memo = ShopCreditMemo::get()->filter('PaymentID', $payment->ID)->first();

        $html = $memo->forTemplate();
        $this->assertStringContainsString('<span class="badge badge--refund">Refunded</span>', $html);
        $this->assertStringContainsString('<tr class="grand"><td>Refunded</td>', $html);
        $this->assertStringContainsString('Refunded via Manual', $html);
        $this->assertSame('Credited', $this->reload($invoice)->PaymentNow());
    }

    /**
     * Cancelling an invoice doesn't return money, and there may not have been any.
     */
    public function testCreditMemoOfACancelledInvoice(): void
    {
        $order = $this->order();
        $invoice = InvoiceService::invoiceForOrder($order);
        $memo = CreditMemoService::creditMemoForInvoice($invoice);

        $html = $memo->forTemplate();
        $this->assertStringContainsString('<span class="badge badge--refund">Credited</span>', $html);
        $this->assertStringContainsString('<tr class="grand"><td>Credited</td>', $html);
        $this->assertStringNotContainsString('Refunded', $html);
        $this->assertStringContainsString('Cancellation of invoice ' . $invoice->Number, $html);
        $this->assertSame('Credited', $this->reload($invoice)->PaymentNow());

        // The one that replaces it has to be paid.
        $this->assertPrints(InvoiceService::invoiceForOrder($this->reload($order)), 'Not yet paid', null, '50.00');
    }

    public function testNewInvoiceAfterARefund(): void
    {
        $order = $this->order();
        $payment = $this->pay($order, 50);
        InvoiceService::invoiceForOrder($this->reload($order), $payment);
        $payment->Status = 'Refunded';
        $payment->write();
        DBDatetime::set_mock_now('2026-12-11 12:00:00');

        $this->assertPrints(InvoiceService::invoiceForOrder($this->reload($order)), 'Not yet paid', null, '50.00');
    }

    /**
     * As omnipay does it: the part becomes a payment of its own, and the first one is for what is left.
     */
    public function testPartOfThePaymentIsRefunded(): void
    {
        $order = $this->order();
        $payment = $this->pay($order, 50);
        $invoice = InvoiceService::invoiceForOrder($this->reload($order), $payment);
        $this->pay($order, 20, 'Refunded');
        DB::prepared_query('UPDATE "Omnipay_Payment" SET "MoneyAmount" = 30 WHERE "ID" = ?', [$payment->ID]);

        $this->assertSame('Paid', $this->reload($invoice)->PaymentNow());
    }

    public function testCreditMemoIsNotAgainstADraft(): void
    {
        $order = $this->order();
        InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 1]);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame((int) $invoice->ID, (int) CreditMemoService::creditMemoForOrder($order)->InvoiceID);
    }

    public function testEmailSaysWhatIsTrueNow(): void
    {
        $this->shop(['InvoicePaymentText' => 'IBAN NL00']);
        $order = $this->order();
        $invoice = InvoiceService::invoiceForOrder($order);
        DocumentEmailService::send($invoice);
        $email = $this->findEmail('anna@example.com');
        $this->assertStringContainsString('To pay', $email['HtmlContent']);
        $this->assertStringContainsString('IBAN NL00', $email['HtmlContent']);
        $this->assertStringContainsString('IBAN NL00', $email['PlainContent']);

        $this->pay($order, 50);
        $this->clearEmails();
        DocumentEmailService::send($this->reload($invoice));
        $this->assertStringNotContainsString('To pay', $this->findEmail('anna@example.com')['HtmlContent']);
        $this->assertStringNotContainsString('IBAN NL00', $this->findEmail('anna@example.com')['PlainContent']);
    }

    /**
     * @param ?string $paid the amount, when it is on the document
     */
    private function assertPrints(ShopInvoice $invoice, string $label, ?string $paid, ?string $due): void
    {
        $html = $invoice->forTemplate();
        $this->assertStringContainsString('<span class="badge">' . $label . '</span>', $html);
        foreach (['Already paid' => $paid, 'To pay' => $due] as $text => $amount) {
            $found = preg_match('~<td>' . $text . '</td><td class="num">\D*([\d.]+)</td>~u', $html, $match);
            $this->assertSame($amount, $found ? $match[1] : null, $text);
        }
    }
}
