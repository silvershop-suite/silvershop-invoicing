<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\DocumentTax;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Modifiers\OrderModifier;
use SilverShop\Model\Order;
use SilverShop\Model\OrderItem;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBField;

/**
 * What can still go on a new document: what an order has that isn't invoiced yet, or what an invoice has that isn't credited
 * yet. Both work the same:
 *
 * - The last part of a line gets the amount that is left of it, so that all parts together are the line, to the cent.
 * - Shipping costs and such go along when all products do.
 * - A discount, and VAT that is a line of its own, are divided in proportion.
 */
class OpenLines
{
    /** Quantities have four decimals (silvershop-suite/decimal-quantity). */
    private const NO_QUANTITY = 0.00005;

    /**
     * @param array<string, OpenLine> $lines
     * @param float $total what they should add up to, when everything goes on the document
     * @param bool $isWhole whether nothing of it is on another document
     * @param class-string<ShopInvoiceLine|ShopCreditMemoLine> $lineClass
     */
    private function __construct(
        private readonly array $lines,
        private readonly float $total,
        private readonly bool $isWhole,
        private readonly string $lineClass
    ) {
    }

    /**
     * What isn't on an issued invoice yet. A cancelled invoice doesn't count, and neither does what was credited by product.
     *
     * @param ?array<int, float> $quantities for the texts on the lines: order item ID => what will be taken
     * @param bool $withDrafts whether what is on a draft is taken as well
     * @param ?ShopInvoice $except a draft that doesn't count, to see what it can have
     * @param class-string<ShopInvoiceLine|ShopCreditMemoLine> $lineClass
     */
    public static function toInvoice(
        Order $order,
        ?array $quantities = null,
        bool $withDrafts = true,
        ?ShopInvoice $except = null,
        string $lineClass = ShopInvoiceLine::class
    ): self {
        $balance = new OrderBalance($order);
        $taken = [];
        $takenTotal = 0.0;
        $documents = array_filter($balance->invoices(), static fn (ShopInvoice $each): bool => !$balance->isCancelled($each));
        if ($withDrafts) {
            array_push($documents, ...ShopInvoice::get()->filter(['OrderID' => $order->ID, 'Status' => 'Draft'])->toArray());
        }
        foreach ($documents as $invoice) {
            if ($except && (int) $invoice->ID === (int) $except->ID) {
                continue;
            }
            $lines = $invoice->Lines()->exclude('Kind', 'Tax')->toArray();
            $credited = $invoice->isIssued() ? self::creditedLines($invoice) : [];
            foreach ([[1, $lines], [-1, $credited]] as [$sign, $each]) {
                foreach ($each as $line) {
                    $key = self::sourceKey($line);
                    $taken[$key]['quantity'] = ($taken[$key]['quantity'] ?? 0.0) + $sign * $line->exactQuantity();
                    $taken[$key]['amount'] = ($taken[$key]['amount'] ?? 0.0) + $sign * (float) $line->Amount;
                    $takenTotal += $sign * (float) $line->Amount;
                }
            }
        }

        $open = [];
        $totals = self::totalsOf($order);
        foreach ($order->Items() as $item) {
            $key = 'item-' . $item->ID;
            $quantity = (float) $item->Quantity - ($taken[$key]['quantity'] ?? 0.0);
            if ($quantity <= self::NO_QUANTITY) {
                continue;
            }
            $now = isset($quantities[$item->ID]) ? min($quantity, (float) $quantities[$item->ID]) : $quantity;
            // The VAT of the product: its tax class by default, see Tax\TaxDecider.
            $decision = DocumentTax::decide($item, $order);
            $line = self::withHook(DocumentLineSnapshotter::itemLine($item, $lineClass, round($now, 4), $decision), $item, $order);
            $amount = Amount::round($totals[$item->ID] - ($taken[$key]['amount'] ?? 0.0));
            $rate = $decision->rate;
            $open[$key] = new OpenLine(
                OpenLine::PRODUCT,
                $line,
                round($quantity, 4),
                max(0.0, $amount),
                $item,
                $rate === null ? null : (float) $line->TaxRate
            );
        }
        foreach ($order->Modifiers()->sort('Sort') as $modifier) {
            $key = 'modifier-' . $modifier->ID;
            $amount = Amount::round(DocumentLineSnapshotter::signedAmount($modifier) - ($taken[$key]['amount'] ?? 0.0));
            if (!DocumentLineSnapshotter::isOnDocument($modifier) || (isset($taken[$key]) && Amount::cents($amount) === 0)) {
                continue;
            }
            $line = DocumentLineSnapshotter::modifierLine($modifier, $lineClass, $order);
            $line->Amount = $amount;
            self::withHook($line, $modifier, $order);
            $role = self::role($modifier, (float) DocumentLineSnapshotter::signedAmount($modifier));
            // Costs that were lowered after they were invoiced need a credit memo.
            if ($amount >= 0 || $role !== OpenLine::COSTS) {
                $open[$key] = new OpenLine($role, $line, 1.0, Amount::round($line->Amount), $modifier, (float) $line->TaxRate);
            }
        }

        return new self($open, Amount::round($balance->total() - $takenTotal), !$taken, $lineClass);
    }

    /**
     * What isn't on an issued credit memo yet. The lines of the invoice are copied, whatever happened to the order since.
     *
     * @param ?array<string, float> $quantities for the texts on the lines: key => what will be taken
     */
    public static function toCredit(ShopInvoice $invoice, ?array $quantities = null): self
    {
        $credited = self::creditedLines($invoice);
        $order = $invoice->Order();
        $open = [];
        $invoiceLines = $invoice->Lines()->exclude('Kind', 'Tax')->sort(['Sort' => 'ASC', 'ID' => 'ASC'])->toArray();
        foreach ($invoiceLines as $line) {
            if ($line->Kind === 'Modifier' && $line->FollowsGoods && (float) $line->Amount > 0) {
                // Each part with the VAT it had on the invoice.
                $open += self::partsToCredit($line, $invoiceLines, $credited, $order);
                continue;
            }
            $quantity = $line->exactQuantity();
            $amount = (float) $line->Amount;
            foreach ($credited as $memoLine) {
                if ($memoLine->credits($line)) {
                    $quantity -= $memoLine->exactQuantity();
                    $amount -= (float) $memoLine->Amount;
                }
            }
            $amount = Amount::round($amount);
            $isProduct = $line->Kind === 'Item';
            if ($isProduct ? $quantity <= self::NO_QUANTITY : Amount::cents($amount) === 0) {
                continue;
            }

            $key = 'line-' . $line->ID;
            $source = $isProduct ? $line->OrderItem() : $line->OrderModifier();
            $source = $source->exists() ? $source : null;
            $copy = ShopCreditMemoLine::create();
            if ($source) {
                // For fields that a module only has on credit memos. The rest is as on the invoice.
                self::withHook($copy, $source, $order);
            }
            $copy->copyFrom($line);
            $now = $isProduct ? round(isset($quantities[$key]) ? min($quantity, $quantities[$key]) : $quantity, 4) : 1.0;
            if ($isProduct && abs($now - $line->exactQuantity()) > self::NO_QUANTITY) {
                $copy->Quantity = $now;
                $copy->ExactQuantity = $now;
                $copy->QuantityText = $line->QuantityText ? DocumentLineText::quantity($now, $source) : null;
            }
            $copy->Amount = $amount;
            $role = $isProduct ? OpenLine::PRODUCT : self::role($source, (float) $line->Amount);
            $open[$key] = new OpenLine($role, $copy, round($quantity, 4), $amount, $source, (float) $line->TaxRate);
        }

        $left = OrderBalance::ofInvoice($invoice)->left($invoice);
        // Nothing credited yet, also not an amount.
        $isWhole = Amount::cents($left) === Amount::cents($invoice->Total);

        return new self($open, $left, $isWhole, ShopCreditMemoLine::class);
    }

    /**
     * The parts of costs that followed the goods on an invoice, each with its VAT, minus what credit memos credited of them.
     *
     * @param list<ShopInvoiceLine> $invoiceLines
     * @param list<ShopCreditMemoLine> $credited
     * @return array<string, OpenLine>
     */
    private static function partsToCredit(ShopInvoiceLine $line, array $invoiceLines, array $credited, Order $order): array
    {
        $parts = DocumentVat::partsOfFollowing($invoiceLines, $line);
        $groups = DocumentVat::describe($invoiceLines);
        $source = $line->OrderModifier();
        $source = $source->exists() ? $source : null;
        $open = [];
        foreach ($parts as $group => $part) {
            $amount = $part;
            foreach ($credited as $memoLine) {
                if ($memoLine->credits($line) && in_array((string) $memoLine->InvoiceLinePart, [$group, ''], true)) {
                    // A memo line without a part credited the whole line: in proportion.
                    $amount -= $memoLine->InvoiceLinePart === '' ? (float) $memoLine->Amount * $part / (float) $line->Amount
                        : (float) $memoLine->Amount;
                }
            }
            $amount = Amount::round($amount);
            if (Amount::cents($amount) === 0) {
                continue;
            }
            [$category, $rate] = DocumentVat::parseKey($group);
            $copy = ShopCreditMemoLine::create();
            if ($source) {
                self::withHook($copy, $source, $order);
            }
            $copy->copyFrom($line);
            $copy->FollowsGoods = false;
            $copy->TaxRate = $rate;
            $copy->TaxCategory = $category ?? ($rate > 0 ? VatCategory::STANDARD : null);
            $copy->ExemptionCode = $groups[$group]['code'] ?? null;
            $copy->ExemptionText = $groups[$group]['text'] ?? null;
            $copy->InvoiceLinePart = $group;
            if (count($parts) > 1) {
                $label = $category === null ? ($rate > 0 ? DocumentVat::label($rate) : _t('SilverShop\\Invoicing\\Tax.NONE', 'no VAT'))
                    : VatCategory::text($category);
                $copy->Title = $line->Title . ' (' . $label . ')';
            }
            $copy->Amount = $amount;
            $key = 'line-' . $line->ID . '|' . $group;
            $open[$key] = new OpenLine(OpenLine::COSTS, $copy, 1.0, $amount, $source, $rate);
        }

        return $open;
    }

    /**
     * The quantities of the products that are left.
     *
     * @return array<string, float>
     */
    public function quantities(): array
    {
        return array_map(static fn (OpenLine $open): float => $open->quantity, $this->withRole(OpenLine::PRODUCT));
    }

    /**
     * @return array<string, array{int, float}> key => the ID of the order item, and what is left of it
     */
    public function quantitiesByItem(): array
    {
        return array_map(
            static fn (OpenLine $open): array => [(int) $open->line->OrderItemID, $open->quantity],
            $this->withRole(OpenLine::PRODUCT)
        );
    }

    /**
     * @return list<string> the keys of the shipping costs and such that are left
     */
    public function costs(): array
    {
        return array_keys($this->withRole(OpenLine::COSTS));
    }

    public function isEmpty(): bool
    {
        return !$this->lines;
    }

    /**
     * The amount of each line for a document with these products and costs.
     *
     * @param array<string, float> $quantities
     * @param ?list<string> $costs null when they go along with the last products
     * @return array<string, float> only the lines that go on it
     */
    public function amounts(array $quantities, ?array $costs = null): array
    {
        $amounts = [];
        $isLast = true;
        $products = $this->withRole(OpenLine::PRODUCT);
        foreach ($products as $key => $open) {
            $quantity = (float) ($quantities[$key] ?? 0);
            $isLast = $isLast && $quantity > $open->quantity - self::NO_QUANTITY;
            if ($quantity > self::NO_QUANTITY) {
                $amounts[$key] = self::amountOf($open, $quantity);
            }
        }
        $here = array_sum($amounts);
        $all = array_sum(array_map(static fn (OpenLine $open): float => $open->amount, $products));

        $isEverything = $isLast;
        foreach ($this->withRole(OpenLine::COSTS) as $key => $open) {
            if ($costs === null ? $isLast : in_array($key, $costs, true)) {
                $amounts[$key] = $open->amount;
            } else {
                $isEverything = false;
            }
        }
        foreach ($this->withRole(OpenLine::DISCOUNT) as $key => $open) {
            $amounts[$key] = $isLast ? $open->amount : Amount::round($all > 0 ? $open->amount * $here / $all : 0);
        }
        foreach ($this->withRole(OpenLine::VAT) as $key => $open) {
            $amounts[$key] = $isEverything ? $open->amount : $this->shareOfVat($open, $amounts);
        }

        return $amounts;
    }

    /**
     * Only the discounts and VAT of amounts().
     *
     * @param array<string, float> $quantities
     * @param list<string> $costs
     * @return array<string, float>
     */
    public function followingAmounts(array $quantities, array $costs): array
    {
        return array_intersect_key(
            $this->amounts($quantities, $costs),
            $this->withRole(OpenLine::DISCOUNT) + $this->withRole(OpenLine::VAT)
        );
    }

    /**
     * The lines for a new document, not saved, with the VAT summary.
     *
     * @param ?array<string, float> $quantities null is everything
     * @param ?list<string> $costs null when they go along with the last products
     * @return list<ShopInvoiceLine|ShopCreditMemoLine>
     */
    public function take(?array $quantities = null, ?array $costs = null, bool $withVat = true): array
    {
        $amounts = $this->amounts($quantities ?? $this->quantities(), $costs);
        if (!$amounts) {
            return [];
        }

        $lines = [];
        foreach ($this->lines as $key => $open) {
            if (!isset($amounts[$key]) || ($open->role !== OpenLine::PRODUCT && !$amounts[$key] && !$this->isWhole)) {
                continue;
            }
            $open->line->Amount = $amounts[$key];
            $lines[] = $open->line;
        }
        $difference = $this->isEverything($quantities, $costs) ? $this->difference(array_sum($amounts), count($lines)) : null;
        if ($difference) {
            $lines[] = $difference;
        }

        // With VAT categories each line says whether it has VAT, also on an order with reverse charge.
        $withVat = $withVat || DocumentVat::hasReversedCategory($lines);
        if ($withVat) {
            array_push($lines, ...DocumentLineSnapshotter::taxLines($lines, $this->lineClass));
        }

        return $lines;
    }

    /**
     * The items and modifiers of an order together.
     */
    public static function sumOf(Order $order): float
    {
        return array_sum(self::totalsOf($order)) + self::sumOfModifiers($order);
    }

    private function isEverything(?array $quantities, ?array $costs): bool
    {
        if ($costs !== null && array_diff($this->costs(), $costs)) {
            return false;
        }
        foreach ($quantities === null ? [] : $this->quantities() as $key => $quantity) {
            if (($quantities[$key] ?? 0) < $quantity - self::NO_QUANTITY) {
                return false;
            }
        }

        return true;
    }

    /**
     * Core rounds the total of an order once and each line on its own, so they can be a cent apart. The document says so. A
     * bigger difference is only known to be right when nothing is on another document.
     */
    private function difference(float $sum, int $count): ShopInvoiceLine|ShopCreditMemoLine|null
    {
        $cents = Amount::cents($this->total - $sum);
        $isRounding = abs($cents) <= max(2, $count);
        if (!$cents || (!$isRounding && !$this->isWhole)) {
            return null;
        }

        $line = $this->lineClass::create();
        $line->Kind = 'Modifier';
        $line->Title = $isRounding
            ? _t('SilverShop\\Invoicing\\Document.ROUNDING', 'Rounding')
            : _t('SilverShop\\Invoicing\\Document.DIFFERENCE', 'Difference with the total');
        $line->Quantity = 1;
        $line->Amount = Amount::round($this->total - $sum);

        return $line;
    }

    /**
     * @return array<string, OpenLine>
     */
    private function withRole(string $role): array
    {
        return array_filter($this->lines, static fn (OpenLine $open): bool => $open->role === $role);
    }

    /**
     * As the customer calculates it, price × quantity. The last part gets what is left.
     */
    private static function amountOf(OpenLine $open, float $quantity): float
    {
        if (abs($quantity - $open->quantity) <= self::NO_QUANTITY) {
            return $open->amount;
        }
        $share = Amount::round($open->amount * $quantity / $open->quantity);
        $product = Amount::round((float) $open->line->UnitAmount * $quantity);

        return abs(Amount::cents($product) - Amount::cents($share)) <= 1 ? $product : $share;
    }

    /**
     * In proportion to the VAT on the lines that are on the document.
     *
     * @param array<string, float> $amounts
     */
    private function shareOfVat(OpenLine $vat, array $amounts): float
    {
        $products = $this->withRole(OpenLine::PRODUCT);
        $all = array_sum(array_map(static fn (OpenLine $open): float => $open->amount, $products));
        $discount = array_sum(array_map(static fn (OpenLine $open): float => $open->amount, $this->withRole(OpenLine::DISCOUNT)));
        $afterDiscount = $all > 0 ? 1 + $discount / $all : 1;
        $hasRates = (bool) array_filter($products, static fn (OpenLine $open): bool => (float) $open->rate > 0);
        $isReverse = DocumentVat::isReverseCharge($vat->source);
        $own = $vat->source ? (float) $vat->source->getField('Rate') : 0.0;
        // With VAT categories reverse charge takes the VAT out of their lines only.
        $onlyReversed = $isReverse && DocumentVat::hasReversedCategory(array_map(static fn (OpenLine $open) => $open->line, $this->lines));

        $here = 0.0;
        $total = 0.0;
        foreach ($this->lines as $key => $open) {
            if (!in_array($open->role, [OpenLine::PRODUCT, OpenLine::COSTS], true)) {
                continue;
            }
            $isProduct = $open->role === OpenLine::PRODUCT;
            if ($onlyReversed && !in_array((string) $open->line->TaxCategory, VatCategory::REVERSED, true)) {
                continue;
            }
            if ($hasRates) {
                $rate = $open->rate ?? ($isReverse ? 0.0 : $own);
                $weight = $isReverse ? $rate / (1 + $rate) : $rate;
            } else {
                // One rate for everything that core counted before the tax.
                $weight = $isProduct || (int) $open->source?->getField('Sort') < (int) $vat->source?->getField('Sort') ? 1.0 : 0.0;
            }
            $weight *= $isProduct ? $afterDiscount : 1;
            $total += $weight * $open->amount;
            $here += $weight * ($amounts[$key] ?? 0.0);
        }

        return Amount::round($total > 0 ? $vat->amount * $here / $total : 0);
    }

    private static function role(?DataObject $modifier, float $amount): string
    {
        return match (true) {
            DocumentVat::isVat($modifier) => OpenLine::VAT,
            $amount < 0 => OpenLine::DISCOUNT,
            default => OpenLine::COSTS,
        };
    }

    /**
     * The product lines of the issued credit memos of an invoice. Not of a memo for an amount: which products that was for
     * isn't known. Version 1.2 put all the lines of the order on those, so they don't add up to the total.
     *
     * @return list<ShopCreditMemoLine>
     */
    private static function creditedLines(ShopInvoice $invoice): array
    {
        $lines = [];
        foreach (ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Issued']) as $memo) {
            if ($memo->isByProduct()) {
                array_push($lines, ...$memo->Lines()->exclude('Kind', 'Tax')->toArray());
            }
        }

        return $lines;
    }

    private static function sourceKey(ShopInvoiceLine|ShopCreditMemoLine $line): string
    {
        return match (true) {
            $line->OrderItemID > 0 => 'item-' . $line->OrderItemID,
            $line->OrderModifierID > 0 => 'modifier-' . $line->OrderModifierID,
            default => 'other',
        };
    }

    /**
     * Extension point: enrich a line from the order item or modifier it comes from, before it is saved. Not for its amount:
     * that follows from the order or invoice.
     */
    private static function withHook(
        ShopInvoiceLine|ShopCreditMemoLine $line,
        DataObject $source,
        Order $order
    ): ShopInvoiceLine|ShopCreditMemoLine {
        $line->extend('updateSnapshotLine', $source, $order);

        return $line;
    }

    /**
     * The total of each item. Core keeps it with the item, but it isn't there for every order (an import), and the prices of
     * a cart can change while the customer pays. What adds up to the total of the order is right.
     *
     * @return array<int, float>
     */
    private static function totalsOf(Order $order): array
    {
        $kept = [];
        $calculated = [];
        foreach ($order->Items() as $item) {
            $total = $item->Total();
            $kept[$item->ID] = Amount::round($total instanceof DBField ? $total->getValue() : $total);
            $calculated[$item->ID] = Amount::round((float) $item->UnitPrice() * (float) $item->Quantity);
        }

        $others = self::sumOfModifiers($order);
        $total = (float) $order->getField('Total');
        $fits = static fn (array $items): bool
            => abs(Amount::cents(array_sum($items) + $others - $total)) <= max(2, count($items));

        return $fits($kept) && !$fits($calculated) ? $kept : $calculated;
    }

    private static function sumOfModifiers(Order $order): float
    {
        $sum = 0.0;
        foreach ($order->Modifiers() as $modifier) {
            if ($modifier->Type !== 'Ignored') {
                $sum += DocumentLineSnapshotter::signedAmount($modifier);
            }
        }

        return $sum;
    }
}
