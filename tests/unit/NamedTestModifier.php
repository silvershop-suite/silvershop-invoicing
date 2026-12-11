<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Model\Modifiers\OrderModifier;
use SilverStripe\Dev\TestOnly;

/**
 * Shipping costs or a discount.
 *
 * @property ?string $Label
 */
class NamedTestModifier extends OrderModifier implements TestOnly
{
    private static string $table_name = 'InvoicingTest_NamedModifier';

    private static array $db = ['Label' => 'Varchar'];

    public function getTableTitle(): string
    {
        return (string) $this->Label;
    }
}
