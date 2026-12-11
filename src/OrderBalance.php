<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use SilverStripe\Omnipay\Model\Payment;

/**
 * What the issued documents of an order add up to. The rule: its invoices, minus their credit memos, are never more than the
 * order, because a shop owes the VAT on everything it invoices.
 */
class OrderBalance
{
    /** @var list<ShopInvoice> issued, the oldest first */
    private array $invoices;

    /** @var array<int, float> what the credit memos leave of each invoice */
    private array $left = [];

    /**
     * @param ?ShopInvoice $with one that isn't saved or issued yet, to count it as well
     */
    public function __construct(private readonly Order $order, ?ShopInvoice $with = null)
    {
        $invoices = ShopInvoice::get()->filter(['OrderID' => $order->ID, 'Status' => 'Issued']);
        $this->invoices = array_values($with ? $invoices->exclude('ID', (int) $with->ID)->toArray() : $invoices->toArray());
        if ($with) {
            $this->invoices[] = $with;
        }
        // One that isn't issued yet comes last.
        $moment = static fn (ShopInvoice $each): array => [
            $each->isIssued() && $each->Issued ? (string) $each->Issued : '9999',
            $each->ID ?: PHP_INT_MAX,
        ];
        usort($this->invoices, static fn (ShopInvoice $a, ShopInvoice $b): int => $moment($a) <=> $moment($b));

        foreach ($this->invoices as $each) {
            $this->left[(int) $each->ID] = Amount::round($each->Total);
        }
        // A memo counts for its own invoice. What it has more than that (version 1.2 made one memo for a refund of several
        // invoices) counts for the others that were there at that time.
        foreach (ShopCreditMemo::get()->filter(['OrderID' => $order->ID, 'Status' => 'Issued'])->sort('ID') as $memo) {
            $credit = Amount::round($memo->Total);
            $ids = [(int) $memo->InvoiceID];
            foreach ($this->invoices as $each) {
                if ($moment($each)[0] <= (string) $memo->Issued) {
                    $ids[] = (int) $each->ID;
                }
            }
            foreach (array_unique(array_filter($ids)) as $id) {
                $used = max(0.0, min($credit, $this->left[$id] ?? 0.0));
                if ($used > 0) {
                    $this->left[$id] = Amount::round($this->left[$id] - $used);
                    $credit = Amount::round($credit - $used);
                }
            }
        }
    }

    /**
     * Also when the order is deleted.
     */
    public static function ofInvoice(ShopInvoice $invoice): self
    {
        $order = $invoice->Order();
        if (!$order->exists()) {
            $order = Order::create();
            $order->ID = (int) $invoice->OrderID;
        }

        return new self($order, $invoice);
    }

    /**
     * @return list<ShopInvoice>
     */
    public function invoices(): array
    {
        return $this->invoices;
    }

    /**
     * What the order costs.
     */
    public function total(): float
    {
        $total = Amount::round($this->order->getField('Total'));

        // Core calculates a cart when somebody looks at it.
        return $total === 0.0 && $this->order->IsCart() ? Amount::round(OpenLines::sumOf($this->order)) : $total;
    }

    /**
     * All invoices, minus their credit memos.
     */
    public function invoiced(): float
    {
        return Amount::round(array_sum($this->left));
    }

    /**
     * What can still be invoiced. Below zero when the order was made cheaper after it was invoiced.
     */
    public function room(): float
    {
        return Amount::round($this->total() - $this->invoiced());
    }

    /**
     * What the shop has received and not returned.
     */
    public function paid(): float
    {
        return Amount::round($this->order->TotalPaid());
    }

    /**
     * What the credit memos leave of this invoice.
     */
    public function left(ShopInvoice $invoice): float
    {
        return $this->left[(int) $invoice->ID] ?? 0.0;
    }

    /**
     * What is left of the invoices before this one, together.
     */
    public function leftBefore(ShopInvoice $invoice): float
    {
        $before = 0.0;
        foreach ($this->left as $id => $amount) {
            if ($id === (int) $invoice->ID) {
                break;
            }
            $before += $amount;
        }

        return Amount::round($before);
    }

    /**
     * Whether nothing is left of it, so that the same products can be invoiced again.
     */
    public function isCancelled(ShopInvoice $invoice): bool
    {
        return $this->left($invoice) <= 0
            && ($invoice->Total > 0 || ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Issued'])->exists());
    }

    /**
     * Whether the order has an invoice that isn't cancelled.
     */
    public function isInvoiced(): bool
    {
        foreach ($this->invoices as $invoice) {
            if (!$this->isCancelled($invoice)) {
                return true;
            }
        }

        return false;
    }

    /**
     * The invoice for which a payment is counted: the oldest one that the payments before it didn't cover.
     */
    public function invoiceOf(Payment $payment): ?ShopInvoice
    {
        $before = 0.0;
        foreach ($this->order->Payments()->filter(['Status' => 'Captured', 'ID:LessThan' => $payment->ID]) as $earlier) {
            $before += (float) $earlier->getAmount();
        }

        $found = null;
        foreach ($this->invoices as $invoice) {
            if ($this->left($invoice) <= 0) {
                continue;
            }
            $found = $invoice;
            if (Amount::cents($before) < Amount::cents($this->leftBefore($invoice) + $this->left($invoice))) {
                break;
            }
        }

        return $found;
    }
}
