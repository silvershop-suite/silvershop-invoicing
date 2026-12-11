<?php

namespace SilverShop\Invoicing\Tax;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Model\Order;
use SilverStripe\Core\Config\Config;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The VAT on shipping and other costs that come with a supply of goods (the profile's `ancillary_vat`):
 *
 * - follow_goods: the costs are divided over the rates of the goods, in proportion to their amounts without VAT (Belastingdienst,
 *   "combinatie van goederen en diensten"). That happens in {@link \SilverShop\Invoicing\DocumentVat}, so the VAT table, the
 *   VAT summary and the reports agree. The line itself only says that it follows the goods.
 * - highest: the highest rate of the goods.
 * - fixed: one rate, the shipping tax class of silvershop-suite/vat-compliance (or `ancillary_fixed_rate`).
 * - none: no VAT, as before version 1.4.
 *
 * With highest and fixed the costs take the category of the goods when all goods have the same one (an export, an
 * intra-Community supply): costs that come with a supply are part of it.
 */
final class AncillaryCosts
{
    public const FOLLOW_GOODS = 'follow_goods';

    public const HIGHEST = 'highest';

    public const FIXED = 'fixed';

    public const NONE = 'none';

    /**
     * The policy of the shop. "none" with a shipping tax class of silvershop-suite/vat-compliance is "fixed", as before.
     */
    public static function policy(?CountryProfile $profile = null): string
    {
        $profile ??= CountryProfile::current();
        $policy = (string) $profile->get('ancillary_vat', self::NONE);
        if (!in_array($policy, [self::FOLLOW_GOODS, self::HIGHEST, self::FIXED, self::NONE], true)) {
            $policy = self::NONE;
        }

        return $policy === self::NONE && self::vatComplianceRate() > 0 ? self::FIXED : $policy;
    }

    /**
     * Whether a modifier is one of the costs this counts for.
     */
    public static function isAncillary(?DataObject $modifier, ?CountryProfile $profile = null): bool
    {
        if (!$modifier) {
            return false;
        }
        $profile ??= CountryProfile::current();
        $classes = $profile->enabled('ancillary_modifiers');
        $shipping = Config::inst()->get('SilverShop\\VatCompliance\\Extension\\TaxLineExtension', 'shipping_modifier_classes');
        foreach ([...$classes, ...array_filter((array) $shipping)] as $class) {
            if ($class !== '' && is_a($modifier, (string) $class)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The rate for "fixed".
     */
    public static function fixedRate(?CountryProfile $profile = null): float
    {
        $rate = self::vatComplianceRate();

        return $rate > 0 ? $rate : (float) ($profile ?? CountryProfile::current())->get('ancillary_fixed_rate', 0);
    }

    /**
     * Gives a line of costs its VAT, when the costs are of the kind this counts for.
     */
    public static function apply(ShopInvoiceLine|ShopCreditMemoLine $line, DataObject $modifier, ?Order $order): void
    {
        $profile = CountryProfile::current();
        if ((float) $line->Amount <= 0 || !self::isAncillary($modifier, $profile)) {
            return;
        }
        if ($profile->isSmallBusiness()) {
            $line->TaxCategory = VatCategory::EXEMPT;
            $line->ExemptionText = VatCategory::smallBusinessText($profile);
            $line->TaxCountry = $profile->country();

            return;
        }

        $policy = self::policy($profile);
        if ($policy === self::FOLLOW_GOODS) {
            $line->FollowsGoods = true;
            $line->TaxRate = 0;
            $line->TaxCategory = null;

            return;
        }
        if ($policy === self::NONE || !$order) {
            return;
        }

        $goods = self::decisionsOfGoods($order);
        $categories = array_unique(array_map(static fn (TaxDecision $each): string => (string) $each->category, $goods));
        $category = count($categories) === 1 && reset($categories) !== VatCategory::STANDARD && reset($categories) !== ''
            ? (string) reset($categories)
            : null;
        if ($policy === self::HIGHEST) {
            usort($goods, static fn (TaxDecision $a, TaxDecision $b): int => (float) $b->rate <=> (float) $a->rate);
            $highest = $goods[0] ?? null;
            if ($highest) {
                $highest->with(['isService' => false])->applyTo($line);
            }

            return;
        }

        // Fixed.
        $rate = self::fixedRate($profile);
        $first = $goods[0] ?? null;
        if ($category !== null && $first) {
            $first->with(['rate' => $rate, 'isService' => false])->applyTo($line);
        } elseif ($rate > 0) {
            (new TaxDecision($rate, VatCategory::STANDARD, null, null, $profile->country()))->applyTo($line);
        }
    }

    /**
     * @return list<TaxDecision> of the products that are goods
     */
    private static function decisionsOfGoods(Order $order): array
    {
        $decisions = [];
        foreach ($order->Items() as $item) {
            $decision = DocumentTax::decide($item, $order);
            if (!$decision->isService) {
                $decisions[] = $decision;
            }
        }

        return $decisions;
    }

    private static function vatComplianceRate(): float
    {
        $config = SiteConfig::current_site_config();

        return $config->hasMethod('getShippingTaxRate') ? (float) $config->getShippingTaxRate() : 0.0;
    }
}
