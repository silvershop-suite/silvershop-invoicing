<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\OrderItem;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\ORM\DataObject;

/**
 * One snapshot line on a {@link ShopInvoice}: either a product line (from an OrderItem) or an
 * adjustment line (from an OrderModifier — discount / tax / shipping / any modifier module). Copied
 * at invoice time so it never changes even if the order is later edited.
 *
 * @property string $Kind
 * @property string $Title
 * @property float  $Quantity
 * @property float  $ExactQuantity
 * @property ?string $Details
 * @property ?string $QuantityText
 * @property float  $Amount
 * @property float  $UnitAmount
 * @property float  $TaxRate
 * @property int    $OrderItemID
 * @property int    $OrderModifierID
 */
class ShopInvoiceLine extends DataObject
{
    use DocumentLine;

    private static string $table_name = 'SilverShop_InvoiceLine';

    private static array $db = [
        'Kind' => "Enum('Item,Modifier,Tax','Item')",
        'Title' => 'Varchar(255)',
        'SKU' => 'Varchar(100)',
        'Quantity' => 'Decimal(12,2)',
        // 1.234 kg. Quantity keeps its two decimals, because older documents print it. 0 on a line from before 1.3.
        'ExactQuantity' => 'Decimal(12,4)',
        // As printed, from DocumentLineText. NULL on a line from before 1.3, which prints as it did then.
        'Details' => 'Text',
        'QuantityText' => 'Varchar(50)',
        'UnitAmount' => ShopCurrency::class,
        'Amount' => ShopCurrency::class,
        'TaxRate' => 'Decimal(6,4)', // VAT rate of the source product (0.09 / 0.21); 0 for non-item lines
        'Sort' => 'Int',
    ];

    private static array $has_one = [
        'Invoice' => ShopInvoice::class,
        'OrderItem' => OrderItem::class,
        'OrderModifier' => OrderModifier::class,
    ];

    private static string $default_sort = '"Sort" ASC, "ID" ASC';

    private static array $summary_fields = [
        'Title' => 'Description',
        'Details' => 'Details',
        'Quantity' => 'Qty',
        'NiceAmount' => 'Amount',
    ];

    private static array $casting = [
        'NiceAmount' => 'HTMLText',
    ];

    public function Document(): DataObject
    {
        return $this->Invoice();
    }

    public function openKey(): string
    {
        return match (true) {
            $this->OrderItemID > 0 => 'item-' . $this->OrderItemID,
            $this->OrderModifierID > 0 => 'modifier-' . $this->OrderModifierID,
            default => '',
        };
    }
}
