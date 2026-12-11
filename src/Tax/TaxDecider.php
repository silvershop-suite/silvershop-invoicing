<?php

namespace SilverShop\Invoicing\Tax;

use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;

/**
 * Decides the VAT of a product line: rate, category, exemption and tax country. Resolved through Injector, so a module or a shop
 * can replace it:
 *
 * ```yaml
 * SilverStripe\Core\Injector\Injector:
 *   SilverShop\Invoicing\Tax\TaxDecider:
 *     class: App\MyTaxDecider
 * ```
 *
 * The default, {@link ProductTaxClassDecider}, reads the product's tax class. silvershop-suite/vat-compliance decides
 * intra-Community supplies, reverse charge for services and exports.
 */
interface TaxDecider
{
    public function decide(OrderItem $item, Order $order): TaxDecision;
}
