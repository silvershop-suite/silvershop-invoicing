<?php

namespace SilverShop\Invoicing\Tax;

use SilverShop\Invoicing\CountryProfile;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\Core\Injector\Injector;

/**
 * The VAT of a product line on a document: what the {@link TaxDecider} says, and nothing at all for a shop that uses the small
 * business scheme.
 */
final class DocumentTax
{
    public static function decide(OrderItem $item, ?Order $order = null): TaxDecision
    {
        $order ??= $item->Order();
        $decision = Injector::inst()->get(TaxDecider::class)->decide($item, $order);
        $profile = CountryProfile::current();
        if ($profile->isSmallBusiness()) {
            // The shop sets its tax classes to 0% itself; the validator warns while one has a rate.
            return $decision->with([
                'rate' => 0.0,
                'category' => VatCategory::EXEMPT,
                'exemptionCode' => null,
                'exemptionText' => VatCategory::smallBusinessText($profile),
                'taxCountry' => $profile->country(),
            ]);
        }

        return $decision;
    }
}
