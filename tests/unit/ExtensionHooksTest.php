<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\Amount;
use SilverShop\Invoicing\DocumentEmailService;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Dev\SapphireTest;

/**
 * The extension points of version 1.6, for silvershop-suite/e-invoice and silvershop-suite/peppol: a hook after a document is
 * issued, a hook to change the email of a document, and what each group of the VAT table is made of.
 */
class ExtensionHooksTest extends SapphireTest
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
        ShopInvoice::class => [HookTestExtension::class],
        ShopCreditMemo::class => [HookTestExtension::class],
    ];

    protected function setUp(): void
    {
        parent::setUp();
        HookTestExtension::reset();
    }

    public function testAfterIssueOnceForEachIssuedDocument(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->assertSame([$invoice->Number], HookTestExtension::$issued);

        // A draft is not issued; issuing it is.
        $this->shop(['InvoiceAutoOnCapture' => false]);
        $draft = ShopInvoice::create(['OrderID' => $this->mugs()->ID]);
        $draft->write();
        $this->assertSame([$invoice->Number], HookTestExtension::$issued);
        $draft->issue();
        $this->assertSame([$invoice->Number, $draft->Number], HookTestExtension::$issued);

        // Saving an issued document again (the time it was emailed) is not issuing it.
        $draft->EmailSent = '2026-12-10 13:00:00';
        $draft->write();
        $this->assertCount(2, HookTestExtension::$issued);
    }

    public function testAProblemAfterIssueDoesNotStopIt(): void
    {
        HookTestExtension::$failAfterIssue = true;
        $invoice = InvoiceService::invoiceForOrder($this->mugs());

        $this->assertTrue($invoice->isIssued());
        $this->assertNotEmpty($invoice->Number);
    }

    public function testTheEmailCanBeChanged(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->clearEmails();

        $this->assertTrue(DocumentEmailService::send($invoice));
        $email = $this->findEmail('anna@example.com');
        $this->assertNotNull($email);
        $this->assertSame([$invoice->Number], HookTestExtension::$emailed);
    }

    public function testAProblemWithTheEmailStillSendsIt(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->clearEmails();
        HookTestExtension::$failEmail = true;

        $this->assertTrue(DocumentEmailService::send($invoice));
        $this->assertNotNull($this->findEmail('anna@example.com'));
    }

    /**
     * A book with 9% and mugs with 21%, a discount and shipping that follows the goods: every product is in its group once,
     * after its part of the discount, and the shipping is divided over both groups.
     */
    public function testComponentsAreTheGroupsOfTheTable(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->sale(
            ['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]],
            ['Shipping' => 6.95, 'Discount' => -5.00]
        ));
        $lines = $invoice->Lines()->toArray();
        $components = DocumentVat::components($lines);
        $table = DocumentVat::table($lines);

        $this->assertSame(array_keys($table), array_keys($components));
        foreach ($components as $key => $parts) {
            $sum = array_sum(array_column($parts, 'amount'));
            [$net, $vat] = $table[$key];
            $this->assertSame(Amount::cents($net + $vat), Amount::cents($sum), $key);
        }

        $titles = [];
        foreach ($components as $key => $parts) {
            foreach ($parts as $part) {
                $titles[$key][] = $part['line']->Title;
            }
        }
        $this->assertSame(['0.0900' => ['Book', 'Shipping'], '0.2100' => ['Mug', 'Shipping']], $titles);

        // The book after its part of the discount: 25 - 5 × 25 / 55.
        $this->assertEqualsWithDelta(25 - 5 * 25 / 55, $components['0.0900'][0]['amount'], 0.000001);
        $shipping = $components['0.0900'][1]['amount'] + $components['0.2100'][1]['amount'];
        $this->assertEqualsWithDelta(6.95, $shipping, 0.000001);
    }
}
