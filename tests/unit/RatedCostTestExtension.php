<?php

namespace SilverShop\Invoicing\Tests;

use SilverStripe\Core\Extension;
use SilverStripe\Dev\TestOnly;

/**
 * Gives costs a VAT rate on the document, as silvershop-suite/vat-compliance does for shipping.
 */
class RatedCostTestExtension extends Extension implements TestOnly
{
    /**
     * @var array<string, float> title of the costs => rate
     */
    public static array $rates = [];

    protected function updateSnapshotLine($source, $order): void
    {
        if ($source instanceof NamedTestModifier && isset(self::$rates[$source->Label])) {
            $this->getOwner()->TaxRate = self::$rates[$source->Label];
        }
    }
}
