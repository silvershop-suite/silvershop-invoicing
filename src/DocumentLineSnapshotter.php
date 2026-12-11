<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\AncillaryCosts;
use SilverShop\Invoicing\Tax\DocumentTax;
use SilverShop\Invoicing\Tax\TaxDecision;
use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\ORM\DataObject;

/**
 * Snapshots an order's item + adjustment lines into a document's line rows. Shared by invoices and
 * credit memos. Item lines come from Order->Items(); adjustment lines from Order->Modifiers() read
 * via the generic OrderModifier interface (Amount + Type + getTableTitle) — signed by Type
 * (Chargable +, Deductable −, Ignored skipped) — so any modifier module (discount / tax / shipping)
 * is captured uniformly.
 *
 * These methods write the lines of a whole order. What is still left of an order or invoice is in {@link OpenLines}, which the
 * services use.
 *
 * @param class-string $lineClass a ShopInvoiceLine / ShopCreditMemoLine
 * @param string $parentField the has_one field linking the line to its document (e.g. "InvoiceID")
 */
class DocumentLineSnapshotter
{
    /**
     * Full snapshot: every item's full quantity plus all modifiers. Σ lines == Order->Total().
     */
    public static function snapshot(Order $order, string $lineClass, string $parentField, int $parentId): void
    {
        $sort = self::snapshotItems($order, $lineClass, $parentField, $parentId);
        $sort = self::snapshotModifiers($order, $lineClass, $parentField, $parentId, $sort);
        self::snapshotTaxSummary($lineClass, $parentField, $parentId, $sort, $order);
        $lines = $lineClass::get()->filter($parentField, $parentId)->toArray();
        DocumentVat::withUnitNet($lines, (bool) $order->getField('ReverseCharge'));
        foreach ($lines as $line) {
            if ($line->isChanged('UnitNet', DataObject::CHANGE_VALUE)) {
                $line::writeAll([$line]);
            }
        }
    }

    /**
     * Snapshot item lines. $quantities maps OrderItemID => quantity to snapshot only those items/qtys
     * (a partial invoice); null snapshots every item's full quantity.
     *
     * @param array<int,float>|null $quantities
     * @return int the last Sort index used
     */
    public static function snapshotItems(
        Order $order,
        string $lineClass,
        string $parentField,
        int $parentId,
        ?array $quantities = null,
        int $sort = 0
    ): int {
        foreach ($order->Items() as $item) {
            if ($quantities !== null && !isset($quantities[$item->ID])) {
                continue;
            }

            $qty = $quantities !== null ? (float) $quantities[$item->ID] : (float) $item->Quantity;
            if ($qty <= 0) {
                continue;
            }

            $line = self::itemLine($item, $lineClass, $qty);
            $line->$parentField = $parentId;
            $line->Sort = ++$sort;
            // Extension point: enrich the item line from its source OrderItem before it is frozen.
            $line->extend('updateSnapshotLine', $item, $order);
            $line->write();
        }

        return $sort;
    }

    /**
     * Snapshot the order's modifier lines (discount / tax / shipping / any modifier module), signed by Type.
     *
     * @return int the last Sort index used
     */
    public static function snapshotModifiers(
        Order $order,
        string $lineClass,
        string $parentField,
        int $parentId,
        int $sort = 0
    ): int {
        foreach ($order->Modifiers()->sort('Sort') as $modifier) {
            if (!self::isOnDocument($modifier)) {
                continue;
            }

            $line = self::modifierLine($modifier, $lineClass, $order);
            $line->$parentField = $parentId;
            $line->Sort = ++$sort;
            // Extension point: enrich the modifier line from its source OrderModifier.
            $line->extend('updateSnapshotLine', $modifier, $order);
            $line->write();
        }

        return $sort;
    }

    /**
     * VAT summary: one informational Tax line per rate, computed from the document's own lines, see {@link DocumentVat}. They
     * never change the total. Reads the lines already written for this document, so it must run after snapshotItems() and
     * snapshotModifiers().
     *
     * @param class-string $lineClass
     * @return int the last Sort index used
     */
    public static function snapshotTaxSummary(
        string $lineClass,
        string $parentField,
        int $parentId,
        int $sort = 0,
        ?Order $order = null
    ): int {
        // Reverse-charged orders carry no VAT (the buyer self-accounts); the reverse-charge modifier line
        // already removed it from the total, so emit no per-rate VAT lines. With VAT categories each line says it: a line of
        // the order can still have VAT.
        $lines = $lineClass::get()->filter($parentField, $parentId)->toArray();
        if ($order && $order->ReverseCharge && !DocumentVat::hasReversedCategory($lines)) {
            return $sort;
        }

        foreach (self::taxLines($lines, $lineClass) as $line) {
            $line->$parentField = $parentId;
            $line->Sort = ++$sort;
            $line->write();
        }

        return $sort;
    }

    /**
     * The lines of the VAT summary, not saved.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines of the document
     * @param class-string $lineClass
     * @return list<ShopInvoiceLine|ShopCreditMemoLine>
     */
    public static function taxLines(array $lines, string $lineClass): array
    {
        $out = [];
        foreach (DocumentVat::perRate($lines) as $rate => [, $vat]) {
            if ((float) $rate <= 0 || Amount::cents($vat) === 0) {
                continue;
            }
            $line = $lineClass::create();
            $line->Kind = 'Tax';
            $line->TaxRate = (float) $rate;
            $line->Title = DocumentVat::label((float) $rate);
            $line->Quantity = 1;
            $line->Amount = $vat;
            $out[] = $line;
        }

        return $out;
    }

    /**
     * A product line, not saved.
     *
     * @param class-string $lineClass
     * @param ?TaxDecision $decision its VAT; null asks the {@link Tax\TaxDecider}
     */
    public static function itemLine(
        OrderItem $item,
        string $lineClass,
        float $quantity,
        ?TaxDecision $decision = null
    ): ShopInvoiceLine|ShopCreditMemoLine {
        $buyable = $item->hasMethod('Buyable') ? $item->Buyable() : null;
        $unit = (float) $item->UnitPrice();

        $line = $lineClass::create();
        $line->Kind = 'Item';
        $line->Title = $item->getTableTitle();
        $line->SKU = $buyable && $buyable->InternalItemID ? (string) $buyable->InternalItemID : '';
        $line->Quantity = $quantity;
        $line->ExactQuantity = $quantity;
        $line->Details = DocumentLineText::details($item);
        $line->QuantityText = DocumentLineText::quantity($quantity, $item);
        $line->UnitAmount = $unit;
        $line->Amount = Amount::round($unit * $quantity);
        // The VAT of the product, by default its tax class (getTaxRate(), e.g. 0.09 food / 0.21 goods; 0 = untaxed). Since 1.4
        // with its category, exemption and tax country, see Tax\TaxDecider.
        ($decision ?? DocumentTax::decide($item))->applyTo($line);
        $line->OrderItemID = $item->ID;

        return $line;
    }

    /**
     * An adjustment line, not saved. Shipping and other costs get their VAT from the profile's `ancillary_vat`, see
     * {@link AncillaryCosts}.
     *
     * @param class-string $lineClass
     */
    public static function modifierLine(
        OrderModifier $modifier,
        string $lineClass,
        ?Order $order = null
    ): ShopInvoiceLine|ShopCreditMemoLine {
        $line = $lineClass::create();
        $line->Kind = 'Modifier';
        $line->Title = $modifier->getTableTitle();
        $line->Quantity = 1;
        $line->Amount = self::signedAmount($modifier);
        $line->OrderModifierID = $modifier->ID;
        AncillaryCosts::apply($line, $modifier, $order ?? ($modifier->Order()->exists() ? $modifier->Order() : null));

        return $line;
    }

    public static function signedAmount(OrderModifier $modifier): float
    {
        return Amount::round($modifier->Type === 'Deductable' ? -(float) $modifier->Amount : (float) $modifier->Amount);
    }

    /**
     * Not one that doesn't count for the total (the SubTotal marker, tax that is in the prices). And each modifier decides
     * itself whether it is shown: a discount or tax without effect hides itself (OrderDiscountModifier::ShowInTable() is
     * Amount > 0), just as in SilverShop's cart and order templates. That avoids "$0.00 Discount" rows.
     */
    public static function isOnDocument(OrderModifier $modifier): bool
    {
        return $modifier->Type !== 'Ignored' && (!$modifier->hasMethod('ShowInTable') || $modifier->ShowInTable());
    }
}
