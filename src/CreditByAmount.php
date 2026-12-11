<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;

/**
 * A credit memo for an amount. A payment provider only knows how much was returned, not for which products, so the memo says
 * that it is a part of the invoice.
 *
 * When everything on the invoice has the same VAT, the VAT in the amount is certain. Otherwise it is divided over the rates in
 * proportion to what the invoice has of each. That is a rule and not a fact, so the shop has to look at it.
 */
final class CreditByAmount
{
    /**
     * @param array<string, float> $left what is left of each part: a rate, or (for prices without VAT) a line with the VAT
     * @param array<string, ShopInvoiceLine|ShopCreditMemoLine> $vatLines of the invoice or order
     * @param array<string, array{category: ?string, rate: float, code: ?string, text: ?string}> $groups see DocumentVat::describe()
     */
    private function __construct(
        private readonly array $left,
        private readonly array $vatLines,
        private readonly bool $hasVatSummary,
        private readonly string $of,
        private readonly array $groups = []
    ) {
    }

    public static function ofInvoice(ShopInvoice $invoice): self
    {
        $lines = $invoice->Lines()->toArray();
        $hasVatSummary = $invoice->Lines()->filter('Kind', 'Tax')->exists();
        $parts = self::partsOf($lines, $hasVatSummary, (float) $invoice->Total);
        $left = OrderBalance::ofInvoice($invoice)->left($invoice);
        $memos = ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Issued'])->toArray();

        return new self(
            self::leftOf($parts, $memos, $hasVatSummary, (float) $invoice->Total, $left),
            self::vatLinesOf($lines),
            $hasVatSummary,
            _t('SilverShop\\Invoicing\\Document.OF_INVOICE', 'invoice {number}', ['number' => $invoice->Number]),
            DocumentVat::describe($lines)
        );
    }

    /**
     * For an order without an invoice in this module.
     *
     * @param list<ShopCreditMemoLine> $lines of the whole order
     * @param list<ShopCreditMemo> $memos the ones it already has
     */
    public static function ofOrder(Order $order, array $lines, array $memos, float $total, float $left): self
    {
        $hasVatSummary = (bool) array_filter($lines, static fn (ShopCreditMemoLine $line): bool => $line->Kind === 'Tax');

        return new self(
            self::leftOf(self::partsOf($lines, $hasVatSummary, $total), $memos, $hasVatSummary, $total, $left),
            self::vatLinesOf($lines),
            $hasVatSummary,
            _t('SilverShop\\Invoicing\\Document.OF_ORDER', 'order {number}', ['number' => $order->Reference]),
            DocumentVat::describe($lines)
        );
    }

    /**
     * Whether every amount of it has the same VAT.
     */
    public function isCertain(): bool
    {
        $amounts = array_diff_key(array_filter($this->left), $this->vatLines);
        if (count($amounts) !== 1 || !$this->vatLines) {
            return count($amounts) === 1;
        }

        // VAT that was added to the prices: is it on everything?
        $vat = 0.0;
        foreach ($this->vatLines as $line) {
            $vat += (float) $line->OrderModifier()->getField('Rate') * reset($amounts);
        }

        return abs(Amount::cents($vat) - Amount::cents(array_sum(array_intersect_key($this->left, $this->vatLines)))) <= 2;
    }

    /**
     * @return list<ShopCreditMemoLine> that add up to the amount, not saved
     */
    public function lines(float $amount, string $title): array
    {
        $isRest = Amount::cents($amount) === Amount::cents(array_sum($this->left));
        $amounts = array_filter($isRest ? $this->left : Amount::split($amount, $this->left));
        $rates = count(array_diff_key(array_filter($this->left), $this->vatLines));

        $lines = [];
        foreach ($amounts as $key => $part) {
            $line = ShopCreditMemoLine::create();
            $line->Quantity = 1;
            $line->Amount = $part;
            if (isset($this->vatLines[$key])) {
                $line->Kind = 'Modifier';
                $line->Title = $this->vatLines[$key]->Title;
                $line->OrderModifierID = $this->vatLines[$key]->OrderModifierID;
            } else {
                // A rate, or since 1.4 a VAT category with the rate the prices were made with ("K:0.2100").
                [$category, $rate] = DocumentVat::parseKey((string) $key);
                $line->Kind = 'Item';
                $line->Title = $title . ($rates > 1 ? sprintf(' (%s)', self::rateLabel((string) $key)) : '');
                $line->ExactQuantity = 1;
                $line->QuantityText = '1';
                $line->UnitAmount = $part;
                $line->TaxRate = $rate;
                if ($category !== null) {
                    $line->TaxCategory = $category;
                    $line->ExemptionCode = $this->groups[$key]['code'] ?? (VatCategory::EXEMPTION_CODES[$category] ?? null);
                    $line->ExemptionText = $this->groups[$key]['text'] ?? null;
                } elseif (isset($this->groups[$key]['category'])) {
                    $line->TaxCategory = $this->groups[$key]['category'];
                }
            }
            $lines[] = $line;
        }

        return $this->hasVatSummary
            ? [...$lines, ...DocumentLineSnapshotter::taxLines($lines, ShopCreditMemoLine::class)]
            : $lines;
    }

    /**
     * What it is a part of: "invoice INV-2026-00001".
     */
    public function of(): string
    {
        return $this->of;
    }

    /**
     * The first rate of which these lines have more than there is, or null.
     *
     * @param array<ShopCreditMemoLine> $lines
     */
    public function rateWithTooMuch(array $lines, float $total): ?string
    {
        foreach (self::partsOf($lines, $this->hasVatSummary, $total) as $key => $amount) {
            // Each line is rounded.
            if (!isset($this->vatLines[$key]) && Amount::cents($amount) > Amount::cents($this->left[$key] ?? 0) + count($lines)) {
                return self::rateLabel((string) $key);
            }
        }

        return null;
    }

    private static function rateLabel(string $key): string
    {
        [$category, $rate] = DocumentVat::parseKey($key);
        if ($category !== null) {
            return VatCategory::text($category);
        }

        return $rate > 0 ? DocumentVat::label($rate) : _t('SilverShop\\Invoicing\\Tax.NONE', 'no VAT');
    }

    /**
     * Without a VAT summary (reverse charge) each rate still has its part, as the amount without VAT.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     * @return array<string, float> that add up to the total
     */
    private static function partsOf(array $lines, bool $hasVatSummary, float $total): array
    {
        $vatLines = self::vatLinesOf($lines);
        $parts = array_map(static fn ($line): float => (float) $line->Amount, $vatLines);
        $hasRates = (bool) array_filter($lines, static fn ($line): bool => $line->Kind !== 'Tax' && (float) $line->TaxRate > 0);
        if ($hasVatSummary || $vatLines || $hasRates) {
            foreach (DocumentVat::perRate($lines) as $rate => [$amount, $vat]) {
                $parts[$rate] = $vatLines ? $amount - $vat : $amount;
            }
        }

        return Amount::split($total, array_sum($parts) > 0 ? $parts : ['0.0000' => 1.0]);
    }

    /**
     * @return array<string, ShopInvoiceLine|ShopCreditMemoLine>
     */
    private static function vatLinesOf(array $lines): array
    {
        $found = [];
        foreach ($lines as $line) {
            if (DocumentVat::isAddedVat($line)) {
                $found['vat-' . $line->OrderModifierID] = $line;
            }
        }

        return $found;
    }

    /**
     * @param array<string, float> $parts
     * @param array<ShopCreditMemo> $memos
     * @return array<string, float> that add up to what is left
     */
    private static function leftOf(array $parts, array $memos, bool $hasVatSummary, float $total, float $left): array
    {
        $open = $parts;
        $credited = 0.0;
        foreach ($memos as $memo) {
            if ($memo->addsUp()) {
                $credited += (float) $memo->Total;
                foreach (self::partsOf($memo->Lines()->toArray(), $hasVatSummary, (float) $memo->Total) as $key => $amount) {
                    $open[$key] = ($open[$key] ?? 0.0) - $amount;
                }
            }
        }
        // Version 1.2 put all the lines on a memo for a part, so only its total is known.
        foreach (Amount::split(max(0.0, $total - $left - $credited), $parts) as $key => $amount) {
            $open[$key] -= $amount;
        }
        $open = array_map(static fn (float $amount): float => max(0.0, Amount::round($amount)), $open);

        return Amount::split($left, array_sum($open) > 0 ? $open : $parts);
    }
}
