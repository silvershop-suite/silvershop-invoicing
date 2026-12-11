<?php

namespace SilverShop\Invoicing\Tax;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverShop\Model\TaxClass;
use SilverStripe\ORM\DataObject;

/**
 * The default {@link TaxDecider}: the VAT of the product's tax class, as before. The tax class says the rate and, since
 * version 1.4, what kind of VAT it is (Settings → Shop → Tax): standard, zero rate, exempt with a reason, or the margin scheme.
 *
 * - A class with a rate above zero: S, at that rate.
 * - A class of 0% that is "standard": Z, zero rate, for a shop in the EU; no category elsewhere.
 * - No class: no category, as before. Shipping and other costs are not decided here, see {@link AncillaryCosts}.
 */
class ProductTaxClassDecider implements TaxDecider
{
    public function decide(OrderItem $item, Order $order): TaxDecision
    {
        $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
        $rate = $buyable && $buyable->hasMethod('getTaxRate') ? $buyable->getTaxRate() : null;

        return self::fromTaxClass(self::taxClassOf($buyable), $rate === null ? null : (float) $rate);
    }

    /**
     * What a tax class says. Without a class: only the rate (which a module can give the product itself).
     */
    public static function fromTaxClass(?TaxClass $class, ?float $rate): TaxDecision
    {
        $country = CountryProfile::current()->country();
        $kind = $class ? (string) $class->getField('VatCategory') : '';
        $category = VatCategory::OF_TAX_CLASS[$kind] ?? VatCategory::STANDARD;
        if ($rate === null && !$class) {
            return new TaxDecision(null, null, null, null, $country);
        }
        $rate = (float) $rate;

        return match ($category) {
            VatCategory::EXEMPT => new TaxDecision(
                $rate,
                VatCategory::EXEMPT,
                ((string) $class?->getField('VatExemptionCode')) ?: null,
                ((string) $class?->getField('VatExemptionText')) ?: null,
                $country
            ),
            VatCategory::MARGIN => new TaxDecision(
                $rate,
                VatCategory::MARGIN,
                VatCategory::EXEMPTION_CODES[VatCategory::MARGIN],
                null,
                $country
            ),
            VatCategory::ZERO => new TaxDecision($rate, VatCategory::ZERO, null, null, $country),
            // A "standard" class of 0% is the zero rate in the EU. Elsewhere it stays without a category, as before.
            default => new TaxDecision(
                $rate,
                $rate > 0 ? VatCategory::STANDARD : (CountryProfile::current()->isEu() ? VatCategory::ZERO : null),
                null,
                null,
                $country
            ),
        };
    }

    /**
     * The tax class of a product, or of the product of a variation.
     */
    public static function taxClassOf(?DataObject $buyable): ?TaxClass
    {
        if (!$buyable) {
            return null;
        }
        if (!$buyable->hasMethod('TaxClass') && $buyable->hasMethod('Product')) {
            $buyable = $buyable->Product();
        }
        $class = $buyable && $buyable->hasMethod('TaxClass') ? $buyable->TaxClass() : null;

        return $class instanceof TaxClass && $class->exists() ? $class : null;
    }
}
