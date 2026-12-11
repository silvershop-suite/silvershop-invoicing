<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;
use SilverShop\Model\TaxClass;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\i18n\i18n;

/**
 * Gap 2 of the invoicing plan: each amount without VAT says why (article 226(11), (11a) and (14) of Directive 2006/112/EC;
 * article 35a(1)(l), (m) and (p) Wet OB), instead of "No VAT" for everything. The VAT table has a row per category; the margin
 * scheme and the small business scheme show no VAT at all, only their text.
 */
class VatCategoryTest extends SapphireTest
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

    public function testZeroRate(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Newspaper' => [3, 2]]);
        $this->classify($order, 'Newspaper', $this->taxClass('Zero rate', 0, 'zero'));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '21%' => ['41.32', '8.68'],
            '0%' => ['6.00', '0.00'],
            '=' => ['47.32', '8.68'],
        ], $this->rowsOf($invoice));
        $this->assertSame('Z', $invoice->Lines()->filter('Title', 'Newspaper')->first()->TaxCategory);
        $this->assertSame('S', $invoice->Lines()->filter('Title', 'Mug')->first()->TaxCategory);
        $this->assertSame('NL', $invoice->Lines()->filter('Title', 'Mug')->first()->TaxCountry);
    }

    /**
     * Each reason its own row, with the text of the tax class.
     */
    public function testExempt(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Course' => [100, 1], 'Lesson' => [40, 1]]);
        $this->classify($order, 'Course', $this->taxClass('Education', 0, 'exempt', 'Article 11(1)(o) Wet OB'));
        $this->classify($order, 'Lesson', $this->taxClass('Sport', 0, 'exempt', 'Article 11(1)(e) Wet OB'));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '21%' => ['41.32', '8.68'],
            'Exempt from VAT Article 11(1)(e) Wet OB' => ['40.00', '0.00'],
            'Exempt from VAT Article 11(1)(o) Wet OB' => ['100.00', '0.00'],
            '=' => ['181.32', '8.68'],
        ], $this->rowsOf($invoice));
        $html = $this->page($invoice);
        $this->assertStringContainsString('<td>Exempt from VAT <span class="vat-table__note">Article 11(1)(o) Wet OB</span></td>', $html);
    }

    /**
     * Second-hand goods under the margin scheme: no VAT on the document (Belastingdienst: "U mag geen btw op de factuur
     * vermelden"), and the text. The VAT summary has none of it.
     */
    public function testMarginScheme(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Used camera' => [150, 1]]);
        $this->classify($order, 'Used camera', $this->taxClass('Margin', 0.21, 'margin'));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertSame([
            '21%' => ['41.32', '8.68'],
            '=' => ['41.32', '8.68'],
            'texts' => ['Margin scheme: second-hand goods' => '150.00'],
        ], $this->rowsOf($invoice));
        $this->assertSame(['VAT 21%' => '8.68'], $this->summaryOf($invoice));
        $line = $invoice->Lines()->filter('Title', 'Used camera')->first();
        $this->assertSame(['F', 'VATEX-EU-F'], [$line->TaxCategory, $line->ExemptionCode]);
        $html = $this->page($invoice);
        $this->assertStringContainsString('<div class="details vat-note">Margin scheme: second-hand goods</div>', $html);
        $this->assertStringContainsString('<tr><td>Margin scheme: second-hand goods</td><td class="num">$150.00</td></tr>', $html);

        // Only margin goods: no table, the text.
        $order = $this->sale(['Used lens' => [80, 1]]);
        $this->classify($order, 'Used lens', TaxClass::get()->filter('Title', 'Margin')->first());
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertSame(['texts' => ['Margin scheme: second-hand goods' => '80.00']], $this->rowsOf($invoice));
        $this->assertSame([], $this->summaryOf($invoice));
        $this->assertStringNotContainsString('class="vat-table"', $this->page($invoice));
        $this->assertStringNotContainsString('VAT 21%', $this->page($invoice));
    }

    /**
     * The small business scheme (KOR): no VAT on any document, and the text. The shop sets its tax classes to 0% itself: a class
     * with a rate gives a warning.
     */
    public function testSmallBusinessScheme(): void
    {
        $this->dutchShop(['InvoiceSmallBusiness' => true]);
        $order = $this->sale(['Mug' => [10, 5, 0.21]], ['Shipping' => 4.95]);
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);
        $this->assertStringContainsString('Set the rate of these tax classes to 0% too', implode(' ', $draft->checkBeforeIssue()->warnings));
        $draft->delete();

        $invoice = InvoiceService::invoiceForOrder($order);
        $text = 'Exempt from VAT under the small business scheme for entrepreneurs (KOR)';
        $this->assertSame(['texts' => [$text => '54.95']], $this->rowsOf($invoice));
        $this->assertSame([], $this->summaryOf($invoice));
        $this->assertTrue((bool) $invoice->SmallBusiness);
        $html = $this->page($invoice);
        $this->assertStringContainsString($text, $html);
        $this->assertStringNotContainsString('VAT 21%', $html);
        $this->assertStringNotContainsString('class="vat-table"', $html);
    }

    /**
     * The texts of the categories that silvershop-suite/vat-compliance decides, here from a test decider: intra-Community
     * supply, reverse charge, export, outside the scope. In English and in Dutch.
     */
    public function testTextsOfTheCategories(): void
    {
        $this->dutchShop();
        $this->useTestDecider();
        TestTaxDecider::$categories = ['LAMP' => ['K'], 'EBOOK' => ['AE', true], 'CHAIR' => ['G'], 'TALK' => ['O', true]];
        $items = ['Lamp' => [100, 1, 0.21], 'Ebook' => [20, 1, 0.09], 'Chair' => [50, 1, 0.21], 'Talk' => [30, 1, 0.21]];
        $invoice = InvoiceService::invoiceForOrder($this->sale($items));

        $this->assertSame([
            'Intra-Community supply, article 138(1) Directive 2006/112/EC' => ['100.00', '0.00'],
            'Reverse charge' => ['20.00', '0.00'],
            'Export, 0% (article 146 Directive 2006/112/EC)' => ['50.00', '0.00'],
            'Outside the scope of VAT' => ['30.00', '0.00'],
            '=' => ['200.00', '0.00'],
        ], $this->rowsOf($invoice));
        $this->assertSame([], $this->summaryOf($invoice));
        // Without silvershop-suite/vat-compliance the order has no VAT number of the customer, which such an invoice needs.
        $this->assertFalse($invoice->isIssued());
        $this->assertStringContainsString('needs its VAT number', (string) $invoice->IssueProblem);
        $lamp = $invoice->Lines()->filter('Title', 'Lamp')->first();
        $this->assertSame(['K', 'VATEX-EU-IC', '0.2100'], [$lamp->TaxCategory, $lamp->ExemptionCode, number_format((float) $lamp->TaxRate, 4)]);
        $this->assertTrue((bool) $invoice->Lines()->filter('Title', 'Ebook')->first()->IsService);

        i18n::config()->set('default_locale', 'nl_NL');
        $invoice = InvoiceService::invoiceForOrder($this->sale($items));
        $this->assertSame([
            'Intracommunautaire levering, art. 138 lid 1 Richtlijn 2006/112/EG',
            'Btw verlegd',
            'Uitvoer, 0% (art. 146 Richtlijn 2006/112/EG)',
            'Buiten de werkingssfeer van de btw',
            '=',
        ], array_keys($this->withLocale($invoice)));
    }

    /**
     * With a Dutch profile, nothing on a document reads "No VAT" any more: shipping follows the goods, a 0% class is the zero
     * rate. A product without a tax class still has no category.
     */
    public function testNoVatIsGone(): void
    {
        $this->dutchShop();
        $order = $this->sale(['Mug' => [10, 5, 0.21], 'Map' => [5, 1]], ['Shipping' => 4.95]);
        $this->classify($order, 'Map', $this->taxClass('Zero', 0));
        $invoice = InvoiceService::invoiceForOrder($order);

        $this->assertStringNotContainsString('No VAT', $this->page($invoice));
        $this->assertSame(VatCategory::ZERO, $invoice->Lines()->filter('Title', 'Map')->first()->TaxCategory);
    }

    /**
     * Puts a product of the order in a tax class.
     */
    private function classify(Order $order, string $title, TaxClass $class): void
    {
        $product = $this->item($order, $title)->Buyable();
        $product->TaxClassID = $class->ID;
        $product->write();
        $product->publishRecursive();
    }

    /**
     * @return array<string, mixed>
     */
    private function withLocale($invoice): array
    {
        return $invoice::withLocale((string) $invoice->Locale, fn (): array => $this->rowsOf($invoice));
    }
}
