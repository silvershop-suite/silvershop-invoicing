<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\Amount;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentVat;
use SilverShop\Invoicing\FrozenDocument;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverShop\Model\TaxClass;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\Queries\SQLSelect;
use SilverStripe\View\SSViewer;

/**
 * The table under the totals: for each VAT rate the amount without VAT and the VAT, and the totals. Each column adds up to the
 * cent, the table is the total of the document, and its VAT is what the VAT reports count (the VAT summary of the document).
 */
class VatTableTest extends SapphireTest
{
    use AmountTestHelpers;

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

    private const REVERSE_CHARGE = 'SilverShop\\VatCompliance\\Modifier\\ReverseChargeModifier';

    protected function tearDown(): void
    {
        RatedCostTestExtension::$rates = [];
        parent::tearDown();
    }

    public function testOneRate(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());

        $this->assertSame(['21%' => ['41.32', '8.68'], '=' => ['41.32', '8.68']], $this->tableOf($invoice));
        $html = $this->html($invoice);
        $this->assertStringContainsString('<th>VAT rate</th> <th class="num">Excl. VAT</th> <th class="num">VAT</th>', $html);
        $this->assertStringContainsString('<td>21%</td> <td class="num">$41.32</td> <td class="num">$8.68</td>', $html);
        $this->assertStringContainsString(
            '<tr class="vat-table__total"> <td>Total</td> <td class="num">$41.32</td> <td class="num">$8.68</td>',
            $html
        );
        // The table has the VAT that the totals had a line for.
        $this->assertStringNotContainsString('Includes VAT 21%', $html);
        $this->assertReportCounts();
    }

    public function testTwoRatesWithShippingThatHasARate(): void
    {
        RatedCostTestExtension::$rates = ['Shipping' => 0.21];
        $order = $this->sale(['Mug' => [10, 3, 0.21], 'Book' => [25, 1, 0.09]], ['Shipping' => 4.95]);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '9%' => ['22.94', '2.06'],
            '21%' => ['28.88', '6.07'],
            '=' => ['51.82', '8.13'],
        ], $this->tableOf($invoice));
        $this->assertSame('59.95', number_format((float) $invoice->Total, 2));
        $this->assertReportCounts();
    }

    /**
     * Costs that have no rate (without silvershop-suite/vat-compliance, or without a shipping tax class) are without VAT.
     */
    public function testShippingWithoutARate(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs(['Shipping' => 4.95]));

        $this->assertSame([
            '21%' => ['41.32', '8.68'],
            'No VAT' => ['4.95', '0.00'],
            '=' => ['46.27', '8.68'],
        ], $this->tableOf($invoice));
        $this->assertStringContainsString(
            '<td>No VAT</td> <td class="num">$4.95</td> <td class="num">$0.00</td>',
            $this->html($invoice)
        );
    }

    /**
     * The discount is divided over the products in proportion to their price, as core's FlatTax does.
     */
    public function testDiscountOverTwoRates(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->discounted());

        $this->assertSame([
            '9%' => ['20.64', '1.86'],
            '21%' => ['22.31', '4.69'],
            '=' => ['42.95', '6.55'],
        ], $this->tableOf($invoice));
    }

    /**
     * Half a cent for each rate. The cent goes to the lowest rate, and both columns still add up.
     */
    public function testDiscountOfOneCent(): void
    {
        $order = $this->sale(['Mug' => [10, 1, 0.21], 'Book' => [10, 1, 0.09]], ['Discount' => -0.01]);
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '9%' => ['9.17', '0.83'],
            '21%' => ['8.26', '1.73'],
            '=' => ['17.43', '2.56'],
        ], $this->tableOf($invoice));
        $this->assertSame('19.99', number_format((float) $invoice->Total, 2));
    }

    /**
     * The VAT of a rate is rounded once, on all of that rate. Line by line it would be 0.01 three times: 0.03 is 0.0744 off, 0.02
     * is 0.0156 off.
     */
    public function testThreeLinesOfOneCentVat(): void
    {
        $order = $this->sale(['Pin' => [0.03, 1, 0.21], 'Clip' => [0.03, 1, 0.21], 'Tack' => [0.03, 1, 0.21]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['21%' => ['0.07', '0.02'], '=' => ['0.07', '0.02']], $this->tableOf($invoice));

        // Three rates, each with a cent.
        $order = $this->sale(['Pin' => [0.11, 1, 0.09], 'Clip' => [0.05, 1, 0.21], 'Tack' => [0.17, 1, 0.06]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame([
            '6%' => ['0.16', '0.01'],
            '9%' => ['0.10', '0.01'],
            '21%' => ['0.04', '0.01'],
            '=' => ['0.30', '0.03'],
        ], $this->tableOf($invoice));

        // Without VAT in the prices: 3 × 0.0105.
        $order = $this->sale(
            ['Pin' => [0.05, 1, 0.21], 'Clip' => [0.05, 1, 0.21], 'Tack' => [0.05, 1, 0.21]],
            ['Tax' => [ExclusiveTaxTestModifier::class, 0.03]]
        );
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['21%' => ['0.15', '0.03'], '=' => ['0.15', '0.03']], $this->tableOf($invoice));
        $this->assertReportCounts();
    }

    public function testManyLinesAtTwoRates(): void
    {
        RatedCostTestExtension::$rates = ['Shipping' => 0.21];
        $invoice = InvoiceService::invoiceForOrder($this->sale(self::MANY, ['Shipping' => 4.95, 'Discount' => -3.33]));

        $this->assertSame([
            '9%' => ['51.46', '4.63'],
            '21%' => ['80.29', '16.86'],
            '=' => ['131.75', '21.49'],
        ], $this->tableOf($invoice));
        $this->assertSame('153.24', number_format((float) $invoice->Total, 2));
        $this->assertReportCounts();
    }

    /**
     * Prices without VAT: the tax modifier adds it, rounded once, as core's FlatTax does.
     */
    public function testPricesWithoutVat(): void
    {
        $order = $this->sale(
            ['Mug' => [19.99, 3, 0.21], 'Book' => [7.49, 1, 0.09]],
            ['Tax' => [ExclusiveTaxTestModifier::class, 13.27]]
        );
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame([
            '9%' => ['7.49', '0.67'],
            '21%' => ['59.97', '12.60'],
            '=' => ['67.46', '13.27'],
        ], $this->tableOf($invoice));

        $order = $this->sale(self::MANY, ['Discount' => -3.33, 'Tax' => [ExclusiveTaxTestModifier::class, 24.41]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame([
            '9%' => ['56.09', '5.05'],
            '21%' => ['92.20', '19.36'],
            '=' => ['148.29', '24.41'],
        ], $this->tableOf($invoice));
        $this->assertSame('172.70', number_format((float) $invoice->Total, 2));
        $this->assertReportCounts();
    }

    /**
     * Core's FlatTax without tax classes: one rate on the products and on the costs that are before it.
     */
    public function testOneRateOnTopOfEverything(): void
    {
        $order = $this->sale(['Mug' => [10, 5]], ['Shipping' => 5, 'Tax' => [ExclusiveTaxTestModifier::class, 11.55]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['21%' => ['55.00', '11.55'], '=' => ['55.00', '11.55']], $this->tableOf($invoice));

        $order = $this->sale(['Mug' => [10, 5]], ['Tax' => [ExclusiveTaxTestModifier::class, 10.5], 'Shipping' => 5]);
        $this->assertSame([
            '21%' => ['50.00', '10.50'],
            'No VAT' => ['5.00', '0.00'],
            '=' => ['55.00', '10.50'],
        ], $this->tableOf(InvoiceService::invoiceForOrder($order)));

        // With tax classes, FlatTax gives its rate to the products that have none.
        $order = $this->sale(['Mug' => [100, 1, 0.21], 'Gift' => [100, 1]], ['Tax' => [ExclusiveTaxTestModifier::class, 42]]);
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['21%' => ['200.00', '42.00'], '=' => ['200.00', '42.00']], $this->tableOf($invoice));
        $this->assertReportCounts();
    }

    /**
     * VAT that doesn't fit the rates of the lines (here 50 on 100 with 21%). The VAT is that of the summary, and the rows are
     * still the total: a bookkeeper sees that something is wrong with the settings of the shop.
     */
    public function testVatThatDoesNotFitStillAddsUp(): void
    {
        $order = $this->sale(['Mug' => [100, 1, 0.21]], ['Tax' => [ExclusiveTaxTestModifier::class, 50]]);

        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['21%' => ['129.00', '21.00'], '=' => ['129.00', '21.00']], $this->tableOf($invoice));
    }

    /**
     * Each invoice has its own table. Shipping costs are on the last one, and the discount is divided over both.
     */
    public function testPartialInvoices(): void
    {
        RatedCostTestExtension::$rates = ['Shipping' => 0.21];
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [12.5, 2, 0.09]], ['Shipping' => 4.95, 'Discount' => -5]);
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 2], null, true);
        $this->purchase($order, 74.95);
        [$first, $last] = $this->invoices($order);

        $this->assertSame(['21%' => ['15.43', '3.24'], '=' => ['15.43', '3.24']], $this->tableOf($first));
        $this->assertSame([
            '9%' => ['21.40', '1.93'],
            '21%' => ['27.23', '5.72'],
            '=' => ['48.63', '7.65'],
        ], $this->tableOf($last));
        $this->assertSame('18.67', number_format((float) $first->Total, 2));
        $this->assertSame('56.28', number_format((float) $last->Total, 2));
        $this->assertReportCounts();

        // Prices without VAT.
        $order = $this->sale(
            ['Mug' => [100, 1, 0.21], 'Book' => [100, 1, 0.09]],
            ['Tax' => [ExclusiveTaxTestModifier::class, 30]]
        );
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 1], null, true);
        $this->purchase($order, 230);
        [$first, $last] = $this->invoices($order);
        $this->assertSame(['21%' => ['100.00', '21.00'], '=' => ['100.00', '21.00']], $this->tableOf($first));
        $this->assertSame(['9%' => ['100.00', '9.00'], '=' => ['100.00', '9.00']], $this->tableOf($last));
        $this->assertReportCounts();
    }

    /**
     * Credit memos by product. The last one gets the VAT that is left of the invoice, so together they are the invoice.
     */
    public function testCreditMemosByProduct(): void
    {
        $order = $this->discounted();
        $invoice = InvoiceService::invoiceForOrder($order);
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($order, 'Mug')->ID => 1], null, true);
        $rest = CreditMemoService::creditMemoForInvoice($invoice);

        $this->assertSame(['21%' => ['7.44', '1.56'], '=' => ['7.44', '1.56']], $this->tableOf($memo));
        $this->assertSame([
            '9%' => ['20.64', '1.86'],
            '21%' => ['14.87', '3.13'],
            '=' => ['35.51', '4.99'],
        ], $this->tableOf($rest));
        $this->assertSame($this->tableOf($invoice), $this->sumOf([$this->tableOf($memo), $this->tableOf($rest)]));
        $row = '<td>21%</td> <td class="num">$7.44</td> <td class="num">$1.56</td>';
        $this->assertStringContainsString($row, $this->html($memo));
    }

    /**
     * On a draft the table follows the changes of staff.
     */
    public function testDraftFollowsTheQuantities(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->discounted());
        $draft = CreditMemoService::draftForInvoice($invoice);
        $this->assertSame($this->tableOf($invoice), $this->tableOf($draft));

        foreach ($draft->ItemLines() as $line) {
            if ($line->Title === 'Book') {
                $line->delete();
            } else {
                $line->Quantity = 1;
                $line->write();
            }
        }
        $this->assertSame(['21%' => ['7.44', '1.56'], '=' => ['7.44', '1.56']], $this->tableOf($this->reload($draft)));
        $this->assertStringContainsString('<td>21%</td> <td class="num">$7.44</td>', $this->html($this->reload($draft)));
    }

    public function testCreditMemosForAnAmount(): void
    {
        $order = $this->mugs();
        $payment = $this->purchase($order, 50);
        $this->refund($payment, 20);
        $this->refund($payment);
        [$part, $rest] = $this->memos($order);

        $this->assertSame(['21%' => ['16.53', '3.47'], '=' => ['16.53', '3.47']], $this->tableOf($part));
        $this->assertSame(['21%' => ['24.79', '5.21'], '=' => ['24.79', '5.21']], $this->tableOf($rest));
        $memos = $this->sumOf([$this->tableOf($part), $this->tableOf($rest)]);
        $this->assertSame($this->tableOf($this->invoices($order)[0]), $memos);
    }

    /**
     * An amount of an invoice with two rates is a draft, which staff check.
     */
    public function testCreditMemoForAnAmountWithTwoRates(): void
    {
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Book' => [25, 2, 0.09]]);
        $payment = $this->purchase($order, 100);
        $this->refund($payment, 20);
        [$draft] = $this->memos($order, 'Draft');
        $this->assertSame([
            '9%' => ['9.17', '0.83'],
            '21%' => ['8.26', '1.74'],
            '=' => ['17.43', '2.57'],
        ], $this->tableOf($draft));

        foreach ($draft->ItemLines() as $line) {
            $line->Amount = str_contains($line->Title, '21%') ? 12 : 8;
            $line->write();
        }
        $this->reload($draft)->issue();
        $this->refund($payment);
        [$part, $rest] = $this->memos($order);

        $this->assertSame([
            '9%' => ['7.34', '0.66'],
            '21%' => ['9.92', '2.08'],
            '=' => ['17.26', '2.74'],
        ], $this->tableOf($part));
        $this->assertSame([
            '9%' => ['38.53', '3.47'],
            '21%' => ['31.40', '6.60'],
            '=' => ['69.93', '10.07'],
        ], $this->tableOf($rest));
        $memos = $this->sumOf([$this->tableOf($part), $this->tableOf($rest)]);
        $this->assertSame($this->tableOf($this->invoices($order)[0]), $memos);
    }

    /**
     * A currency without cents, and the symbol and separators of the shop.
     */
    public function testOtherCurrencies(): void
    {
        Config::modify()->set(Order::class, 'rounding_precision', 0);
        Config::modify()->set(ShopCurrency::class, 'currency_symbol', '¥');
        Config::modify()->set(ShopCurrency::class, 'decimals', 0);
        $order = $this->sale(['Tea' => [333, 3, 0.1]], ['Discount' => -100]);
        InvoiceService::invoiceForItems($order, [$this->item($order, 'Tea')->ID => 1], null, true);
        $this->purchase($order, 899);
        [$first, $last] = $this->invoices($order);

        $this->assertSame(['10%' => ['273.00', '27.00'], '=' => ['273.00', '27.00']], $this->tableOf($first));
        $this->assertSame(['10%' => ['545.00', '54.00'], '=' => ['545.00', '54.00']], $this->tableOf($last));
        $row = '<td>10%</td> <td class="num">¥545</td> <td class="num">¥54</td>';
        $this->assertStringContainsString($row, $this->html($last));

        Config::modify()->set(Order::class, 'rounding_precision', 2);
        Config::modify()->set(ShopCurrency::class, 'currency_symbol', '€');
        Config::modify()->set(ShopCurrency::class, 'decimals', 2);
        Config::modify()->set(ShopCurrency::class, 'decimal_delimiter', ',');
        Config::modify()->set(ShopCurrency::class, 'thousand_delimiter', '.');
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Bike' => [1234.56, 1, 0.21]]));
        $this->assertSame(['21%' => ['1020.30', '214.26'], '=' => ['1020.30', '214.26']], $this->tableOf($invoice));
        $row = '<td>21%</td> <td class="num">€1.020,30</td> <td class="num">€214,26</td>';
        $this->assertStringContainsString($row, $this->html($invoice));
    }

    /**
     * A document from before version 1.3 keeps what it printed: the VAT in the totals, no table.
     */
    public function testDocumentFromBefore13HasNoTable(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        DB::prepared_query('UPDATE "SilverShop_Invoice" SET "PaymentStatus" = NULL WHERE "ID" = ?', [$invoice->ID]);
        FrozenDocument::get()->removeAll();
        $invoice = $this->reload($invoice);

        $this->assertNull($invoice->VatTable());
        $html = $this->html($invoice);
        $this->assertStringContainsString('Includes VAT 21%', $html);
        $this->assertStringNotContainsString('class="vat-table"', $html);
    }

    /**
     * An issued document is the page that was recorded, also when that has no table.
     */
    public function testIssuedDocumentKeepsItsPage(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->mugs());
        $this->assertStringContainsString('class="vat-table"', FrozenDocument::of($invoice)->html());

        FrozenDocument::of($invoice)->delete();
        FrozenDocument::record($this->reload($invoice), '<html><head></head><body>Recorded before the table</body></html>', true);

        foreach ([$this->reload($invoice)->DocumentPage(), $this->reload($invoice)->forTemplate()] as $page) {
            $this->assertStringContainsString('Recorded before the table', $page);
            $this->assertStringNotContainsString('class="vat-table"', $page);
        }
    }

    /**
     * A shop's own copy of the template from version 1.2 keeps working. The include adds the table.
     */
    public function testOwnCopyOfTheTemplate(): void
    {
        $before = SSViewer::get_themes();
        $themes = ['silvershop-suite/invoicing:/tests/own-copy-theme', '$default'];
        Config::modify()->set(SSViewer::class, 'themes', $themes);
        SSViewer::set_themes($themes);
        try {
            $invoice = InvoiceService::invoiceForOrder($this->mugs());
            $html = $this->html($invoice);
            $include = (string) $invoice->renderWith('SilverShop/Invoicing/Includes/VatTable');
        } finally {
            SSViewer::set_themes($before);
        }

        $this->assertStringContainsString('Includes VAT 21%', $html);
        $this->assertStringNotContainsString('class="vat-table"', $html);
        $this->assertStringContainsString(
            '<td>21%</td> <td class="num">$41.32</td> <td class="num">$8.68</td>',
            (string) preg_replace('/\s+/', ' ', $include)
        );
    }

    /**
     * A document without VAT has no table.
     */
    public function testNoTableWithoutVat(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->sale(['Mug' => [10, 5]], ['Shipping' => 4.95]));

        $this->assertNull($invoice->VatTable());
        $this->assertStringNotContainsString('class="vat-table"', $this->html($invoice));
    }

    /**
     * Reverse charge without a line that says so, such as a credit memo for an amount: the amounts are without VAT.
     */
    public function testReverseChargeOfLines(): void
    {
        $lines = [
            ShopCreditMemoLine::create(['Kind' => 'Item', 'Amount' => 20, 'TaxRate' => 0.21]),
            ShopCreditMemoLine::create(['Kind' => 'Item', 'Amount' => 5, 'TaxRate' => 0.09]),
            ShopCreditMemoLine::create(['Kind' => 'Item', 'Amount' => 2.5, 'TaxRate' => 0]),
        ];

        $this->assertSame(
            ['0.0900' => [5.0, 0.0], '0.2100' => [20.0, 0.0], '0.0000' => [2.5, 0.0]],
            DocumentVat::table($lines, true)
        );
        $this->assertSame(
            ['0.0900' => [4.59, 0.41], '0.2100' => [16.53, 3.47], '0.0000' => [2.5, 0.0]],
            DocumentVat::table($lines)
        );
    }

    /**
     * With silvershop-suite/vat-compliance: the amount without VAT of each rate, which the customer pays the VAT of. Its text is
     * on each rate, and the note with the article under the table.
     */
    public function testReverseCharge(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $order = $this->reverseCharge(['Lamp' => [60.5, 2, 0.21]], ['Shipping' => 12.1, 'Reverse' => -23.1]);
        $payment = $this->purchase($order, 110);
        [$invoice] = $this->invoices($order);

        $this->assertSame(['21%' => ['110.00', '0.00'], '=' => ['110.00', '0.00']], $this->tableOf($invoice));
        $html = $this->html($invoice);
        $this->assertStringContainsString(
            '<td>21% <span class="vat-table__note">VAT reverse-charged</span></td> <td class="num">$110.00</td> '
            . '<td class="num">$0.00</td>',
            $html
        );
        // The row says it, so no note of its own.
        $this->assertStringNotContainsString('doc__note--reverse-charge', $html);

        $this->refund($payment, 20);
        [$memo] = $this->memos($order);
        $this->assertSame(['21%' => ['20.00', '0.00'], '=' => ['20.00', '0.00']], $this->tableOf($memo));
        $rate = '<td>21% <span class="vat-table__note">VAT reverse-charged</span></td>';
        $this->assertStringContainsString($rate, $this->html($memo));
        $this->assertReportCounts();
    }

    /**
     * Each rate has its amount, also with reverse charge. An amount of two rates is a draft, as without reverse charge.
     */
    public function testReverseChargeWithTwoRates(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $order = $this->reverseCharge(['Lamp' => [121, 1, 0.21], 'Book' => [10.9, 2, 0.09]], ['Reverse' => -22.8]);
        $payment = $this->purchase($order, 120);
        [$invoice] = $this->invoices($order);
        $this->assertSame(
            ['9%' => ['20.00', '0.00'], '21%' => ['100.00', '0.00'], '=' => ['120.00', '0.00']],
            $this->tableOf($invoice)
        );

        $this->refund($payment, 30);
        [$draft] = $this->memos($order, 'Draft');
        $this->assertSame(
            ['9%' => ['5.00', '0.00'], '21%' => ['25.00', '0.00'], '=' => ['30.00', '0.00']],
            $this->tableOf($draft)
        );
        $this->reload($draft)->issue();

        $other = $this->reverseCharge(['Lamp' => [121, 1, 0.21], 'Book' => [10.9, 2, 0.09]], ['Reverse' => -22.8]);
        $this->purchase($other, 120);
        [$invoice] = $this->invoices($other);
        $memo = CreditMemoService::creditMemoForItems($invoice, [$this->item($other, 'Book')->ID => 1], null, true);
        $this->assertSame(['9%' => ['10.00', '0.00'], '=' => ['10.00', '0.00']], $this->tableOf($memo));
        $this->assertReportCounts();
    }

    /**
     * The VAT of each rate, of all issued invoices, as the VAT summaries count it; and silvershop-suite/vat-compliance's "VAT by
     * rate" (since 1.5 from the VAT tables of the invoices minus those of the credit memos).
     */
    private function assertReportCounts(): void
    {
        $tables = [];
        foreach (ShopInvoice::get()->filter('Status', 'Issued') as $invoice) {
            $tables[] = $this->tableOf($invoice);
        }
        $counted = [];
        foreach ($this->sumOf($tables) as $rate => [, $vat]) {
            if ($rate !== '=' && $rate !== 'No VAT' && (float) $vat !== 0.0) {
                $counted[$rate] = $vat;
            }
        }

        $query = SQLSelect::create(['TaxRate' => '"il"."TaxRate"', 'Vat' => 'SUM("il"."Amount")'])
            ->setFrom('"SilverShop_InvoiceLine" AS "il"')
            ->addInnerJoin('SilverShop_Invoice', '"i"."ID" = "il"."InvoiceID"', 'i')
            ->addWhere(['"il"."Kind" = ?' => 'Tax', '"i"."Status" = ?' => 'Issued'])
            ->addWhere('"il"."TaxRate" > 0')
            ->setGroupBy('"il"."TaxRate"')
            ->setOrderBy('"il"."TaxRate"', 'ASC');
        $report = [];
        foreach ($query->execute() as $row) {
            $report[DocumentVat::percentage((float) $row['TaxRate'])] = number_format((float) $row['Vat'], 2, '.', '');
        }
        $this->assertSame($counted, $report, 'The VAT in the tables is what the VAT report counts');

        $class = 'SilverShop\\VatCompliance\\Report\\VatByRateReport';
        if (class_exists($class)) {
            // Invoices minus credit memos: the VAT per rate, and everything without VAT together.
            $expected = ['without VAT' => 0];
            foreach ([1 => ShopInvoice::class, -1 => ShopCreditMemo::class] as $sign => $documentClass) {
                foreach ($documentClass::get()->filter('Status', 'Issued') as $document) {
                    foreach ($document->VatTable()?->Rows ?? [] as $row) {
                        $isRate = $row->RateValue > 0 && Amount::cents($row->Vat->getValue()) !== 0;
                        $key = $isRate ? $row->Rate : 'without VAT';
                        $expected[$key] = ($expected[$key] ?? 0) + $sign * Amount::cents($isRate ? $row->Vat->getValue() : $row->Net->getValue());
                    }
                }
            }
            $rows = ['without VAT' => 0];
            foreach ((new $class())->sourceRecords([]) as $row) {
                $isRate = str_ends_with((string) $row->What, '%') && (int) round((float) $row->Vat * 100) !== 0;
                $key = $isRate ? (string) $row->What : 'without VAT';
                $rows[$key] = ($rows[$key] ?? 0) + (int) round((float) ($isRate ? $row->Vat : $row->Net) * 100);
            }
            ksort($rows);
            ksort($expected);
            $this->assertSame($expected, $rows, 'vat-compliance\'s VAT by rate');
        }
    }

    /**
     * The table of a document as rate => [without VAT, VAT], with '=' => the totals. Checks that the rows are the totals, that
     * the totals are the total of the document, and that the VAT of each rate is that of the summary of the document.
     *
     * @return array<string, array{string, string}>
     */
    private function tableOf(ShopInvoice|ShopCreditMemo $document): array
    {
        $table = $document->VatTable();
        $this->assertNotNull($table, 'There is a VAT table');
        $rows = [];
        $net = 0;
        $vat = 0;
        foreach ($table->Rows as $row) {
            $rows[$row->Rate] = [self::money($row->Net), self::money($row->Vat)];
            $net += Amount::cents($row->Net->getValue());
            $vat += Amount::cents($row->Vat->getValue());
        }
        $this->assertSame($net, Amount::cents($table->Net->getValue()), 'The column without VAT adds up');
        $this->assertSame($vat, Amount::cents($table->Vat->getValue()), 'The column with the VAT adds up');
        $this->assertSame(Amount::cents($document->Total), $net + $vat, 'The table is the total of the document');

        $summary = [];
        foreach ($document->Lines()->filter('Kind', 'Tax') as $line) {
            $rate = DocumentVat::percentage((float) $line->TaxRate);
            $summary[$rate] = ($summary[$rate] ?? 0) + Amount::cents($line->Amount);
        }
        foreach ($table->IsReverseCharge ? [] : $table->Rows as $row) {
            if ($row->RateValue > 0) {
                $this->assertSame($summary[$row->Rate] ?? 0, Amount::cents($row->Vat->getValue()), 'The VAT of ' . $row->Rate);
            }
        }
        $rows['='] = [self::money($table->Net), self::money($table->Vat)];

        return $rows;
    }

    /**
     * @param list<array<string, array{string, string}>> $tables
     * @return array<string, array{string, string}>
     */
    private function sumOf(array $tables): array
    {
        $cents = [];
        foreach ($tables as $table) {
            foreach ($table as $rate => [$net, $vat]) {
                $cents[$rate][0] = ($cents[$rate][0] ?? 0) + (int) round((float) $net * 100);
                $cents[$rate][1] = ($cents[$rate][1] ?? 0) + (int) round((float) $vat * 100);
            }
        }
        $order = static fn ($rate): array => [$rate === '=', $rate === 'No VAT', (float) $rate];
        uksort($cents, static fn ($a, $b): int => $order($a) <=> $order($b));
        $money = static fn (int $cents): string => number_format($cents / 100, 2, '.', '');

        return array_map(static fn (array $sum): array => [$money($sum[0]), $money($sum[1])], $cents);
    }

    private static function money(DBField $amount): string
    {
        return number_format((float) $amount->getValue(), 2, '.', '');
    }

    /**
     * The page as it is given, with all white space as one space.
     */
    private function html(ShopInvoice|ShopCreditMemo $document): string
    {
        return (string) preg_replace('/\s+/', ' ', $document->DocumentPage());
    }

    /**
     * Three mugs of 10.00 with 21% VAT and a book of 25.00 with 9%, 5.50 off.
     */
    private function discounted(): Order
    {
        return $this->sale(['Mug' => [10, 3, 0.21], 'Book' => [25, 1, 0.09]], ['Discount' => -5.5]);
    }

    /**
     * An order of which the customer pays the VAT (silvershop-suite/vat-compliance). Shipping costs have 21%.
     *
     * @param array<string, array{float|int, float|int, float}> $items
     * @param array<string, float> $modifiers "Reverse" is the line that takes the VAT off
     */
    private function reverseCharge(array $items, array $modifiers): Order
    {
        $class = TaxClass::get()->filter('Title', 'VAT 0.21')->first()
            ?? TaxClass::create(['Title' => 'VAT 0.21', 'Rate' => 0.21]);
        $class->write();
        $this->shop(['ShippingTaxClassID' => $class->ID]);
        Config::modify()->merge(
            'SilverShop\\VatCompliance\\Extension\\TaxLineExtension',
            'shipping_modifier_classes',
            [NamedTestModifier::class]
        );
        foreach ($modifiers as $title => $amount) {
            $modifiers[$title] = $title === 'Reverse' ? [self::REVERSE_CHARGE, $amount] : $amount;
        }
        $order = $this->sale($items, $modifiers);
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "ReverseCharge" = 1, "VATNumber" = ? WHERE "ID" = ?',
            ['DE123456789', $order->ID]
        );

        return $this->reload($order);
    }

    private function requireModule(string $name): void
    {
        if (!ModuleLoader::inst()->getManifest()->moduleExists($name)) {
            $this->markTestSkipped($name . ' is not installed');
        }
    }

    /**
     * Ten products with prices that are hard to round, five with 9% and five with 21%.
     */
    private const MANY = [
        'Tea' => [3.49, 7, 0.09],
        'Cup' => [12.95, 2, 0.21],
        'Jam' => [4.19, 3, 0.09],
        'Spoon' => [2.99, 5, 0.21],
        'Bread' => [2.79, 1, 0.09],
        'Candle' => [6.66, 3, 0.21],
        'Honey' => [7.77, 1, 0.09],
        'Napkin' => [1.11, 9, 0.21],
        'Cookie' => [0.89, 11, 0.09],
        'Tray' => [23.45, 1, 0.21],
    ];
}
