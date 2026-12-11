<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Checkout\OrderProcessor;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DataObject;

/**
 * The same as {@see LineDetailsTest} with the real optional modules. Each test is skipped when its module isn't installed.
 */
class LineDetailsWithModulesTest extends SapphireTest
{
    protected $usesDatabase = true;

    public function testBundleWithAChoice(): void
    {
        $this->requireModule('silvershop-suite/product-bundles');
        $bundle = \SilverShop\ProductBundles\Page\BundleProduct::create(['Title' => 'Breakfast set', 'BasePrice' => 40]);
        $bundle->write();
        $items = [];
        foreach (['Mug' => [2, false], 'Green tea' => [1, true], 'Coffee' => [1, true]] as $title => [$quantity, $optional]) {
            $items[$title] = \SilverShop\ProductBundles\Model\BundleItem::create([
                'BundleID' => $bundle->ID,
                'ProductID' => $this->product($title)->ID,
                'Quantity' => $quantity,
                'Optional' => $optional,
            ]);
            $items[$title]->write();
        }
        $bundle->publishRecursive();
        $line = $this->invoicedLine($bundle, 2, ['SelectedItemIDs' => [$items['Green tea']->ID]]);

        $this->assertSame('Per bundle: Green tea + 2 × Mug', $line->Details);
        $this->assertSame('2', $line->QuantityText);
    }

    public function testEngravedProduct(): void
    {
        $this->requireModule('silvershop-suite/personalisation');
        $line = $this->invoicedLine($this->product('Pen'), 1, [
            'PersonalisationHash' => md5('x'),
            'PersonalisationData' => '[{"key":"pf1","label":"Name","type":"Text","value":"Zoë & Łukasz"}]',
        ]);

        $this->assertSame('Name: Zoë & Łukasz', $line->Details);
        $html = $line->Invoice()->forTemplate();
        $this->assertSame(1, substr_count($html, 'Łukasz'), 'the module has its own field on the line too');
    }

    public function testProductSoldByMeasure(): void
    {
        $this->requireModule('silvershop-suite/decimal-quantity');
        $carpet = $this->product('Carpet', ['QuantityIsDecimal' => true, 'QuantityUnit' => 'm²', 'QuantityPrecision' => 3]);
        $line = $this->invoicedLine($carpet, 3, ['QuantityDecimal' => 2.375]);

        $this->assertMatchesRegularExpression('/^2[.,]375 m²$/u', $line->QuantityText);
        $this->assertEqualsWithDelta(23.75, (float) $line->Amount, 0.001);
    }

    private function requireModule(string $name): void
    {
        if (!ModuleLoader::inst()->getManifest()->moduleExists($name)) {
            $this->markTestSkipped($name . ' is not installed');
        }
    }

    private function product(string $title, array $fields = []): Product
    {
        $product = Product::create(['Title' => $title, 'BasePrice' => 10] + $fields);
        $product->write();
        $product->publishRecursive();

        return $product;
    }

    private function invoicedLine(Product $product, int $quantity, array $fields): ShopInvoiceLine
    {
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        $order = Order::create(['Email' => 'customer@example.com']);
        $order->write();
        $item = $product->createItem($quantity, $fields);
        $item->OrderID = $order->ID;
        $item->write();
        $processor = OrderProcessor::create($order);
        $this->assertTrue($processor->placeOrder(), (string) $processor->getError());
        DataObject::flush_and_destroy_cache();

        return InvoiceService::invoiceForOrder(Order::get()->byID($order->ID))->ItemLines()->first();
    }
}
