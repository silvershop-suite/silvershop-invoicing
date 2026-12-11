<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\TaxClass;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Forms\LiteralField;

/**
 * Gap 5 of the invoicing plan: a credit memo refers to the invoice it corrects, by number and date (article 219 of Directive
 * 2006/112/EC, article 34f Wet OB; the UK and Singapore ask for the date too), and has the texts of the VAT categories. For an
 * order that was invoiced outside this module, staff fill in that invoice: until then the memo stays a draft.
 */
class CreditMemoReferenceTest extends SapphireTest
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

    public function testNumberAndDateOfTheInvoice(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $memo = CreditMemoService::creditMemoForInvoice($invoice);

        $this->assertSame('INV-2026-00001', $memo->OriginalNumber());
        $this->assertSame('2026-12-10', $memo->OriginalDate()->getValue());
        $this->assertStringContainsString(
            '<p class="party__label">Against invoice</p><p class="party__body">INV-2026-00001 &middot; Dec 10, 2026</p>',
            $this->page($memo)
        );
    }

    /**
     * An exempt line keeps its reason on the memo.
     */
    public function testCategoryTexts(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Course' => [100, 1]]);
        $class = TaxClass::create(['Title' => 'Education', 'Rate' => 0]);
        $class->VatCategory = 'exempt';
        $class->VatExemptionText = 'Article 11(1)(o) Wet OB';
        $class->write();
        $product = $this->item($order, 'Course')->Buyable();
        $product->TaxClassID = $class->ID;
        $product->write();
        $product->publishRecursive();
        $invoice = InvoiceService::invoiceForOrder($order);
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($order, 'Course')->ID => 1], null, true);

        $this->assertSame([
            'Exempt from VAT Article 11(1)(o) Wet OB' => ['100.00', '0.00'],
            '=' => ['100.00', '0.00'],
        ], $this->rowsOf($memo));
    }

    /**
     * A refund of an order that was invoiced elsewhere: a draft, with what staff have to do, in the CMS. The refund itself is
     * fine.
     */
    public function testWithoutAnInvoiceItWaitsForTheReference(): void
    {
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->refund($payment);
        $this->assertSame('Refunded', $this->reload($payment)->Status);
        $this->assertSame([], $this->memos($order));
        [$draft] = $this->memos($order, 'Draft');

        $fields = $draft->getCMSFields();
        $this->assertNotNull($fields->dataFieldByName('OriginalInvoiceNumber'));
        $this->assertNotNull($fields->dataFieldByName('OriginalInvoiceDate'));
        $messages = '';
        foreach ($fields->flattenFields() as $field) {
            $messages .= $field instanceof LiteralField ? $field->getContent() : '';
        }
        $this->assertStringContainsString('This order has no invoice in this module. Fill in the number and the date', $messages);

        try {
            $this->reload($draft)->issue();
            $this->fail('A memo without a reference is not issued');
        } catch (ValidationException $e) {
            $this->assertStringContainsString('Fill in the number and the date of the invoice', $e->getMessage());
        }

        $this->reload($draft)->doIssue(['OriginalInvoiceNumber' => 'OLD-7', 'OriginalInvoiceDate' => '2025-11-03']);
        $memo = $this->reload($draft);
        $this->assertTrue($memo->isIssued());
        $this->assertStringContainsString('<p class="party__body">OLD-7 &middot; Nov 3, 2025</p>', $this->page($memo));
    }

    public function testWithTheReferenceInCode(): void
    {
        $this->dutchShop();
        $memo = CreditMemoService::creditMemoForOrder($this->mugs(), null, 'Returned', 'OLD-8', '2025-10-01');

        $this->assertTrue($memo->isIssued());
        $this->assertSame('OLD-8', $memo->OriginalNumber());
        $this->assertSame('2025-10-01', $memo->OriginalDate()->getValue());
    }
}
