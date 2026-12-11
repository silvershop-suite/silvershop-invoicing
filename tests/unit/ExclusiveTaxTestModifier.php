<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Model\Modifiers\Tax\Base;
use SilverStripe\Dev\TestOnly;

/**
 * VAT that is added to the prices.
 */
class ExclusiveTaxTestModifier extends Base implements TestOnly
{
    private static string $table_name = 'InvoicingTest_ExclusiveTax';

    private static array $defaults = ['Rate' => 0.21];

    public function getTableTitle(): string
    {
        return 'VAT on top';
    }
}
