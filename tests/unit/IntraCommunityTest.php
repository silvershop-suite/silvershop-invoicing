<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Dev\SapphireTest;

/**
 * Gap 3 of the invoicing plan, on the documents, with silvershop-suite/vat-compliance: goods sent to a business in another
 * member state are an intra-Community supply (K, article 138(1) of Directive 2006/112/EC), a service to such a business is
 * reverse-charged (AE, article 196), goods sent outside the EU are an export (G, article 146). A German VAT number with delivery
 * in the Netherlands pays Dutch VAT on goods. A mixed order has both. Each with its own text, and the buyer's VAT number and the
 * VIES evidence on the document.
 */
class IntraCommunityTest extends SapphireTest
{
    use LegalTestHelpers {
        setUp as private setUpShopAndPayments;
    }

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

    protected function setUp(): void
    {
        $this->setUpShopAndPayments();
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->dutchShop();
    }

    /**
     * A lamp of 121.00 (100.00 + 21%) and shipping 12.10 to a business in Belgium: the checkout takes off 21.00 + 2.10.
     */
    public function testGoodsToABusinessInBelgium(): void
    {
        $order = $this->euSale(['Lamp' => [121, 1, 0.21]], ['Shipping' => 12.1], 'BE', 'BE0123456789');
        $this->assertSame('110.00', number_format((float) $order->Total, 2));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertTrue($invoice->isIssued());
        $this->assertSame([
            'Intra-Community supply, article 138(1) Directive 2006/112/EC' => ['110.00', '0.00'],
            '=' => ['110.00', '0.00'],
        ], $this->rowsOf($invoice));
        $this->assertSame([], $this->summaryOf($invoice));
        $lamp = $invoice->Lines()->filter('Title', 'Lamp')->first();
        $this->assertSame(['K', 'VATEX-EU-IC', 'BE', '100.0000'], [
            $lamp->TaxCategory,
            $lamp->ExemptionCode,
            $lamp->TaxCountry,
            number_format((float) $lamp->UnitNet, 4, '.', ''),
        ]);
        $this->assertSame(['BE0123456789', 'WAPIAAAAZD4kmcrL', '2026-12-09 14:02:00'], [
            $invoice->BuyerVatNumber,
            $invoice->ViesRequestIdentifier,
            $invoice->ViesCheckedAt,
        ]);
        $html = $this->page($invoice);
        $this->assertStringContainsString('<br />VAT BE0123456789</p>', $html);
        $this->assertStringContainsString('<td>Intra-Community supply, article 138(1) Directive 2006/112/EC</td>', $html);
        // The VAT table says it, so no note of its own.
        $this->assertStringNotContainsString('doc__note--reverse-charge', $html);
        $this->assertStringNotContainsString('article 196', $html);
        $this->assertStringContainsString('<td class="num">$100.00</td> <td class="num">$121.00</td>', $html, 'unit without VAT');

        // The credit memo: the buyer's VAT number, the text, the invoice it corrects.
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        $this->assertSame($this->rowsOf($invoice), $this->rowsOf($memo));
        $memoHtml = $this->page($memo);
        $this->assertStringContainsString('<br />VAT BE0123456789</p>', $memoHtml);
        $this->assertStringContainsString('INV-2026-00001 &middot; Dec 10, 2026', $memoHtml);
        $this->assertStringContainsString('Intra-Community supply, article 138(1) Directive 2006/112/EC', $memoHtml);
    }

    /**
     * A refund of 20.00 of that supply: one category, so certain, without VAT.
     */
    public function testRefundOfAnAmount(): void
    {
        $order = $this->euSale(['Lamp' => [121, 1, 0.21]], ['Shipping' => 12.1], 'BE', 'BE0123456789');
        $this->refund($this->purchase($order, 110), 20);
        [$memo] = $this->memos($order);

        $this->assertSame([
            'Intra-Community supply, article 138(1) Directive 2006/112/EC' => ['20.00', '0.00'],
            '=' => ['20.00', '0.00'],
        ], $this->rowsOf($memo));
        $this->assertSame('K', $memo->ItemLines()->first()->TaxCategory);
        $this->assertStringContainsString('<br />VAT BE0123456789</p>', $this->page($memo));
    }

    /**
     * A download of 12.10 for a business in Germany: reverse charge.
     */
    public function testServiceToABusinessInGermany(): void
    {
        $order = $this->euSale(['Ebook' => [12.1, 1, 0.21]], [], 'DE', 'DE123456789', ['Ebook']);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame(['Reverse charge' => ['10.00', '0.00'], '=' => ['10.00', '0.00']], $this->rowsOf($invoice));
        $this->assertSame(['AE', 'VATEX-EU-AE', 'DE'], [
            $invoice->Lines()->filter('Title', 'Ebook')->first()->TaxCategory,
            $invoice->Lines()->filter('Title', 'Ebook')->first()->ExemptionCode,
            $invoice->Lines()->filter('Title', 'Ebook')->first()->TaxCountry,
        ]);
        $html = $this->page($invoice);
        $this->assertStringContainsString('<td>Reverse charge</td>', $html);
        $this->assertStringNotContainsString('doc__note--reverse-charge', $html);
        $this->assertStringNotContainsString('article 138', $html);
    }

    /**
     * The rare case: a German VAT number, goods delivered in the Netherlands. Dutch VAT, no reverse charge.
     */
    public function testGermanBusinessWithDeliveryInTheNetherlands(): void
    {
        $order = $this->euSale(['Lamp' => [121, 1, 0.21]], [], 'NL', 'DE123456789');
        $this->assertFalse((bool) $order->ReverseCharge);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame('121.00', number_format((float) $invoice->Total, 2));
        $this->assertSame(['21%' => ['100.00', '21.00'], '=' => ['100.00', '21.00']], $this->rowsOf($invoice));
        $this->assertStringContainsString('<br />VAT DE123456789</p>', $this->page($invoice));
    }

    /**
     * Goods delivered in the Netherlands and a download, for a German business: the goods with Dutch VAT, the download
     * reverse-charged. The VAT summary has the goods.
     */
    public function testMixedOrder(): void
    {
        $order = $this->euSale(['Lamp' => [121, 1, 0.21], 'Ebook' => [12.1, 1, 0.21]], [], 'NL', 'DE123456789', ['Ebook']);
        $this->assertSame('131.00', number_format((float) $order->Total, 2));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '21%' => ['100.00', '21.00'],
            'Reverse charge' => ['10.00', '0.00'],
            '=' => ['110.00', '21.00'],
        ], $this->rowsOf($invoice));
        $this->assertSame(['VAT 21%' => '21.00'], $this->summaryOf($invoice));

        // Sent to Belgium: both texts.
        $order = $this->euSale(['Lamp' => [121, 1, 0.21], 'Ebook' => [12.1, 1, 0.21]], [], 'BE', 'DE123456789', ['Ebook']);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame([
            'Intra-Community supply, article 138(1) Directive 2006/112/EC' => ['100.00', '0.00'],
            'Reverse charge' => ['10.00', '0.00'],
            '=' => ['110.00', '0.00'],
        ], $this->rowsOf($invoice));
        $html = $this->page($invoice);
        $this->assertStringNotContainsString('doc__note--reverse-charge', $html, 'the VAT table says both');
    }

    /**
     * Sent to Switzerland: an export, 0%, also for a consumer. The checkout total doesn't change.
     */
    public function testExportToSwitzerland(): void
    {
        $order = $this->euSale(['Lamp' => [121, 1, 0.21]], ['Shipping' => 12.1], 'CH', '');
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame('133.10', number_format((float) $invoice->Total, 2));
        $this->assertSame([
            'Export, 0% (article 146 Directive 2006/112/EC)' => ['133.10', '0.00'],
            '=' => ['133.10', '0.00'],
        ], $this->rowsOf($invoice));
        $this->assertSame(['G', null], [
            $invoice->Lines()->filter('Title', 'Lamp')->first()->TaxCategory,
            $invoice->Lines()->filter('Title', 'Lamp')->first()->TaxCountry,
        ]);
    }
}
