<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Modifiers\Tax\Base as TaxModifier;
use SilverStripe\ORM\DataObject;

/**
 * The VAT on a document, from its own lines.
 *
 * Most shops have prices with VAT: it is taken out of them, and the summary says how much there was. In a shop with prices
 * without VAT a tax modifier adds it, so it has a line in the totals. With reverse charge (silvershop-suite/vat-compliance) a
 * line takes the VAT out of the prices, because the customer pays it.
 *
 * Since version 1.4 a line can have a VAT category ({@link VatCategory}): only a category with a rate (S, or none) has VAT.
 * The others are grouped per category, with their own text: zero rate, exempt (per reason), intra-Community supply, reverse
 * charge, export, outside the scope, margin scheme. A line without a category is read as before. The groups are keyed by the
 * rate ("0.2100") for taxed lines and lines without a category, and by "category:rate" ("K:0.2100") for the others, with the
 * reason for exempt lines.
 *
 * Shipping and other costs that follow the goods ({@link Tax\AncillaryCosts}) are divided over the rates of the goods, in
 * proportion to their amounts. With prices with VAT that makes the parts without VAT proportional to the goods without VAT, as
 * the Belastingdienst asks.
 *
 * The VAT in prices with VAT is rounded once per rate on a document, or since 1.5 for each line and then added up per rate (the
 * country profile's `vat_rounding: per_line`). A line is a product after its part of the discount, or the part of the costs
 * that follow the goods at that rate.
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

    /** No VAT: a category without VAT, or no rate. */
    private const NONE = 'none';

    /**
     * What each rate has on a document. A discount is divided over the products in proportion to their price, as core's
     * FlatTax does. Shipping costs have a rate with silvershop-suite/vat-compliance, or follow the goods.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array<string, array{float, float}> group => the amount on the document, and the VAT that is charged in it. Rate 0
     *     is without VAT. With reverse charge the amounts are without VAT, and there is no VAT.
     */
    public static function perRate(array $lines): array
    {
        [$amounts, $vat, $modes] = self::parts($lines);
        $perRate = [];
        foreach ($amounts as $key => $amount) {
            $perRate[$key] = match ($modes[$key]) {
                self::ADDED => [Amount::round($amount + $vat[$key]), $vat[$key]],
                self::REMOVED => [Amount::round($amount - $vat[$key]), 0.0],
                default => [$amount, $vat[$key]],
            };
        }

        return $perRate;
    }

    /**
     * The VAT table of a document: for each rate (and each category without VAT) the amount without VAT and the VAT.
     *
     * The VAT of a rate is that of the VAT summary of the document (its Tax lines, which the VAT reports count), and the amount
     * without VAT is what is left of that rate. With prices without VAT it is the other way round: the amount is that of the
     * lines, and the VAT is in the summary. Together the rows are the total of the document, to the cent.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines all lines of the document, with its VAT summary
     * @param bool $isReverseCharge whether the customer pays the VAT, also when no line says so (a credit memo for an amount).
     *     Only for lines without a category: with categories each line says it.
     * @return array<string, array{float, float}> group => [without VAT, VAT]. From the lowest rate to the highest, then rate 0
     *     (what has no VAT), then the categories without VAT.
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

        [$amounts, $vat, $modes] = self::parts($others);
        // The way before categories: the whole document is reverse-charged.
        $isWholeReversed = ($isReverseCharge || in_array(self::REMOVED, $modes, true)) && !self::hasReversedCategory($others);
        $rows = [];
        foreach ($amounts as $key => $amount) {
            $cents = Amount::cents($amount);
            $inIt = Amount::cents($vat[$key]);
            if ($modes[$key] === self::REMOVED) {
                $rows[$key] = [$cents - $inIt, 0];
                continue;
            }
            if ($isWholeReversed || $modes[$key] === self::NONE) {
                $rows[$key] = [$cents, 0];
                continue;
            }
            $charged = $summary ? ($summary[$key] ?? 0) : $inIt;
            $rows[$key] = [$modes[$key] === self::ADDED ? $cents : $cents - $charged, $charged];
        }
        foreach ($isWholeReversed ? [] : $summary as $rate => $charged) {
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

        uksort($rows, [self::class, 'compareInTable']);

        return array_map(
            static fn (array $row): array => [Amount::fromCents($row[0]), Amount::fromCents($row[1])],
            $rows
        );
    }

    /**
     * What each group of a document is: its category, rate, exemption code and text.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array<string, array{category: ?string, rate: float, code: ?string, text: ?string}>
     */
    public static function describe(array $lines): array
    {
        $groups = [];
        foreach ($lines as $line) {
            if ($line->Kind === 'Tax') {
                continue;
            }
            $key = self::groupOf($line);
            $category = (string) $line->getField('TaxCategory');
            $groups[$key] ??= [
                'category' => $category === '' ? null : $category,
                'rate' => (float) $line->TaxRate,
                'code' => ((string) $line->getField('ExemptionCode')) ?: null,
                'text' => ((string) $line->getField('ExemptionText')) ?: null,
            ];
        }

        return $groups;
    }

    /**
     * Since 1.6. What each group of the VAT table is made of: the lines in it, each with the part of it that is in that group.
     * A product's part is its amount after its share of the discounts, so a discount is not a part of its own. Costs that follow
     * the goods have a part in each group of the goods. The lines for the VAT itself are not parts. The amounts are as on the
     * lines: with the VAT in them when the prices have it. For an e-invoice, which has the amount without VAT of each line, each
     * discount and each cost (silvershop-suite/e-invoice); the VAT table says what they add up to.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines all lines of the document
     * @return array<string, list<array{line: ShopInvoiceLine|ShopCreditMemoLine, amount: float}>> group => its parts
     */
    public static function components(array $lines): array
    {
        $sources = [];
        self::parts(array_values(array_filter($lines, static fn ($line): bool => $line->Kind !== 'Tax')), $sources);

        return $sources;
    }

    /**
     * The group of a line, see the class description.
     *
     * @param ?array{float, bool, int} $flat see flatRate()
     */
    public static function groupOf(ShopInvoiceLine|ShopCreditMemoLine $line, ?array $flat = null): string
    {
        $rate = (float) $line->TaxRate;
        $category = (string) $line->getField('TaxCategory');
        $isPlain = $category === '' || $category === VatCategory::STANDARD;
        if ($flat && $rate <= 0 && $isPlain) {
            $isTaxed = $line->Kind === 'Item' || ($flat[1] && (int) $line->OrderModifier()->getField('Sort') < $flat[2]);
            $rate = $isTaxed ? $flat[0] : $rate;
        }
        if ($isPlain) {
            return self::key($rate);
        }
        $key = $category . ':' . self::key($rate);
        $reason = trim($line->getField('ExemptionCode') . '|' . $line->getField('ExemptionText'), '|');

        return $category === VatCategory::EXEMPT && $reason !== '' ? $key . ':' . substr(md5($reason), 0, 8) : $key;
    }

    /**
     * The category and the rate of a group.
     *
     * @return array{?string, float}
     */
    public static function parseKey(string $key): array
    {
        $parts = explode(':', $key);

        return count($parts) === 1 ? [null, (float) $key] : [$parts[0], (float) $parts[1]];
    }

    /**
     * Whether a line of an intra-Community supply or with reverse charge is among them.
     *
     * @param iterable<ShopInvoiceLine|ShopCreditMemoLine> $lines
     */
    public static function hasReversedCategory(iterable $lines): bool
    {
        foreach ($lines as $line) {
            if ($line->Kind !== 'Tax' && in_array((string) $line->getField('TaxCategory'), VatCategory::REVERSED, true)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The parts of costs that follow the goods, per group, as the document divides them: for a credit memo, which credits each
     * part with the VAT it had on the invoice.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines all lines of the document
     * @return array<string, float> group => amount, together the amount of the line
     */
    public static function partsOfFollowing(array $lines, ShopInvoiceLine|ShopCreditMemoLine $following): array
    {
        $products = 0.0;
        $discount = 0.0;
        foreach ($lines as $line) {
            if ($line->Kind === 'Item') {
                $products += (float) $line->Amount;
            } elseif ($line->Kind === 'Modifier' && self::isForAllProducts($line)) {
                $discount -= (float) $line->Amount;
            }
        }
        $items = [];
        $goods = [];
        foreach ($lines as $line) {
            if ($line->Kind !== 'Item') {
                continue;
            }
            $amount = (float) $line->Amount;
            $amount -= $products > 0 ? $amount / $products * $discount : 0;
            $key = self::groupOf($line);
            $items[$key] = ($items[$key] ?? 0.0) + $amount;
            if (!$line->getField('IsService')) {
                $goods[$key] = ($goods[$key] ?? 0.0) + $amount;
            }
        }
        $positive = static fn (float $amount): bool => $amount > 0;
        $base = array_filter($goods, $positive) ?: array_filter($items, $positive) ?: [self::key(0) => 1.0];
        uksort($base, [self::class, 'compareInWeights']);

        return array_filter(Amount::split((float) $following->Amount, $base), static fn (float $part): bool => Amount::cents($part) !== 0);
    }

    /**
     * Whether VAT that a tax modifier added to prices without VAT is what the rates of the lines give. Not when shipping that
     * follows the goods was charged without VAT: the document then shows what was charged.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     */
    public static function addedVatFits(array $lines): bool
    {
        $lines = array_values(array_filter($lines, static fn ($line): bool => $line->Kind !== 'Tax'));
        $products = 0.0;
        $discount = 0.0;
        $added = 0.0;
        foreach ($lines as $line) {
            $amount = (float) $line->Amount;
            if ($line->Kind === 'Item') {
                $products += $amount;
            } elseif (self::isAddedVat($line)) {
                $added += $amount;
            } elseif (!self::isRemovedVat($line) && self::isForAllProducts($line)) {
                $discount -= $amount;
            }
        }
        if ($added <= 0) {
            return true;
        }
        $flat = self::flatRate($lines);

        return self::explains($added, self::weights($lines, $products, $discount))
            || ($flat && self::explains($added, self::weights($lines, $products, $discount, $flat)));
    }

    /**
     * Gives the product lines their unit price without VAT (EN 16931 allows four decimals).
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines all lines of the document
     * @param bool $isReverseCharge see table()
     */
    public static function withUnitNet(array $lines, bool $isReverseCharge = false): void
    {
        $added = (bool) array_filter($lines, static fn ($line): bool => self::isAddedVat($line));
        $removed = (bool) array_filter($lines, static fn ($line): bool => self::isRemovedVat($line));
        $hasReversed = self::hasReversedCategory($lines);
        foreach ($lines as $line) {
            if ($line->Kind === 'Item') {
                $line->UnitNet = self::unitNet($line, $added, $removed, $hasReversed, $isReverseCharge);
            }
        }
    }

    /**
     * @param bool $added whether a tax modifier adds the VAT to the prices
     * @param bool $removed whether a line takes VAT out of them
     */
    private static function unitNet(
        ShopInvoiceLine|ShopCreditMemoLine $line,
        bool $added,
        bool $removed,
        bool $hasReversed,
        bool $isReverseCharge
    ): float {
        $unit = (float) $line->UnitAmount;
        $rate = (float) $line->TaxRate;
        if ($added || $rate <= 0) {
            return round($unit, 4);
        }
        $category = (string) $line->getField('TaxCategory');
        $hasVat = match (true) {
            // A credit memo for an amount of a reverse-charged invoice from before the categories: already without VAT.
            $category === '' || $category === VatCategory::STANDARD => $removed || !$isReverseCharge || $hasReversed,
            in_array($category, VatCategory::REVERSED, true) => $removed,
            default => false,
        };

        return round($hasVat ? $unit / (1 + $rate) : $unit, 4);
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
     * For each group what the lines have of it, the VAT of that, and how.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @param array<string, list<array{line: ShopInvoiceLine|ShopCreditMemoLine, amount: float}>> $sources gets what each group
     *     is made of, see components()
     * @return array{array<string, float>, array<string, float>, array<string, string>} group => the amount without the lines
     *     for the VAT (without VAT when it is added, with it otherwise), group => the VAT that was added, is in it, or was taken
     *     out of it, and group => which of these
     */
    private static function parts(array $lines, array &$sources = []): array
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

        $components = [];
        $sources = [];
        $weights = self::weights($lines, $products, $discount, null, true, $components, $sources);
        if ($added > 0 && !self::explains($added, $weights)) {
            // The tax modifier added no VAT to the costs that follow the goods: the document shows what was charged, and the
            // checks before issuing say so.
            $unused = [];
            $asChargedSources = [];
            $asCharged = self::weights($lines, $products, $discount, null, false, $unused, $asChargedSources);
            $flat = self::flatRate($lines);
            $flatSources = [];
            $withFlat = $flat ? self::weights($lines, $products, $discount, $flat, true, $unused, $flatSources) : [];
            [$weights, $sources] = match (true) {
                self::explains($added, $asCharged) => [$asCharged, $asChargedSources],
                $withFlat && self::explains($added, $withFlat) => [$withFlat, $flatSources],
                default => [$weights, $sources],
            };
        }
        $amounts = Amount::split(array_sum($weights), $weights);

        $vat = [];
        $modes = [];
        foreach ($amounts as $key => $amount) {
            [$category, $rate] = self::parseKey($key);
            $modes[$key] = VatCategory::isCharged($category, $rate) ? self::IN_PRICES : self::NONE;
            $vat[$key] = 0.0;
        }
        if ($added > 0) {
            foreach (self::addedPerRate($added, $amounts) as $key => $each) {
                $vat[$key] = $each;
                $modes[$key] = $modes[$key] === self::IN_PRICES ? self::ADDED : self::NONE;
            }

            return [$amounts, $vat, $modes];
        }
        if ($removed > 0) {
            // With categories only the lines of which the customer pays the VAT. Without: all of them, as before.
            $reversed = array_filter(
                $amounts,
                static fn (string $key): bool => in_array(self::parseKey($key)[0], VatCategory::REVERSED, true),
                ARRAY_FILTER_USE_KEY
            );
            foreach (self::removedPerRate($removed, $reversed ?: $amounts) as $key => $each) {
                $vat[$key] = $each;
                $modes[$key] = self::REMOVED;
            }
        }
        $isPerLine = CountryProfile::current()->roundsVatPerLine();
        foreach ($amounts as $key => $amount) {
            if ($modes[$key] === self::IN_PRICES) {
                $rate = self::parseKey($key)[1];
                $vat[$key] = $isPerLine && !empty($components[$key])
                    ? self::vatPerLine($components[$key], $rate)
                    : Amount::round($amount - Amount::round($amount / (1 + $rate)));
            }
        }

        return [$amounts, $vat, $modes];
    }

    /**
     * The VAT in amounts with VAT, rounded for each of them and added up.
     *
     * @param list<float> $amounts
     */
    private static function vatPerLine(array $amounts, float $rate): float
    {
        $cents = 0;
        foreach ($amounts as $amount) {
            $each = Amount::cents($amount);
            $cents += $each - (int) round($each / (1 + $rate), 0, PHP_ROUND_HALF_UP);
        }

        return Amount::fromCents($cents);
    }

    /**
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @param ?array{float, bool, int} $flat see flatRate()
     * @param bool $follow whether costs that follow the goods are divided over them
     * @param array<string, list<float>> $components gets each group's lines: a product after its part of the discount, a cost, or
     *     the part of the costs that follow the goods
     * @param array<string, list<array{line: ShopInvoiceLine|ShopCreditMemoLine, amount: float}>> $sources the same, with the
     *     line each one comes from
     * @return array<string, float> group => what the lines have of it, the discount divided over the products. Not the lines
     *     for the VAT itself.
     */
    private static function weights(
        array $lines,
        float $products,
        float $discount,
        ?array $flat = null,
        bool $follow = true,
        array &$components = [],
        array &$sources = []
    ): array {
        $components = [];
        $sources = [];
        $followingLines = [];
        $weights = [];
        $items = [];
        $goods = [];
        $following = 0.0;
        foreach ($lines as $line) {
            $amount = (float) $line->Amount;
            if ($line->Kind === 'Item') {
                $amount -= $products > 0 ? $amount / $products * $discount : 0;
            } elseif ($line->Kind !== 'Modifier' || self::isForAllProducts($line) || self::isAddedVat($line)) {
                continue;
            } elseif ($follow && $line->getField('FollowsGoods') && $amount > 0) {
                $following += $amount;
                $followingLines[] = $line;
                continue;
            }
            $key = self::groupOf($line, $flat);
            $weights[$key] = ($weights[$key] ?? 0.0) + $amount;
            $components[$key][] = $amount;
            $sources[$key][] = ['line' => $line, 'amount' => $amount];
            if ($line->Kind === 'Item') {
                $items[$key] = ($items[$key] ?? 0.0) + $amount;
                if (!$line->getField('IsService')) {
                    $goods[$key] = ($goods[$key] ?? 0.0) + $amount;
                }
            }
        }
        if ($following > 0) {
            // In proportion to the goods, after the discount. Only to services when there are no goods.
            $positive = static fn (float $amount): bool => $amount > 0;
            $base = array_filter($goods, $positive) ?: array_filter($items, $positive);
            $all = array_sum($base);
            if ($all <= 0) {
                $base = [self::key(0) => 1.0];
                $all = 1.0;
            }
            foreach ($base as $key => $amount) {
                $weights[$key] = ($weights[$key] ?? 0.0) + $following * $amount / $all;
                $components[$key][] = $following * $amount / $all;
                foreach ($followingLines as $line) {
                    $sources[$key][] = ['line' => $line, 'amount' => (float) $line->Amount * $amount / $all];
                }
            }
        }
        $weights = array_filter($weights, static fn (float $amount): bool => Amount::cents($amount) > 0);
        $sources = array_intersect_key($sources, $weights);
        uksort($weights, [self::class, 'compareInWeights']);

        return $weights;
    }

    /**
     * Only the groups with VAT.
     *
     * @param array<string, float> $amounts
     * @return array<string, float>
     */
    private static function charged(array $amounts): array
    {
        return array_filter($amounts, static function (string $key): bool {
            [$category, $rate] = self::parseKey($key);

            return VatCategory::isCharged($category, $rate);
        }, ARRAY_FILTER_USE_KEY);
    }

    /**
     * Whether the VAT that a tax modifier added is that of these rates.
     *
     * @param array<string, float> $amounts without VAT
     */
    private static function explains(float $added, array $amounts): bool
    {
        $vat = 0.0;
        foreach (self::charged($amounts) as $key => $amount) {
            $vat += $amount * self::parseKey($key)[1];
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
     * @return array<string, float> nothing for a group without VAT
     */
    private static function addedPerRate(float $added, array $amounts): array
    {
        $vat = [];
        $charged = self::charged($amounts);
        foreach ($amounts as $key => $amount) {
            $vat[$key] = isset($charged[$key]) ? $amount * self::parseKey($key)[1] : 0.0;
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
        foreach ($amounts as $key => $amount) {
            $rate = self::parseKey($key)[1];
            $inIt[$key] = $amount * $rate / (1 + $rate);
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

    /**
     * The groups without a category by their rate, from low to high (as before), then the categories.
     */
    private static function compareInWeights(string $a, string $b): int
    {
        return self::position($a, false) <=> self::position($b, false);
    }

    /**
     * The rates from low to high, then rate 0, then the categories.
     */
    private static function compareInTable(string $a, string $b): int
    {
        return self::position($a, true) <=> self::position($b, true);
    }

    /**
     * @return array<int, mixed>
     */
    private static function position(string $key, bool $zeroLast): array
    {
        [$category, $rate] = self::parseKey($key);
        $order = $category === null ? -1 : (int) array_search($category, VatCategory::ORDER, true);

        return [$category !== null, $zeroLast && $rate <= 0, $order, $rate, $key];
    }

    private static function key(float $rate): string
    {
        return number_format($rate, 4, '.', '');
    }
}
