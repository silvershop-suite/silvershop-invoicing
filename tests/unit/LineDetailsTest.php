<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Checkout\OrderProcessor;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\FrozenDocument;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\PdfRenderer;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\Variation\AttributeType;
use SilverShop\Model\Variation\AttributeValue;
use SilverShop\Model\Variation\Variation;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverShop\Page\Product;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;

/**
 * A line says exactly what was sold, and an issued document keeps saying it. The order items of optional modules are
 * stand-ins here ({@see TestDetailedOrderItem}); {@see LineDetailsWithModulesTest} has the real ones.
 */
class LineDetailsTest extends SapphireTest
{
    protected $usesDatabase = true;

    protected static $extra_dataobjects = [TestDetailedOrderItem::class];

    protected function setUp(): void
    {
        parent::setUp();
        Config::modify()->set(ShopCurrency::class, 'decimal_delimiter', ',');
        Config::modify()->set(ShopCurrency::class, 'thousand_delimiter', '.');
    }

    public function testPlainProduct(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->place($this->product()->createItem(3)));

        $this->assertSame('', (string) $invoice->ItemLines()->first()->Details);
        $this->assertStringNotContainsString('class="details"', $invoice->forTemplate());
        $this->assertStringContainsString('<td class="num">3</td>', $invoice->forTemplate());
    }

    public function testVariationSaysSizeAndColour(): void
    {
        $order = $this->place($this->variation()->createItem(1));

        foreach ([InvoiceService::invoiceForOrder($order), CreditMemoService::creditMemoForOrder($order)] as $document) {
            $this->assertStringContainsString('<div class="details">Size:L, Colour:Red</div>', $document->forTemplate());
            $this->assertStringContainsString('SHIRT-L-RED', $document->forTemplate());
            $this->assertStringNotContainsString('SHIRT-PARENT', $document->forTemplate());
        }
    }

    public function testBundleSaysItsContents(): void
    {
        $invoice = InvoiceService::invoiceForOrder(
            $this->place($this->detailed(['Contents' => 'Per bundle: Green tea + 2 × Mug'], 2))
        );

        $this->assertStringContainsString(
            '<div class="details">Per bundle: Green tea + 2 × Mug</div>',
            $invoice->forTemplate()
        );
        $this->assertStringContainsString('<td class="num">2</td>', $invoice->forTemplate());
    }

    public function testEngravingIsThereAndEscaped(): void
    {
        $invoice = InvoiceService::invoiceForOrder(
            $this->place($this->detailed(['Contents' => 'Colour:Blue', 'Engraving' => '<script>x</script> Zoë & Łukasz']))
        );

        $this->assertSame(
            "Colour:Blue\nName: <script>x</script> Zoë & Łukasz",
            $invoice->ItemLines()->first()->Details
        );
        $html = $invoice->forTemplate();
        $this->assertStringContainsString('Name: &lt;script&gt;x&lt;/script&gt; Zoë &amp; Łukasz</div>', $html);
        $this->assertStringNotContainsString('<script>', $html);
    }

    public function testSoldByMeasure(): void
    {
        $order = $this->place($this->detailed(['Measure' => 2.375]));
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertStringContainsString('<td class="num">2,375 m²</td>', $invoice->forTemplate());
        CreditMemoService::creditMemoForInvoice($invoice);

        // As in the prices of the shop, whatever that is.
        Config::modify()->set(ShopCurrency::class, 'decimal_delimiter', '.');
        $this->assertStringContainsString(
            '<td class="num">2.375 m²</td>',
            InvoiceService::invoiceForOrder($order)->forTemplate()
        );
    }

    public function testInvoiceAfterTheShopChangedOrDeletedTheProduct(): void
    {
        $variation = $this->variation();
        $order = $this->place($variation->createItem(1));

        $product = $variation->Product();
        $product->Title = 'Something else';
        $product->write();
        $product->publishRecursive();
        $variation->InternalItemID = 'OTHER';
        $variation->write();
        $variation->publishRecursive();
        $this->assertSoldAsShirt(InvoiceService::invoiceForOrder($this->reload($order)));

        $product->doArchive();
        $this->assertSoldAsShirt(InvoiceService::invoiceForOrder($this->reload($order)));
    }

    public function testIssuedDocumentStaysTheSame(): void
    {
        $variation = $this->variation();
        $order = $this->place($variation->createItem(1), $this->detailed(['Engraving' => 'Anna', 'Measure' => 1.5]));
        $invoice = InvoiceService::invoiceForOrder($order);
        $memo = CreditMemoService::creditMemoForOrder($order);
        $before = [$invoice->forTemplate(), $memo->forTemplate()];

        foreach (AttributeValue::get() as $value) {
            $value->Value = 'Renamed';
            $value->write();
        }
        $item = TestDetailedOrderItem::get()->first();
        $item->update(['Engraving' => 'Bob', 'Measure' => 9.5]);
        $item->write();
        $variation->Product()->doArchive();
        DataObject::flush_and_destroy_cache();

        $this->assertSame($before, [
            $invoice::get()->byID($invoice->ID)->forTemplate(),
            $memo::get()->byID($memo->ID)->forTemplate(),
        ]);
    }

    /**
     * Version 1.2 only had the title, SKU and quantity. Its documents were sent to customers like that.
     */
    public function testDocumentFromBeforeDetailsKeepsItsLines(): void
    {
        $order = $this->place($this->detailed(['Contents' => 'Colour:Blue', 'Engraving' => 'Anna', 'Measure' => 1.5]));
        $invoice = InvoiceService::invoiceForOrder($order);
        DB::query('UPDATE "SilverShop_InvoiceLine" SET "Details" = NULL, "QuantityText" = NULL, "Quantity" = 1.50');
        FrozenDocument::get()->removeAll();
        DataObject::flush_and_destroy_cache();

        $invoice = ShopInvoice::get()->byID($invoice->ID);
        $quantity = (string) $invoice->ItemLines()->first()->Quantity;
        // Cancelling it copies the lines as they are.
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        foreach ([$invoice, $memo] as $document) {
            $html = $document->forTemplate();
            $this->assertStringContainsString('<table class="lines">', $html);
            $this->assertStringContainsString('<td class="desc">Test product<span class="sku">SKU PLAIN</span></td>', $html);
            $this->assertStringContainsString('<td class="num">' . $quantity . '</td>', $html);
            $this->assertStringNotContainsString('Anna', $html);
            $this->assertStringNotContainsString('Colour:Blue', $html);
        }
    }

    public function testCancellingCopiesTheDetails(): void
    {
        $invoice = InvoiceService::invoiceForOrder(
            $this->place($this->detailed(['Engraving' => 'Anna', 'Measure' => 2.375]))
        );
        $html = CreditMemoService::creditMemoForInvoice($invoice)->forTemplate();

        $this->assertStringContainsString('<div class="details">Name: Anna</div>', $html);
        $this->assertStringContainsString('<td class="num">2,375 m²</td>', $html);
    }

    public function testQuantityOfADraftCanBeChanged(): void
    {
        $item = $this->detailed(['Measure' => 2.375]);
        $order = $this->place($item);
        $draft = InvoiceService::invoiceForItems($order, [$item->ID => 2.375]);
        // What MySQL makes of 2.375 in this column.
        DB::query('UPDATE "SilverShop_InvoiceLine" SET "Quantity" = 2.38');
        DataObject::flush_and_destroy_cache();

        $line = ShopInvoiceLine::get()->filter('InvoiceID', $draft->ID)->first();
        $line->Quantity = '2.38';
        $line->write();
        $this->assertSame('2,375 m²', $line->QuantityText);
        $this->assertEqualsWithDelta(23.75, (float) $line->Amount, 0.001, 'saving without a change costs the same');

        $line->Quantity = 1.5;
        $line->write();
        $this->assertSame('1,5 m²', $line->QuantityText);
        $this->assertEqualsWithDelta(15, (float) $line->Amount, 0.001);
    }

    public function testStaffSeeTheDetailsOfADraft(): void
    {
        $item = $this->detailed(['Contents' => 'Colour:Blue']);
        $draft = InvoiceService::invoiceForItems($this->place($item), [$item->ID => 1]);
        $line = $draft->ItemLines()->first();

        $this->assertArrayHasKey('Details', $line->summaryFields());
        $this->assertTrue($line->getCMSFields()->dataFieldByName('Details')->isReadonly());
        $this->assertNull($line->getCMSFields()->dataFieldByName('QuantityText'));
        $this->assertFalse($line->getCMSFields()->dataFieldByName('Quantity')->isReadonly());
    }

    public function testLongTextsMakeAPdf(): void
    {
        $invoice = InvoiceService::invoiceForOrder(
            $this->place($this->detailed(['Engraving' => str_repeat('W', 500) . str_repeat(' ever', 200)]))
        );

        $this->assertStringStartsWith('%PDF', PdfRenderer::pdf($invoice->forTemplate()));
    }

    private function assertSoldAsShirt(ShopInvoice $invoice): void
    {
        $line = $invoice->ItemLines()->first();
        $this->assertSame(
            ['T-shirt', 'Size:L, Colour:Red', 'SHIRT-L-RED'],
            [$line->Title, $line->Details, $line->SKU]
        );
    }

    private function product(string $title = 'Test product', string $sku = 'PLAIN'): Product
    {
        $product = Product::create(['Title' => $title, 'InternalItemID' => $sku, 'BasePrice' => 10]);
        $product->write();
        $product->publishRecursive();

        return $product;
    }

    private function variation(): Variation
    {
        $product = $this->product('T-shirt', 'SHIRT-PARENT');
        $variation = Variation::create(['ProductID' => $product->ID, 'InternalItemID' => 'SHIRT-L-RED', 'Price' => 10]);
        $variation->write();
        foreach (['Size' => 'L', 'Colour' => 'Red'] as $name => $value) {
            $type = AttributeType::create(['Name' => $name, 'Label' => $name]);
            $type->write();
            $product->VariationAttributeTypes()->add($type);
            $attribute = AttributeValue::create(['Value' => $value, 'TypeID' => $type->ID]);
            $attribute->write();
            $variation->AttributeValues()->add($attribute);
        }
        $variation->publishRecursive();

        return $variation;
    }

    private function detailed(array $fields, int $quantity = 1): TestDetailedOrderItem
    {
        $item = TestDetailedOrderItem::create(['ProductID' => $this->product()->ID, 'Quantity' => $quantity]);
        $item->update($fields);

        return $item;
    }

    private function place(OrderItem ...$items): Order
    {
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        $order = Order::create(['Email' => 'customer@example.com']);
        $order->write();
        foreach ($items as $item) {
            $item->OrderID = $order->ID;
            $item->write();
        }
        $processor = OrderProcessor::create($order);
        $this->assertTrue($processor->placeOrder(), (string) $processor->getError());

        return $this->reload($order);
    }

    private function reload(Order $order): Order
    {
        DataObject::flush_and_destroy_cache();

        return Order::get()->byID($order->ID);
    }
}
