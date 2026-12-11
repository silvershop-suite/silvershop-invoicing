<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;

/**
 * Money on a document. Amounts are compared and divided in whole cents, never as floats.
 */
final class Amount
{
    public static function round(float|int|string|null $amount): float
    {
        return round((float) $amount, self::decimals());
    }

    /**
     * In the smallest unit of the currency.
     */
    public static function cents(float|int|string|null $amount): int
    {
        return (int) round(self::round($amount) * 10 ** self::decimals());
    }

    /**
     * The other way round: from the smallest unit of the currency.
     */
    public static function fromCents(int $cents): float
    {
        return self::round($cents / 10 ** self::decimals());
    }

    /**
     * Divides an amount in proportion to the weights. The parts are rounded and still add up to the amount: the cents that
     * are left go to the parts that lost most by the rounding.
     *
     * @param array<array-key, float> $weights
     * @return array<array-key, float>
     */
    public static function split(float $amount, array $weights): array
    {
        $cents = self::cents($amount);
        $all = array_sum($weights);
        if (!$weights || $all <= 0) {
            return array_map(static fn (): float => 0.0, $weights);
        }

        $exact = array_map(static fn (float $weight): float => $cents * $weight / $all, $weights);
        $parts = array_map(static fn (float $part): int => (int) floor(round($part, 6)), $exact);
        $lost = [];
        foreach ($exact as $key => $part) {
            $lost[$key] = $part - $parts[$key];
        }
        arsort($lost);
        foreach (array_slice(array_keys($lost), 0, max(0, $cents - array_sum($parts))) as $key) {
            $parts[$key]++;
        }

        return array_map(static fn (int $part): float => self::round($part / 10 ** self::decimals()), $parts);
    }

    /**
     * As plain text, for a message.
     */
    public static function nice(float $amount): string
    {
        return strip_tags(ShopCurrency::create()->setValue($amount)->Nice());
    }

    /**
     * The columns have two decimals.
     */
    private static function decimals(): int
    {
        return max(0, min(2, (int) Order::config()->get('rounding_precision')));
    }
}
