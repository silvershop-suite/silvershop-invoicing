<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Modifiers\Tax\Base as TaxModifier;
use SilverStripe\ORM\DataObject;

/**
 * The VAT on a document, from its own lines.
 *
 * Most shops have prices with VAT: it is taken out of them, and the summary says how much there was. In a shop with prices
 * without VAT a tax modifier adds it, so it has a line in the totals. With reverse charge (silvershop-suite/vat-compliance) a
 * line takes the VAT out of the prices, because the customer pays it.
 */
class DocumentVat
{
    /**
     * Removes the VAT from an order when the customer has to pay it (silvershop-suite/vat-compliance).
     */
    private const REVERSE_CHARGE = 'SilverShop\\VatCompliance\\Modifier\\ReverseChargeModifier';

    /** The prices have the VAT in them. */
    private const IN_PRICES = 'in';

    /** A tax modifier adds the VAT to the prices. */
    private const ADDED = 'added';

    /** A line takes the VAT out of the prices: reverse charge. */
    private const REMOVED = 'removed';

    /**
     * What each rate has on a document. A discount is divided over the products in proportion to their price, as core's
     * FlatTax does. Shipping costs have a rate with silvershop-suite/vat-compliance.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array<string, array{float, float}> rate => the amount on the document, and the VAT that is charged in it. Rate 0 is
     *     without VAT. With reverse charge the amounts are without VAT, and there is no VAT.
     */
    public static function perRate(array $lines): array
    {
        [$amounts, $vat, $how] = self::parts($lines);
        $perRate = [];
        foreach ($amounts as $rate => $amount) {
            $perRate[$rate] = match ($how) {
                self::ADDED => [Amount::round($amount + $vat[$rate]), $vat[$rate]],
                self::REMOVED => [Amount::round($amount - $vat[$rate]), 0.0],
                default => [$amount, $vat[$rate]],
            };
        }

        return $perRate;
    }

    /**
     * The VAT table of a document: for each rate the amount without VAT and the VAT.
     *
     * The VAT of a rate is that of the VAT summary of the document (its Tax lines, which the VAT reports count), and the amount
     * without VAT is what is left of that rate. With prices without VAT it is the other way round: the amount is that of the
     * lines, and the VAT is in the summary. Together the rows are the total of the document, to the cent.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines all lines of the document, with its VAT summary
     * @param bool $isReverseCharge whether the customer pays the VAT, also when no line says so (a credit memo for an amount)
     * @return array<string, array{float, float}> rate => [without VAT, VAT]. From the lowest rate to the highest, then rate 0:
     *     what has no VAT.
     */
    public static function table(array $lines, bool $isReverseCharge = false): array
    {
        $others = [];
        $summary = [];
        foreach ($lines as $line) {
            if ($line->Kind !== 'Tax') {
                $others[] = $line;
            } elseif ((float) $line->TaxRate > 0) {
                $rate = self::key((float) $line->TaxRate);
                $summary[$rate] = ($summary[$rate] ?? 0) + Amount::cents($line->Amount);
            }
        }

        [$amounts, $vat, $how] = self::parts($others);
        $isReverseCharge = $isReverseCharge || $how === self::REMOVED;
        $rows = [];
        foreach ($amounts as $rate => $amount) {
            $cents = Amount::cents($amount);
            $inIt = Amount::cents($vat[$rate]);
            if ($isReverseCharge) {
                $rows[$rate] = [$how === self::REMOVED ? $cents - $inIt : $cents, 0];
                continue;
            }
            $charged = $summary ? ($summary[$rate] ?? 0) : $inIt;
            $rows[$rate] = [$how === self::ADDED ? $cents : $cents - $charged, $charged];
        }
        foreach ($isReverseCharge ? [] : $summary as $rate => $charged) {
            $rows[$rate] ??= [0, $charged];
        }

        // The rates are less or more than the lines only when those don't fit each other, such as VAT on top of the prices
        // that isn't that of their rates. The rows are still the total; the VAT stays that of the summary.
        $total = 0;
        foreach ($others as $line) {
            $total += Amount::cents($line->Amount);
        }
        $rows = array_filter($rows, static fn (array $row): bool => $row !== [0, 0]);
        $left = $total - array_sum(array_map('array_sum', $rows));
        if ($left !== 0) {
            $biggest = array_key_first($rows) === null ? self::key(0) : self::biggest($rows);
            $rows[$biggest] = [($rows[$biggest][0] ?? 0) + $left, $rows[$biggest][1] ?? 0];
        }

        uksort($rows, static fn (string $a, string $b): int => [(float) $a <= 0, (float) $a] <=> [(float) $b <= 0, (float) $b]);

        return array_map(
            static fn (array $row): array => [Amount::fromCents($row[0]), Amount::fromCents($row[1])],
            $rows
        );
    }

    /**
     * The text for amounts that the customer pays the VAT of. It comes from silvershop-suite/vat-compliance, in the language
     * that is active.
     */
    public static function reverseChargeText(): string
    {
        $class = self::REVERSE_CHARGE;
        $text = class_exists($class) ? (string) $class::singleton()->getTableTitle() : '';

        return $text !== '' ? $text : _t('SilverShop\\Invoicing\\VatTable.REVERSE_CHARGE', 'VAT reverse-charged');
    }

    /**
     * A rate as a percentage: "21%", "5.5%".
     */
    public static function percentage(float $rate): string
    {
        return rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.') . '%';
    }

    /**
     * A discount, or a rounding of this module.
     */
    private static function isForAllProducts(ShopInvoiceLine|ShopCreditMemoLine $line): bool
    {
        return $line->Kind === 'Modifier'
            && ((float) $line->Amount < 0 || (!$line->OrderModifierID && (float) $line->TaxRate <= 0));
    }

    /**
     * Whether a line is the VAT itself, added to prices without VAT.
     */
    public static function isAddedVat(ShopInvoiceLine|ShopCreditMemoLine $line): bool
    {
        return $line->Kind === 'Modifier' && (float) $line->Amount > 0 && $line->OrderModifierID
            && $line->OrderModifier() instanceof TaxModifier;
    }

    /**
     * Whether a line takes the VAT out of the prices, because the customer pays it.
     */
    public static function isRemovedVat(ShopInvoiceLine|ShopCreditMemoLine $line): bool
    {
        return $line->Kind === 'Modifier' && (float) $line->Amount < 0 && $line->OrderModifierID
            && self::isReverseCharge($line->OrderModifier());
    }

    /**
     * Whether a modifier follows from the VAT in the rest of the document.
     */
    public static function isVat(?DataObject $modifier): bool
    {
        return $modifier instanceof TaxModifier || self::isReverseCharge($modifier);
    }

    public static function isReverseCharge(?DataObject $modifier): bool
    {
        return $modifier && is_a($modifier, self::REVERSE_CHARGE);
    }

    public static function label(float $rate): string
    {
        $percentage = rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.');

        return _t('SilverShop\\Invoicing\\Tax.LINE', 'VAT {pct}%', ['pct' => $percentage]);
    }

    /**
     * For each rate what the lines have of it, and the VAT of that.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array{array<string, float>, array<string, float>, string} rate => the amount without the lines for the VAT
     *     (without VAT when it is added, with it otherwise), rate => the VAT that was added, is in it, or was taken out of
     *     it, and which of these
     */
    private static function parts(array $lines): array
    {
        $products = 0.0;
        $discount = 0.0;
        $added = 0.0;
        $removed = 0.0;
        foreach ($lines as $line) {
            $amount = (float) $line->Amount;
            if ($line->Kind === 'Item') {
                $products += $amount;
            } elseif (self::isAddedVat($line)) {
                $added += $amount;
            } elseif (self::isRemovedVat($line)) {
                $removed -= $amount;
            } elseif (self::isForAllProducts($line)) {
                $discount -= $amount;
            }
        }

        $weights = self::weights($lines, $products, $discount);
        if ($added > 0 && !self::explains($added, $weights)) {
            $flat = self::flatRate($lines);
            $withFlat = $flat ? self::weights($lines, $products, $discount, $flat) : [];
            $weights = $withFlat && self::explains($added, $withFlat) ? $withFlat : $weights;
        }
        $amounts = Amount::split(array_sum($weights), $weights);

        if ($added > 0) {
            return [$amounts, self::addedPerRate($added, $amounts), self::ADDED];
        }
        if ($removed > 0) {
            return [$amounts, self::removedPerRate($removed, $amounts), self::REMOVED];
        }
        $vat = [];
        foreach ($amounts as $rate => $amount) {
            $vat[$rate] = Amount::round($amount - Amount::round($amount / (1 + (float) $rate)));
        }

        return [$amounts, $vat, self::IN_PRICES];
    }

    /**
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @param ?array{float, bool, int} $flat see flatRate()
     * @return array<string, float> rate => what the lines have of it, the discount divided over the products. Not the lines for
     *     the VAT itself.
     */
    private static function weights(array $lines, float $products, float $discount, ?array $flat = null): array
    {
        $weights = [];
        foreach ($lines as $line) {
            $amount = (float) $line->Amount;
            if ($line->Kind === 'Item') {
                $amount -= $products > 0 ? $amount / $products * $discount : 0;
            } elseif ($line->Kind !== 'Modifier' || self::isForAllProducts($line) || self::isAddedVat($line)) {
                continue;
            }
            $rate = (float) $line->TaxRate;
            if ($flat && $rate <= 0) {
                $isTaxed = $line->Kind === 'Item' || ($flat[1] && (int) $line->OrderModifier()->getField('Sort') < $flat[2]);
                $rate = $isTaxed ? $flat[0] : $rate;
            }
            $weights[self::key($rate)] = ($weights[self::key($rate)] ?? 0.0) + $amount;
        }
        $weights = array_filter($weights, static fn (float $amount): bool => Amount::cents($amount) > 0);
        ksort($weights, SORT_NUMERIC);

        return $weights;
    }

    /**
     * Whether the VAT that a tax modifier added is that of these rates.
     *
     * @param array<string, float> $amounts without VAT
     */
    private static function explains(float $added, array $amounts): bool
    {
        $vat = 0.0;
        foreach ($amounts as $rate => $amount) {
            $vat += $amount * (float) $rate;
        }

        return abs($vat - $added) < 0.005 * (count($amounts) + 1);
    }

    /**
     * Core's FlatTax adds its own rate to the products that have none, and when no product has a rate, also to the costs that
     * are before it, such as shipping. A line has only the rate of its product, so this is that one rate, if there is one.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return ?array{float, bool, int} the rate, whether the costs have it too, and the place of the VAT among the modifiers
     */
    private static function flatRate(array $lines): ?array
    {
        $rates = [];
        $sort = PHP_INT_MAX;
        $hasRates = false;
        foreach ($lines as $line) {
            if (self::isAddedVat($line)) {
                $modifier = $line->OrderModifier();
                $rates[self::key((float) $modifier->getField('Rate'))] = true;
                $sort = min($sort, (int) $modifier->getField('Sort'));
            } elseif ($line->Kind !== 'Tax' && (float) $line->TaxRate > 0) {
                $hasRates = true;
            }
        }
        $rate = count($rates) === 1 ? (float) array_key_first($rates) : 0.0;

        return $rate > 0 ? [$rate, !$hasRates, $sort] : null;
    }

    /**
     * The tax modifier rounds once for the whole order, so the rates have to add up to that.
     *
     * @param array<string, float> $amounts without VAT
     * @return array<string, float>
     */
    private static function addedPerRate(float $added, array $amounts): array
    {
        $vat = [];
        foreach ($amounts as $rate => $amount) {
            $vat[$rate] = $amount * (float) $rate;
        }

        return self::explains($added, $amounts)
            ? Amount::split($added, $vat)
            : array_map(static fn (float $each): float => Amount::round($each), $vat);
    }

    /**
     * The VAT that reverse charge took out of each rate, in proportion to the VAT that was in it. Together it is the line.
     *
     * @param array<string, float> $amounts with VAT
     * @return array<string, float>
     */
    private static function removedPerRate(float $removed, array $amounts): array
    {
        $inIt = [];
        foreach ($amounts as $rate => $amount) {
            $inIt[$rate] = $amount * (float) $rate / (1 + (float) $rate);
        }

        return Amount::split($removed, array_sum($inIt) > 0 ? $inIt : $amounts);
    }

    /**
     * @param array<string, array{int, int}> $rows
     */
    private static function biggest(array $rows): string
    {
        $sizes = array_map(static fn (array $row): int => abs($row[0]) + abs($row[1]), $rows);
        arsort($sizes);

        return (string) array_key_first($sizes);
    }

    private static function key(float $rate): string
    {
        return number_format($rate, 4, '.', '');
    }
}
