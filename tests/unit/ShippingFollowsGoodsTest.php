<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;

/**
 * Gap 1 of the invoicing plan: shipping costs take the VAT of the goods. With goods at several rates the costs are divided in
 * proportion to the goods' amounts without VAT (Belastingdienst, "combinatie van goederen en diensten"). That is the profile
 * setting `ancillary_vat: follow_goods`, the default of the Netherlands and the EU. Without a country, as before: no VAT.
 *
 * With prices with VAT, dividing the shipping with VAT in proportion to the goods with VAT gives parts without VAT in proportion
 * to the goods without VAT: (amount × share) / (1 + rate) = shipping without VAT × goods without VAT / all goods with VAT.
 */
class ShippingFollowsGoodsTest extends SapphireTest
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
     * 54.95 with 21%: 54.95 - 54.95 / 1.21 = 54.95 - 45.41 = 9.54. Before: 8.68 on the mugs and "No VAT" on 4.95.
     */
    public function testOneRate(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->mugs(['Shipping' => 4.95]));

        $this->assertSame(['21%' => ['45.41', '9.54'], '=' => ['45.41', '9.54']], $this->rowsOf($invoice));
        $this->assertSame(['VAT 21%' => '9.54'], $this->summaryOf($invoice));
        $this->assertStringNotContainsString('No VAT', $this->page($invoice));
    }

    /**
     * A shop without a country works as before.
     */
    public function testWithoutACountryAsBefore(): void
    {
        Config::modify()->merge(CountryProfile::class, 'profiles', [
            'generic' => ['ancillary_modifiers' => [NamedTestModifier::class => true]],
        ]);
        $invoice = InvoiceService::invoiceForOrder($this->mugs(['Shipping' => 4.95]));

        $this->assertSame([
            '21%' => ['41.32', '8.68'],
            'No VAT' => ['4.95', '0.00'],
            '=' => ['46.27', '8.68'],
        ], $this->rowsOf($invoice));
    }

    /**
     * A book of 25.00 with 9% (22.94 without VAT) and three mugs of 10.00 with 21% (24.79 without VAT), shipping 6.95.
     * Shipping 6.95 × 25 / 55 = 3.159 at 9% and 6.95 × 30 / 55 = 3.791 at 21%: 28.16 and 33.79 (the cent to the one that lost
     * most). VAT 28.16 - 25.83 = 2.33 and 33.79 - 27.93 = 5.86. The shipping without VAT, 2.90 and 3.13, is as 22.94 to 24.79.
     */
    public function testTwoRates(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]));

        $this->assertSame([
            '9%' => ['25.83', '2.33'],
            '21%' => ['27.93', '5.86'],
            '=' => ['53.76', '8.19'],
        ], $this->rowsOf($invoice));
        $this->assertSame(['VAT 9%' => '2.33', 'VAT 21%' => '5.86'], $this->summaryOf($invoice));
        $this->assertSame('61.95', number_format((float) $invoice->Total, 2));
        $shipping = $invoice->Lines()->filter('Title', 'Shipping')->first();
        $this->assertTrue((bool) $shipping->FollowsGoods);
        $this->assertSame(0.0, (float) $shipping->TaxRate, 'the line itself has no rate');
    }

    /**
     * 5.50 off, divided over the goods: 22.50 and 27.00. Shipping 6.95 × 22.5 / 49.5 and 6.95 × 27 / 49.5: 25.66 and 30.79.
     * VAT 25.66 - 23.54 = 2.12 and 30.79 - 25.45 = 5.34.
     */
    public function testWithADiscount(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95, 'Discount' => -5.5]);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '9%' => ['23.54', '2.12'],
            '21%' => ['25.45', '5.34'],
            '=' => ['48.99', '7.46'],
        ], $this->rowsOf($invoice));
        $this->assertSame('56.45', number_format((float) $invoice->Total, 2));
    }

    public function testFreeShipping(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->mugs(['Shipping' => 0]));

        $this->assertSame(['21%' => ['41.32', '8.68'], '=' => ['41.32', '8.68']], $this->rowsOf($invoice));
    }

    /**
     * Prices without VAT, and a tax engine that taxed the shipping as the goods: 5.00 × 59.97 / 67.46 = 4.4449 with the mugs,
     * 0.5551 with the book. VAT 64.41 × 21% + 8.05 × 9% = 14.25, divided as 13.53 and 0.72.
     */
    public function testPricesWithoutVat(): void
    {
        $this->dutchShop();
        $order = $this->sale(
            ['Mug' => [19.99, 3, 0.21], 'Book' => [7.49, 1, 0.09]],
            ['Shipping' => 5, 'Tax' => [ExclusiveTaxTestModifier::class, 14.25]]
        );
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '9%' => ['8.05', '0.72'],
            '21%' => ['64.41', '13.53'],
            '=' => ['72.46', '14.25'],
        ], $this->rowsOf($invoice));
        $this->assertSame('86.71', number_format((float) $invoice->Total, 2));
    }

    /**
     * A tax modifier that charged no VAT on the shipping (core's FlatTax with tax classes): the document can only show the VAT
     * that was charged. The shipping has no VAT, and staff are warned instead.
     */
    public function testPricesWithoutVatAndShippingNotTaxed(): void
    {
        $this->dutchShop(['InvoiceAutoOnCapture' => false]);
        $order = $this->sale(
            ['Mug' => [19.99, 3, 0.21], 'Book' => [7.49, 1, 0.09]],
            ['Shipping' => 5, 'Tax' => [ExclusiveTaxTestModifier::class, 13.27]]
        );
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 3, $this->item($order, 'Book')->ID => 1]);

        $this->assertSame([
            '9%' => ['7.49', '0.67'],
            '21%' => ['59.97', '12.60'],
            'No VAT' => ['5.00', '0.00'],
            '=' => ['72.46', '13.27'],
        ], $this->rowsOf($draft));
        $warnings = implode(' ', $draft->checkBeforeIssue()->warnings);
        $this->assertStringContainsString('shipping costs were charged without VAT', $warnings);
        $this->assertTrue($draft->checkBeforeIssue()->isOk(), 'a warning, not an error');
    }

    /**
     * A credit memo gives each part of the shipping back with the VAT it had on the invoice, also when the other goods stay. The
     * last memo gets the VAT that is left, so the memos are the invoice.
     */
    public function testCreditMemoByLine(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($order, 'Book')->ID => 1], null, true, true);

        $this->assertSame([[
            'Book' => [1.0, '25.00'],
            'Shipping (VAT 9%)' => '3.16',
            'Shipping (VAT 21%)' => '3.79',
            'VAT 9%' => '2.33',
            'VAT 21%' => '0.66',
            '=' => '31.95',
        ]], $this->linesOf([$memo]));
        $this->assertSame(['9%' => ['25.83', '2.33'], '21%' => ['3.13', '0.66'], '=' => ['28.96', '2.99']], $this->rowsOf($memo));

        $rest = CreditMemoService::creditMemoForInvoice($invoice);
        $this->assertSame(['21%' => ['24.80', '5.20'], '=' => ['24.80', '5.20']], $this->rowsOf($rest));
        $this->assertSame('5.86', number_format(0.66 + 5.20, 2), 'the VAT of the invoice at 21%');
    }

    /**
     * A refund of 20.00 of that invoice is divided over the rates in proportion to it (28.16 and 33.79, shipping included):
     * 9.09 and 10.91, a draft that staff check.
     */
    public function testCreditMemoForAnAmount(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.95]);
        $this->refund($this->purchase($order, 61.95), 20);
        [$draft] = $this->memos($order, 'Draft');

        $this->assertSame(['9%' => ['8.34', '0.75'], '21%' => ['9.02', '1.89'], '=' => ['17.36', '2.64']], $this->rowsOf($draft));
    }

    /**
     * The other settings: the highest rate of the goods, and one fixed rate.
     */
    public function testHighestAndFixed(): void
    {
        $this->dutchShop();
        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['ancillary_vat' => 'highest']]);
        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.05]);
        // 30.00 + 6.05 with 21%: 36.05 - 29.79 = 6.26.
        $this->assertSame(
            ['9%' => ['22.94', '2.06'], '21%' => ['29.79', '6.26'], '=' => ['52.73', '8.32']],
            $this->rowsOf(InvoiceService::invoiceForOrder($order))
        );

        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['ancillary_vat' => 'fixed', 'ancillary_fixed_rate' => 0.09]]);
        $order = $this->sale(['Book' => [25, 1, 0.09], 'Mug' => [10, 3, 0.21]], ['Shipping' => 6.05]);
        // 25.00 + 6.05 with 9%: 31.05 - 28.49 = 2.56.
        $this->assertSame(
            ['9%' => ['28.49', '2.56'], '21%' => ['24.79', '5.21'], '=' => ['53.28', '7.77']],
            $this->rowsOf(InvoiceService::invoiceForOrder($order))
        );
    }
}
