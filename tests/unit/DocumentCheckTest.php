<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\InvoicesToCheckReport;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Gap 6 of the invoicing plan: the seller is named by its legal name, with its registration number, and a document is checked
 * before it is issued (article 226(3) and (5) of Directive 2006/112/EC; Belastingdienst, factuureisen). Issued by hand a
 * missing detail stops it with a message; issued at a payment it stays a draft, and the payment is fine.
 */
class DocumentCheckTest extends SapphireTest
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

    public function testLegalNameFirstAndTheKvkNumber(): void
    {
        $this->dutchShop();
        $html = $this->page(InvoiceService::invoiceForOrder($this->mugs()));

        $this->assertStringContainsString('<div class="brand">Old Shop B.V.</div>', $html);
        $this->assertStringContainsString('<p class="brand__meta">KVK 11111111</p>', $html);
        if (SiteConfig::singleton()->hasField('LegalName')) {
            // silvershop-suite/store-profile: the shop name is the trade name.
            $this->assertStringContainsString('<p class="brand__trading">trading as Old Shop</p>', $html);
        }
    }

    /**
     * By hand: the message says what is missing.
     */
    public function testMissingDetailsStopTheIssueByHand(): void
    {
        $this->dutchShop(['InvoiceRegistrationNumber' => '', 'RegistrationNumber' => '', 'InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);

        try {
            $draft->doIssue();
            $this->fail('Not issued without the KVK number');
        } catch (ValidationException $e) {
            $this->assertSame('Fill in the registration number of the shop (KVK) first, under Settings → Shop.', $e->getMessage());
        }
        $this->assertFalse($this->reload($draft)->isIssued());
        $this->assertSame('', (string) $this->reload($draft)->Number, 'no number used');

        $this->shop(['InvoiceRegistrationNumber' => '11111111', 'RegistrationNumber' => '11111111']);
        $this->reload($draft)->doIssue();
        $this->assertTrue($this->reload($draft)->isIssued());
    }

    /**
     * At a payment: the payment is captured, the invoice waits as a draft with the reason, and Reports → Invoices to check says
     * so. A second payment doesn't make another draft. Once the shop is right, the next payment issues it.
     */
    public function testAtAPaymentItStaysADraft(): void
    {
        $this->dutchShop(['InvoiceSellerName' => '', 'LegalName' => '']);
        $order = $this->mugs();
        $payment = $this->purchase($order, 20);

        $this->assertSame('Captured', $this->reload($payment)->Status);
        $this->assertSame([], $this->invoices($order));
        [$draft] = $this->invoices($order, 'Draft');
        $this->assertSame('Fill in the legal name of the shop first, under Settings → Shop.', $draft->IssueProblem);

        $report = InvoicesToCheckReport::create()->sourceRecords();
        $this->assertSame([(int) $order->ID], InvoicesToCheckReport::orderIDs());
        $this->assertSame(
            'A draft that could not be issued: Fill in the legal name of the shop first, under Settings → Shop.',
            $report->first()->Problem
        );

        $this->purchase($order, 10);
        $this->assertCount(1, $this->invoices($order, 'Draft'), 'no second draft');

        $this->shop(['InvoiceSellerName' => 'Old Shop B.V.', 'LegalName' => 'Old Shop B.V.']);
        $this->purchase($order, 20);
        [$invoice] = $this->invoices($order);
        $this->assertSame((int) $draft->ID, (int) $invoice->ID);
        $this->assertNull($invoice->IssueProblem);
        $this->assertSame([], InvoicesToCheckReport::orderIDs());
    }

    /**
     * silvershop-suite/vat-compliance knows how a Dutch VAT number looks.
     */
    public function testVatNumberOfTheShop(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->dutchShop(['InvoiceVatNumber' => 'NL12345678', 'VatNumber' => 'NL12345678', 'InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);

        $this->assertSame(
            ['The VAT number of the shop, NL12345678, does not look like a VAT number of NL (e.g. NL123456789B01).'],
            $draft->checkBeforeIssue()->errors
        );
    }

    /**
     * A business customer (here: a VAT number of silvershop-suite/vat-compliance) needs its address on the invoice.
     */
    public function testBusinessNeedsItsAddress(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "VATNumber" = ? WHERE "ID" = ?', ['NL999999999B01', $order->ID]);
        $draft = InvoiceService::invoiceForItems($this->reload($order), [$this->item($order, 'Mug')->ID => 5]);

        $this->assertSame(
            ['The customer is a business, so the document needs its address. Add it to the order first.'],
            $draft->checkBeforeIssue()->errors
        );
        $this->withAddress($order, 'NL', 'Acme B.V.');
        $this->assertTrue($this->reload($draft)->checkBeforeIssue()->isOk());
    }

    /**
     * A shop without a country is not checked: as before.
     */
    public function testWithoutACountryNothingIsRequired(): void
    {
        $this->shop(['InvoiceSellerName' => '', 'InvoiceVatNumber' => '', 'InvoiceRegistrationNumber' => '', 'InvoiceSellerAddress' => '']);
        $invoice = InvoiceService::invoiceForOrder($this->mugs());

        $this->assertTrue($invoice->isIssued());
        $this->assertInstanceOf(ShopInvoice::class, $invoice);
    }
}
