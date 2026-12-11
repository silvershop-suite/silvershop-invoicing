<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverShop\Page\Product;
use SilverStripe\Assets\Image;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Config\Config;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * A shop with its details filled in, and orders with an address.
 */
trait DocumentTestHelpers
{
    private function setUpShop(): void
    {
        Config::modify()->set(Email::class, 'admin_email', 'shop@example.com');
        $this->shop([
            'InvoiceSellerName' => 'Old Shop Ltd',
            'InvoiceSellerAddress' => "Old Street 1\n1000 AA Oldtown",
            'InvoiceVatNumber' => 'NL000000000B01',
            'InvoiceRegistrationNumber' => '11111111',
            'InvoiceFooterText' => 'Old footer',
            'InvoiceLogoID' => $this->image('old.png', [200, 0, 0])->ID,
        ]);
    }

    private function shop(array $settings): void
    {
        $config = SiteConfig::current_site_config();
        $config->update($settings);
        $config->write();
        DataObject::flush_and_destroy_cache();
    }

    private function image(string $name, array $colour): Image
    {
        $picture = imagecreatetruecolor(300, 90);
        imagefill($picture, 0, 0, imagecolorallocate($picture, ...$colour));
        ob_start();
        imagepng($picture);
        $image = Image::create();
        $image->setFromString(ob_get_clean(), $name);
        $image->write();
        $image->publishSingle();

        return $image;
    }

    /**
     * A placed order of 5 × 10.
     */
    private function order(array $fields = []): Order
    {
        $product = Product::create(['Title' => 'Mug', 'InternalItemID' => 'MUG', 'BasePrice' => 10]);
        $product->write();
        $product->publishRecursive();

        $address = Address::create([
            'FirstName' => 'Anna',
            'Surname' => 'Old',
            'Address' => 'Customer Street 1',
            'City' => 'Oldtown',
            'PostalCode' => 'CT1 1AA',
            'State' => 'Kent',
            'Country' => 'GB',
        ]);
        $address->write();

        $status = $fields['Status'] ?? 'Unpaid';
        $order = Order::create(['Status' => 'Cart'] + $fields + [
            'Email' => 'anna@example.com',
            'FirstName' => 'Anna',
            'Surname' => 'Old',
            'ShippingAddressID' => $address->ID,
            'BillingAddressID' => $address->ID,
        ]);
        $order->write();
        $item = $product->createItem(5);
        $item->OrderID = $order->ID;
        $item->write();
        $order = $this->reload($order);
        $order->calculate();
        $order->write();
        if ($status !== 'Cart') {
            $order->Items()->first()->onPlacement();
            $order->Status = $status;
            $order->write();
        }

        return $this->reload($order);
    }

    private function pay(Order $order, float $amount, string $status = 'Captured', string $gateway = 'Manual'): Payment
    {
        $payment = Payment::create()->init($gateway, $amount, 'EUR');
        $payment->OrderID = $order->ID;
        $payment->write();
        $payment->Status = $status;
        $payment->write();

        return $payment;
    }

    /**
     * @template T of DataObject
     * @param T $record
     * @return T
     */
    private function reload(DataObject $record): DataObject
    {
        DataObject::flush_and_destroy_cache();

        return $record::get()->byID($record->ID);
    }
}
