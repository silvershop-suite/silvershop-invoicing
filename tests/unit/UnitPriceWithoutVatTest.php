<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * Gap 4 of the invoicing plan: the unit price without VAT (article 226(8) of Directive 2006/112/EC; article 35a(1)(h) Wet OB).
 * Each line records it when the document is made, with four decimals as EN 16931 allows. The profile says who sees it
 * (`unit_price_display`): in the Netherlands a business (a VAT number or a company name), a consumer sees the price with VAT.
 */
class UnitPriceWithoutVatTest extends SapphireTest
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
     * 10.00 with 21% is 8.2645 without; 19.99 with 9% is 18.3394.
     */
    public function testRecordedWithFourDecimals(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Mug' => [10, 5, 0.21], 'Tea' => [19.99, 2, 0.09], 'Gift' => [5, 1]]));

        $this->assertSame(['Mug' => '8.2645', 'Tea' => '18.3394', 'Gift' => '5.0000'], $this->unitNets($invoice));
    }

    public function testBusinessSeesThePriceWithoutVat(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL', 'Acme B.V.'));

        $this->assertSame('net', $invoice->UnitPriceColumns());
        $html = $this->page($invoice);
        $this->assertStringContainsString('<th class="num">Unit excl. VAT</th> <th class="num">Amount incl. VAT</th>', $html);
        $this->assertStringContainsString('<td class="num">$8.26</td> <td class="num">$50.00</td>', $html);
    }

    public function testConsumerSeesThePriceWithVat(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs()));

        $this->assertSame('gross', $invoice->UnitPriceColumns());
        $html = $this->page($invoice);
        $this->assertStringContainsString('<th class="num">Unit</th> <th class="num">Amount</th>', $html);
        $this->assertStringContainsString('<td class="num">$10.00</td> <td class="num">$50.00</td>', $html);
        $this->assertSame(['Mug' => '8.2645'], $this->unitNets($invoice), 'recorded anyway');
    }

    public function testTheOtherSettings(): void
    {
        $this->dutchShop();
        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['unit_price_display' => 'both']]);
        $html = $this->page(InvoiceService::invoiceForOrder($this->withAddress($this->mugs())));
        $this->assertStringContainsString(
            '<th class="num">Unit excl. VAT</th> <th class="num">Unit incl. VAT</th> <th class="num">Amount incl. VAT</th>',
            $html
        );
        $this->assertStringContainsString('<td class="num">$8.26</td> <td class="num">$10.00</td> <td class="num">$50.00</td>', $html);

        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['unit_price_display' => 'net']]);
        $this->assertSame('net', InvoiceService::invoiceForOrder($this->withAddress($this->mugs()))->UnitPriceColumns());

        Config::modify()->merge(CountryProfile::class, 'profiles', ['NL' => ['unit_price_display' => 'gross']]);
        $this->assertSame('gross', InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL', 'Acme'))->UnitPriceColumns());

        // A shop without a country: as before.
        $this->shop(['InvoiceSellerCountry' => '']);
        $this->assertSame('gross', InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL', 'Acme'))->UnitPriceColumns());
    }

    /**
     * Prices without VAT are the prices without VAT.
     */
    public function testPricesWithoutVat(): void
    {
        $this->dutchShop();
        $order = $this->withAddress(
            $this->sale(['Mug' => [19.99, 3, 0.21]], ['Tax' => [ExclusiveTaxTestModifier::class, 12.59]]),
            'NL',
            'Acme B.V.'
        );
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame(['Mug' => '19.9900'], $this->unitNets($invoice));
        $this->assertStringContainsString('<th class="num">Unit excl. VAT</th> <th class="num">Amount</th>', $this->page($invoice));
    }

    /**
     * A credit memo copies it, and shows it to the same customer.
     */
    public function testCreditMemo(): void
    {
        $this->dutchShop();
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL', 'Acme B.V.'));
        $memo = CreditMemoService::creditMemoForInvoice($invoice);

        $this->assertSame(['Mug' => '8.2645'], $this->unitNets($memo));
        $this->assertStringContainsString('<td class="num">$8.26</td> <td class="num">$50.00</td>', $this->page($memo));
    }

    /**
     * A document from before 1.4 has no unit price without VAT, and keeps its column.
     */
    public function testOlderLines(): void
    {
        $this->dutchShop();
        $order = $this->withAddress($this->mugs(), 'NL', 'Acme B.V.');
        $invoice = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);
        DB::prepared_query('UPDATE "SilverShop_InvoiceLine" SET "UnitNet" = 0 WHERE "InvoiceID" = ?', [$invoice->ID]);

        $this->assertSame('gross', $this->reload($invoice)->UnitPriceColumns());
    }

    /**
     * @return array<string, string>
     */
    private function unitNets($document): array
    {
        $nets = [];
        foreach ($document->ItemLines() as $line) {
            $nets[$line->Title] = number_format((float) $line->UnitNet, 4, '.', '');
        }

        return $nets;
    }
}
