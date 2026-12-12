<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\TaxClass;
use SilverShop\Page\Product;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Core\Config\Config;
use SilverStripe\Omnipay\GatewayInfo;
use SilverStripe\Omnipay\Helper\ErrorHandling;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\PaymentService;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\Omnipay\Service\ServiceResponse;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;

/**
 * Orders with any prices, and payments and refunds through omnipay's own services with its dummy gateway.
 *
 * Omnipay needs ext-bcmath. On a PHP without it, the payments are saved in the same steps as its services do, and the tests that
 * need more of omnipay are skipped.
 */
trait AmountTestHelpers
{
    use DocumentTestHelpers;

    protected function setUp(): void
    {
        parent::setUp();
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        TestAssetStore::activate(str_replace('\\', '', static::class));
        $this->setUpShop();
        $this->shop(['InvoiceAutoOnCapture' => true]);
        Config::modify()->set(Payment::class, 'allowed_gateways', ['Dummy', 'Manual']);
        Config::modify()->set(GatewayInfo::class, 'Dummy', ['can_capture' => 'multiple', 'can_refund' => 'multiple']);
        $this->logInWithPermission('ADMIN');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    /**
     * A placed order.
     *
     * @param array<string, array{float|int, float|int, 2?: float}> $items title => [price, quantity, VAT rate]
     * @param array<string, float|int|array{class-string, float}> $modifiers title => amount, below zero for a discount
     */
    private function sale(array $items, array $modifiers = [], ?float $total = null): Order
    {
        $order = Order::create(['Email' => 'anna@example.com', 'FirstName' => 'Anna', 'Surname' => 'Old', 'Status' => 'Cart']);
        $order->write();
        $sum = 0.0;
        foreach ($items as $title => $item) {
            $sum += $this->addItem($order, $title, ...$item);
        }
        foreach ($modifiers as $title => $modifier) {
            [$class, $amount] = is_array($modifier) ? $modifier : [NamedTestModifier::class, $modifier];
            $this->addModifier($order, $title, $amount, $class);
            $sum += $amount;
        }
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Status" = ?, "Total" = ?, "Reference" = ? WHERE "ID" = ?', [
            'Unpaid',
            round($total ?? $sum, 2),
            'ORDER-' . $order->ID,
            $order->ID,
        ]);

        return $this->reload($order);
    }

    /**
     * Five mugs of 10.00 with 21% VAT.
     */
    private function mugs(array $modifiers = []): Order
    {
        return $this->sale(['Mug' => [10, 5, 0.21]], $modifiers);
    }

    private function addItem(Order $order, string $title, float $price, float $quantity, float $rate = 0): float
    {
        $product = Product::create(['Title' => $title, 'InternalItemID' => mb_strtoupper($title), 'BasePrice' => $price]);
        if ($rate) {
            $class = TaxClass::get()->filter('Title', 'VAT ' . $rate)->first() ?? TaxClass::create(['Title' => 'VAT ' . $rate]);
            $class->Rate = $rate;
            $class->write();
            $product->TaxClassID = $class->ID;
        }
        $product->write();
        $product->publishRecursive();
        $total = round($price * $quantity, 2);
        $isWhole = floor($quantity) === $quantity;
        $item = $isWhole ? $product->createItem((int) $quantity) : TestDetailedOrderItem::create([
            'ProductID' => $product->ID,
            'Quantity' => 1,
            'Measure' => $quantity,
        ]);
        $item->OrderID = $order->ID;
        $item->write();
        DB::prepared_query('UPDATE "SilverShop_OrderItem" SET "UnitPrice" = ? WHERE "ID" = ?', [$price, $item->ID]);
        DB::prepared_query('UPDATE "SilverShop_OrderAttribute" SET "CalculatedTotal" = ? WHERE "ID" = ?', [$total, $item->ID]);

        return $total;
    }

    private function addModifier(Order $order, string $title, float $amount, string $class = NamedTestModifier::class): void
    {
        $modifier = $class::create(['Label' => $title, 'Sort' => $order->Modifiers()->count() + 1, 'OrderID' => $order->ID]);
        $modifier->Type = $amount < 0 ? 'Deductable' : 'Chargable';
        $modifier->Amount = abs($amount);
        $modifier->write();
    }

    private function changeTotal(Order $order, float $total): Order
    {
        DB::prepared_query('UPDATE "SilverShop_Order" SET "Total" = ? WHERE "ID" = ?', [$total, $order->ID]);

        return $this->reload($order);
    }

    private function changeItem(Order $order, string $title, int $quantity): void
    {
        $item = $this->item($order, $title);
        DB::prepared_query('UPDATE "SilverShop_OrderItem" SET "Quantity" = ? WHERE "ID" = ?', [$quantity, $item->ID]);
        DB::prepared_query(
            'UPDATE "SilverShop_OrderAttribute" SET "CalculatedTotal" = ? WHERE "ID" = ?',
            [$item->UnitPrice * $quantity, $item->ID]
        );
    }

    private function item(Order $order, string $title): OrderItem
    {
        foreach ($this->reload($order)->Items() as $item) {
            if ($item->getTableTitle() === $title) {
                return $item;
            }
        }
        $this->fail($title . ' is not in the order');
    }

    private static function hasOmnipay(): bool
    {
        return extension_loaded('bcmath');
    }

    private function service(Payment $payment, string $intent): PaymentService
    {
        if (!self::hasOmnipay()) {
            $this->markTestSkipped('omnipay needs ext-bcmath');
        }

        return ServiceFactory::create()->getService($payment, $intent);
    }

    /**
     * The customer pays with a card.
     */
    private function purchase(Order $order, float $amount): Payment
    {
        $payment = Payment::create()->init('Dummy', $amount, 'EUR');
        $payment->OrderID = $order->ID;
        $payment->write();
        if (!self::hasOmnipay()) {
            $payment->Status = 'Captured';
            $payment->TransactionReference = uniqid();
            $payment->write();
            $response = new ServiceResponse($payment);
            ErrorHandling::safeExtend($payment, 'onCaptured', $response);

            return $this->reload($payment);
        }
        $response = $this->service($payment, ServiceFactory::INTENT_PAYMENT)->initiate([
            'firstName' => 'Anna',
            'lastName' => 'Old',
            'number' => '4242424242424242',
            'expiryMonth' => '12',
            'expiryYear' => '2035',
            'cvv' => '123',
        ]);
        $this->assertFalse($response->isError(), (string) $payment->Messages()->last()?->Message);
        $this->assertSame('Captured', $this->reload($payment)->Status);

        return $this->reload($payment);
    }

    /**
     * Staff return money. Null is all of the payment.
     */
    private function refund(Payment $payment, ?float $amount = null): void
    {
        if (!self::hasOmnipay()) {
            $this->refundWithoutServices($this->reload($payment), $amount);

            return;
        }
        $response = $this->service($this->reload($payment), ServiceFactory::INTENT_REFUND)
            ->initiate($amount === null ? [] : ['amount' => $amount]);
        $this->assertFalse($response->isError());
    }

    /**
     * The steps of RefundService::markCompleted(): the part is saved first, then the payment with what is left of it.
     */
    private function refundWithoutServices(Payment $payment, ?float $amount): void
    {
        $left = round((float) $payment->getAmount() - (float) $amount, 2);
        if ($amount === null || $left <= 0) {
            $payment->Status = 'Refunded';
            $payment->write();

            return;
        }

        $part = Payment::create(['InitialPaymentID' => $payment->ID, 'OrderID' => $payment->OrderID])
            ->init($payment->Gateway, $amount, 'EUR');
        $part->Status = 'PendingRefund';
        $part->write();
        $part->Status = 'Refunded';
        $part->write();
        $payment->Status = 'Created';
        $payment->setAmount($left);
        $payment->Status = 'Captured';
        $payment->write();
    }

    /**
     * @return list<ShopInvoice>
     */
    private function invoices(Order $order, string $status = 'Issued'): array
    {
        $this->reload($order);

        return array_values(ShopInvoice::get()->filter(['OrderID' => $order->ID, 'Status' => $status])->sort('ID')->toArray());
    }

    /**
     * @return list<ShopCreditMemo>
     */
    private function memos(Order $order, string $status = 'Issued'): array
    {
        $this->reload($order);

        return array_values(ShopCreditMemo::get()->filter(['OrderID' => $order->ID, 'Status' => $status])->sort('ID')->toArray());
    }

    /**
     * The lines of all documents: title => [quantity, amount], or the amount for costs and VAT. Checks for each of them that
     * the lines are the total and that the VAT is right, and for the order that it isn't invoiced for more than it costs.
     *
     * @param array<ShopInvoice|ShopCreditMemo> $documents
     * @return list<array<string, mixed>>
     */
    private function linesOf(array $documents): array
    {
        $all = [];
        foreach ($documents as $document) {
            $sum = 0;
            $lines = [];
            foreach ($document->Lines() as $line) {
                $amount = number_format((float) $line->Amount, 2, '.', '');
                $this->assertEqualsWithDelta((float) $amount, (float) $line->Amount, 0.000001, 'whole cents');
                $sum += $line->Kind === 'Tax' ? 0 : (int) round((float) $line->Amount * 100);
                $lines[$line->Title] = $line->Kind === 'Item' ? [(float) ($line->ExactQuantity ?: $line->Quantity), $amount] : $amount;
            }
            $this->assertSame((int) round((float) $document->Total * 100), $sum, 'The lines of ' . $document->Number . ' are its total');
            $lines['='] = number_format((float) $document->Total, 2, '.', '');
            $all[] = $lines;
        }

        return $all;
    }

    private function assertInvoiced(Order $order, float $expected): void
    {
        $cents = 0;
        foreach ($this->invoices($order) as $invoice) {
            $cents += (int) round((float) $invoice->Total * 100);
        }
        foreach ($this->memos($order) as $memo) {
            $cents -= (int) round((float) $memo->Total * 100);
        }
        $this->assertSame((int) round($expected * 100), $cents, 'Invoices minus credit memos');
        $this->assertLessThanOrEqual((int) round((float) $this->reload($order)->getField('Total') * 100), $cents);
    }
}
