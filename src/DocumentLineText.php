<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\OrderItem;
use SilverShop\ORM\FieldType\ShopCurrency;

/**
 * What a document line says about an order item besides its title: the details under it and the quantity with its unit.
 * Only read when the line is made. The line keeps the text, so an issued document stays the same whatever the shop
 * changes later.
 */
class DocumentLineText
{
    /**
     * Plain text, one detail on each line: the size and colour or the contents of a bundle (the item's SubTitle), then
     * what the customer had put on it (silvershop-suite/personalisation).
     */
    public static function details(OrderItem $item): string
    {
        $details = [];
        if ($item->hasMethod('SubTitle')) {
            $details[] = (string) $item->SubTitle();
        }
        if ($item->hasMethod('PersonalisationSummary')) {
            foreach ($item->PersonalisationSummary() as $entry) {
                $details[] = $entry->Label . ': ' . $entry->Value;
            }
        }

        return implode("\n", array_filter(array_map('trim', $details), static fn (string $detail): bool => $detail !== ''));
    }

    /**
     * "3", or "2,375 m²" for a product sold by measure (silvershop-suite/decimal-quantity).
     */
    public static function quantity(float $quantity, ?OrderItem $item = null): string
    {
        $number = rtrim(rtrim(number_format($quantity, 4, '.', ''), '0'), '.');
        $isMeasured = $item && $item->hasMethod('isDecimalLine') && $item->isDecimalLine();
        $unit = $isMeasured && $item->hasMethod('DecimalQuantityUnit') ? (string) $item->DecimalQuantityUnit() : '';

        return trim(str_replace('.', self::decimalSign(), $number) . ' ' . $unit);
    }

    /**
     * The one in the shop's prices, as they are on the same page. Taken from a price, because where it comes from differs:
     * core has a setting for it, silvershop-suite/currency-format follows the language.
     */
    private static function decimalSign(): string
    {
        $price = ShopCurrency::create()->setValue(1.5)->Nice();

        return preg_match('/1(\D)5/u', $price, $match)
            ? $match[1]
            : (string) ShopCurrency::config()->get('decimal_delimiter');
    }
}
