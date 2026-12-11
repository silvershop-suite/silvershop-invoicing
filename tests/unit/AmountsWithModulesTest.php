<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Model\Order;
use SilverShop\Model\TaxClass;
use SilverShop\Page\Product;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Manifest\ModuleLoader;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;

/**
 * The same as {@see InvoicedOnceTest} and {@see CreditedAmountTest} with the real optional modules. Each test is skipped when
 * its module isn't installed.
 */
class AmountsWithModulesTest extends SapphireTest
{
    use AmountTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [ExclusiveTaxTestModifier::class, NamedTestModifier::class, TestDetailedOrderItem::class];

    /**
     * Two lamps of 60.50 and 12.10 for shipping, all with 21% VAT. The customer pays 110.00 without it.
     */
    public function testReverseCharge(): void
    {
        $order = $this->reverseCharge();
        $payment = $this->purchase($order, 110);
        $this->assertSame([[
            'Lamp' => [2.0, '121.00'],
            'Shipping' => '12.10',
            'VAT reverse-charged' => '-23.10',
            '=' => '110.00',
        ]], $this->linesOf($this->invoices($order)));
        $this->refund($payment, 20);
        $this->refund($payment);

        $this->assertSame([
            ['Partial refund of invoice INV-2026-00001' => [1.0, '20.00'], '=' => '20.00'],
            ['Rest of invoice INV-2026-00001' => [1.0, '90.00'], '=' => '90.00'],
        ], $this->linesOf($this->memos($order)));
        $this->assertStringContainsString('VAT reverse-charged', $this->memos($order)[0]->forTemplate());
        // The VAT table says it, so no note of its own.
        $this->assertStringNotContainsString('doc__note--reverse-charge', $this->memos($order)[0]->forTemplate());
    }

    public function testReverseChargeInParts(): void
    {
        $order = $this->reverseCharge();
        $lamp = $this->item($order, 'Lamp')->ID;
        InvoiceService::invoiceForItems($order, [$lamp => 1], null, true);
        $this->purchase($order, 110);
        $parts = [
            ['Lamp' => [1.0, '60.50'], 'VAT reverse-charged' => '-10.50', '=' => '50.00'],
            ['Lamp' => [1.0, '60.50'], 'Shipping' => '12.10', 'VAT reverse-charged' => '-12.60', '=' => '60.00'],
        ];
        $this->assertSame($parts, $this->linesOf($this->invoices($order)));

        $other = $this->reverseCharge();
        $this->purchase($other, 110);
        [$invoice] = $this->invoices($other);
        CreditMemoService::creditMemoForItems($invoice, [$this->item($other, 'Lamp')->ID => 1], null, true);
        CreditMemoService::creditMemoForInvoice($invoice);
        $this->assertSame($parts, $this->linesOf($this->memos($other)));
    }

    /**
     * With a rate for the shipping costs, everything on the invoice has the same VAT.
     */
    public function testShippingCostsWithARate(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->taxShipping();
        $order = $this->mugs(['Shipping' => 4.95]);
        $this->refund($this->purchase($order, 54.95), 20);

        $this->assertSame('9.54', $this->linesOf($this->invoices($order))[0]['VAT 21%']);
        $this->assertSame([[
            'Partial refund of invoice INV-2026-00001' => [1.0, '20.00'],
            'VAT 21%' => '3.47',
            '=' => '20.00',
        ]], $this->linesOf($this->memos($order)));
    }

    public function testProductSoldByWeight(): void
    {
        $this->requireModule('silvershop-suite/decimal-quantity');
        $cheese = Product::create([
            'Title' => 'Cheese',
            'BasePrice' => 19.95,
            'QuantityIsDecimal' => true,
            'QuantityUnit' => 'kg',
            'QuantityPrecision' => 3,
        ]);
        $cheese->write();
        $cheese->publishRecursive();
        $order = $this->sale(['Mug' => [10, 1]]);
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ? WHERE "ID" = ?', ['Cart', $order->ID]);
        $item = $cheese->createItem(3, ['QuantityDecimal' => 2.468]);
        $item->OrderID = $order->ID;
        $item->write();
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ?, "Total" = ? WHERE "ID" = ?', ['Unpaid', 59.24, $order->ID]);
        $order = $this->reload($order);

        InvoiceService::invoiceForItems($order, [$item->ID => 1.234], null, true);
        $this->assertSame(1.234, InvoiceService::remainingQuantities($this->reload($order))[$item->ID]);
        $this->purchase($order, 59.24);
        $this->assertTrue(InvoiceService::isFullyInvoiced($this->reload($order)));
        $this->assertSame([[1.234, '24.62'], [1.234, '24.62']], array_column($this->linesOf($this->invoices($order)), 'Cheese'));
        $this->assertStringContainsString('1.234 kg', $this->invoices($order)[1]->forTemplate());
        $this->assertInvoiced($order, 59.24);
    }

    private function reverseCharge(): Order
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->taxShipping();
        $order = $this->sale(['Lamp' => [60.5, 2, 0.21]], [
            'Shipping' => 12.1,
            'Reverse' => ['SilverShop\\VatCompliance\\Modifier\\ReverseChargeModifier', -23.1],
        ]);
        DB::prepared_query(
            'UPDATE "SilverShop_Order" SET "ReverseCharge" = 1, "VATNumber" = ? WHERE "ID" = ?',
            ['DE123456789', $order->ID]
        );

        return $this->reload($order);
    }

    private function taxShipping(): void
    {
        $class = TaxClass::create(['Title' => 'VAT 0.21', 'Rate' => 0.21]);
        $class->write();
        $this->shop(['ShippingTaxClassID' => $class->ID]);
        Config::modify()->merge(
            'SilverShop\\VatCompliance\\Extension\\TaxLineExtension',
            'shipping_modifier_classes',
            [NamedTestModifier::class]
        );
    }

    private function requireModule(string $name): void
    {
        if (!ModuleLoader::inst()->getManifest()->moduleExists($name)) {
            $this->markTestSkipped($name . ' is not installed');
        }
    }
}
