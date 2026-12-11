<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\Tax\ProductTaxClassDecider;
use SilverShop\Invoicing\Tax\TaxDecision;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\Dev\TestOnly;

/**
 * Gives products a VAT category by their SKU, as silvershop-suite/vat-compliance does for intra-Community supplies, reverse
 * charge and exports.
 */
class TestTaxDecider extends ProductTaxClassDecider implements TestOnly
{
    /**
     * @var array<string, array{0: ?string, 1?: bool}> SKU => [category, whether it is a service]
     */
    public static array $categories = [];

    public function decide(OrderItem $item, Order $order): TaxDecision
    {
        $decision = parent::decide($item, $order);
        $buyable = $item->Buyable();
        $sku = $buyable ? (string) $buyable->InternalItemID : '';
        if (!isset(self::$categories[$sku])) {
            return $decision;
        }
        $category = self::$categories[$sku][0];

        return $decision->with([
            'category' => $category ?? $decision->category,
            'exemptionCode' => $category ? (VatCategory::EXEMPTION_CODES[$category] ?? null) : $decision->exemptionCode,
            'isService' => (bool) (self::$categories[$sku][1] ?? false),
        ]);
    }
}
