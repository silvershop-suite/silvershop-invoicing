<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\OrderItem;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\ORM\DataObject;

/**
 * One snapshot line on a {@link ShopCreditMemo} — the refund counterpart of {@link ShopInvoiceLine}.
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
 * @property ?string $TaxCategory
 * @property ?string $ExemptionCode
 * @property ?string $ExemptionText
 * @property ?string $TaxCountry
 * @property float  $UnitNet
 * @property bool   $FollowsGoods
 * @property bool   $IsService
 * @property ?string $InvoiceLinePart
 * @property int    $OrderItemID
 * @property int    $OrderModifierID
 */
class ShopCreditMemoLine extends DataObject
{
    use DocumentLine;

    private static string $table_name = 'SilverShop_CreditMemoLine';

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
        // Since 1.4, see Tax\TaxDecision. NULL on an older line, which is read as before.
        'TaxCategory' => 'Varchar(2)', // EN 16931 / UNCL5305: S, Z, E, AE, K, G, O, F (margin)
        'ExemptionCode' => 'Varchar(30)', // VATEX, where one exists
        'ExemptionText' => 'Varchar(255)',
        'TaxCountry' => 'Varchar(2)',
        'UnitNet' => 'Decimal(19,4)', // the unit price without VAT; 0 on an older line
        'FollowsGoods' => 'Boolean', // costs whose VAT follows the goods (shipping), see Tax\AncillaryCosts
        'IsService' => 'Boolean',
        // Costs that followed the goods on the invoice are credited per part, with the VAT each part had: the group of
        // the part (see DocumentVat::partsOfFollowing()).
        'InvoiceLinePart' => 'Varchar(40)',
        'Sort' => 'Int',
    ];

    private static array $has_one = [
        'CreditMemo' => ShopCreditMemo::class,
        'InvoiceLine' => ShopInvoiceLine::class, // the one it credits. Empty for a refund of an amount, and before 1.3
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
        return $this->CreditMemo();
    }

    public function openKey(): string
    {
        $part = (string) $this->getField('InvoiceLinePart');

        return $this->InvoiceLineID > 0 ? 'line-' . $this->InvoiceLineID . ($part !== '' ? '|' . $part : '') : '';
    }

    /**
     * Whether this line credits (a part of) that line of an invoice. A memo from before 1.3 only knows the order item.
     */
    public function credits(ShopInvoiceLine $line): bool
    {
        return match (true) {
            $this->InvoiceLineID > 0 => (int) $this->InvoiceLineID === (int) $line->ID,
            $this->OrderItemID > 0 => (int) $this->OrderItemID === (int) $line->OrderItemID,
            $this->OrderModifierID > 0 => (int) $this->OrderModifierID === (int) $line->OrderModifierID,
            default => false,
        };
    }

    /**
     * Everything that both kinds of lines have, also from other modules.
     */
    public function copyFrom(ShopInvoiceLine $line): void
    {
        $fields = array_intersect_key(
            static::getSchema()->databaseFields(static::class),
            ShopInvoiceLine::getSchema()->databaseFields(ShopInvoiceLine::class)
        );
        unset($fields['ID'], $fields['ClassName'], $fields['Created'], $fields['LastEdited']);
        foreach (array_keys($fields) as $field) {
            $this->setField($field, $line->getField($field));
        }
        $this->InvoiceLineID = $line->ID;
    }
}
