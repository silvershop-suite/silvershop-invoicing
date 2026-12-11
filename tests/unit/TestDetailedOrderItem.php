<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Model\Product\OrderItem;
use SilverStripe\Dev\TestOnly;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;

/**
 * Says what the order items of product-bundles, personalisation and decimal-quantity say, without those modules.
 *
 * @property ?string $Contents
 * @property ?string $Engraving
 * @property float $Measure
 */
class TestDetailedOrderItem extends OrderItem implements TestOnly
{
    private static string $table_name = 'InvoicingTest_DetailedOrderItem';

    private static array $db = [
        'Contents' => 'Text',
        'Engraving' => 'Text',
        'Measure' => 'Decimal(12,4)',
    ];

    public function SubTitle(): string
    {
        return (string) $this->Contents;
    }

    public function PersonalisationSummary(): ArrayList
    {
        $list = ArrayList::create();
        if ($this->Engraving) {
            $list->push(ArrayData::create(['Label' => 'Name', 'Value' => $this->Engraving, 'Type' => 'Text']));
        }

        return $list;
    }

    public function isDecimalLine(): bool
    {
        return (float) $this->getField('Measure') > 0;
    }

    public function getQuantity(): float|int
    {
        return $this->isDecimalLine() ? (float) $this->getField('Measure') : (int) $this->getField('Quantity');
    }

    public function DecimalQuantityUnit(): string
    {
        return 'm²';
    }
}
