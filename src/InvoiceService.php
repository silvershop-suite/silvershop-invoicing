<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\DocumentTax;
use SilverShop\Model\Order;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DB;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * Makes {@link ShopInvoice}s from an order.
 *
 * Lines are module-agnostic: item lines come from Order->Items(); adjustment lines come from
 * Order->Modifiers() (discount / tax / shipping / any modifier module) via the generic OrderModifier
 * interface (Amount + Type + getTableTitle), so Σ lines == Order->Total().
 *
 * The rule: all invoices of an order, minus its credit memos, are never more than the order. So every method here only
 * invoices what isn't invoiced yet. See {@link OrderBalance} and {@link OpenLines}.
 */
class InvoiceService
{
    /**
     * Create (or return the existing) invoice for a captured payment. Idempotent per payment.
     *
     * There is one invoice for the sale: the first payment gives an invoice for all that isn't invoiced yet, and later
     * payments are counted on it. So a payment for something that is invoiced gives no new invoice, but the one it is for.
     *
     * A draft that is there becomes the invoice: staff made it for this, and it can have a note. It stays a draft when it no
     * longer fits the order.
     */
    public static function invoiceForPayment(Payment $payment): ?ShopInvoice
    {
        $order = $payment->Order();
        if (!$order || !$order->exists()) {
            return null;
        }

        self::giveReference($order);
        $made = [];
        $invoice = OrderLock::run($order->ID, static function () use ($order, $payment, &$made): ?ShopInvoice {
            $existing = ShopInvoice::get()->filter(['PaymentID' => $payment->ID, 'Status' => 'Issued'])->first();
            if ($existing) {
                return $existing;
            }

            $order = OrderLock::fresh($order);
            // Own code can ask for the invoice before the money is there.
            $expected = $payment->Status === 'Captured' ? 0.0 : (float) $payment->getAmount();
            $isCovered = static function () use ($order, $expected): bool {
                $balance = new OrderBalance($order);

                return $balance->isInvoiced()
                    && ($balance->room() <= 0 || Amount::cents($balance->paid() + $expected) <= Amount::cents($balance->invoiced()));
            };

            $isHeld = false;
            foreach (ShopInvoice::get()->filter(['OrderID' => $order->ID, 'Status' => 'Draft'])->sort('ID') as $draft) {
                if ($isCovered()) {
                    continue;
                }
                if (!$draft->checkBeforeIssue()->isOk()) {
                    // The checks would stop any invoice now (the details of the shop, the customer's address): this draft
                    // waits for staff, and no other one is made.
                    $isHeld = $draft->holdIfNotRight() || $isHeld;
                    continue;
                }
                if (self::issueDraft($draft, $payment)) {
                    $made[] = $draft;
                }
            }
            if (!$isCovered() && !$isHeld) {
                $rest = self::make($order, null, $payment, true, false);
                $made = [...$made, ...array_filter([$rest])];
            }

            return end($made) ?: (new OrderBalance($order))->invoiceOf($payment);
        });
        self::finish($made);
        if ($invoice && !$made) {
            LedgerDocumentLink::linkPayment($payment, $invoice);
        }

        return $invoice;
    }

    /**
     * Whether an invoice is made by itself at this moment ("placement", "payment" or "dispatch"). Both switches must allow it
     * (the YAML `ShopInvoice.auto_invoice_on_capture` and the setting under Settings → Shop → Invoicing), and the profile's
     * `issue_on` says when: when the order is placed (paid or not), at payment, at dispatch (an order with nothing to send at
     * payment), or never. With "placement" a payment still asks: it is then counted on the invoice of the placement, or makes
     * the invoice when the placement made none (an online payment comes before the placement). Where every invoice prints its
     * date of supply (`supply_date: always`, Germany and Austria) and the order is neither paid nor sent, the placement makes
     * none: the invoice comes at the payment or at dispatch, whichever is first.
     */
    public static function issuesAutomaticallyOn(string $moment, Order $order): bool
    {
        if (!ShopInvoice::config()->get('auto_invoice_on_capture') || !SiteConfig::current_site_config()->InvoiceAutoOnCapture) {
            return false;
        }
        $issueOn = CountryProfile::current()->issueOn();

        return match ($moment) {
            'placement' => $issueOn === 'placement' && !(self::waitsForSupply($issueOn) && !self::knowsSupplyDate($order)),
            'payment' => in_array($issueOn, ['payment', 'placement'], true) || ($issueOn === 'dispatch' && !self::hasGoods($order)),
            'dispatch' => $issueOn === 'dispatch' || self::waitsForSupply($issueOn),
            default => false,
        };
    }

    /**
     * At placement, where every invoice has to print its date of supply: it waits for the payment or the dispatch.
     */
    private static function waitsForSupply(string $issueOn): bool
    {
        return $issueOn === 'placement' && CountryProfile::current()->showsSupplyDateAlways();
    }

    /**
     * Whether an invoice made now would know its date of supply: the order is sent or paid.
     */
    private static function knowsSupplyDate(Order $order): bool
    {
        return ShopInvoice::create(['OrderID' => $order->ID])->expectedSupplyDate() !== null;
    }

    /**
     * Whether the order has something to send: a product that is not a service (silvershop-suite/vat-compliance knows which
     * are). Without that module everything is goods.
     */
    public static function hasGoods(Order $order): bool
    {
        foreach ($order->Items() as $item) {
            if (!DocumentTax::decide($item, $order)->isService) {
                return true;
            }
        }

        return false;
    }

    /**
     * Invoices everything of the order that isn't on an issued invoice. Returns the last invoice when that is nothing.
     */
    public static function invoiceForOrder(Order $order, ?Payment $payment = null): ShopInvoice
    {
        self::giveReference($order);
        $made = [];
        $invoice = OrderLock::run($order->ID, static function () use ($order, $payment, &$made): ShopInvoice {
            $order = OrderLock::fresh($order);
            $balance = new OrderBalance($order);
            $invoice = $balance->isInvoiced() && $balance->room() <= 0 ? null : self::make($order, null, $payment, true, false);
            $made = array_filter([$invoice]);
            $invoices = $balance->invoices();

            return $invoice ?? end($invoices);
        });
        self::finish($made);

        return $invoice;
    }

    /**
     * Core gives an order its reference when it is placed, which is just after the payment for which this invoice is made. The
     * invoice prints it, so the order gets it now and keeps it. Only that column: saving a cart also changes its language.
     *
     * In a transaction of its own: another process can do the same for this order, and the first one counts.
     */
    private static function giveReference(Order $order): void
    {
        if (!$order->isInDB() || $order->getField('Reference')) {
            return;
        }

        $connection = DB::get_conn();
        $connection->transactionStart();
        try {
            $order->generateReference();
            DB::prepared_query(
                'UPDATE "SilverShop_Order" SET "Reference" = ? WHERE "ID" = ? AND ("Reference" IS NULL OR "Reference" = \'\')',
                [$order->getField('Reference'), $order->ID]
            );
            $isFirst = DB::affected_rows() > 0;
        } catch (Throwable $e) {
            $connection->transactionRollback();
            throw $e;
        }
        $isFirst ? $connection->transactionEnd() : $connection->transactionRollback();
        if (!$isFirst) {
            $order->Reference = DB::prepared_query('SELECT "Reference" FROM "SilverShop_Order" WHERE "ID" = ?', [$order->ID])->value();
        }
        $order->flushCache(false);
    }

    /**
     * Quantity of each order item already invoiced across all of the order's invoices, drafts included. Without what was
     * credited: that can be invoiced again.
     *
     * @return array<int,float> OrderItemID => quantity
     */
    public static function invoicedQuantities(Order $order): array
    {
        $remaining = self::remainingQuantities($order);
        $out = [];
        foreach ($order->Items() as $item) {
            $out[$item->ID] = round((float) $item->Quantity - ($remaining[$item->ID] ?? 0), 4);
        }

        return $out;
    }

    /**
     * Remaining quantity still to invoice per order item (only items with something left).
     *
     * @return array<int,float> OrderItemID => quantity
     */
    public static function remainingQuantities(Order $order): array
    {
        $out = [];
        foreach (OpenLines::toInvoice($order)->quantitiesByItem() as [$itemID, $quantity]) {
            $out[$itemID] = $quantity;
        }

        return $out;
    }

    public static function isFullyInvoiced(Order $order): bool
    {
        return count(self::remainingQuantities($order)) === 0;
    }

    /**
     * Create a partial invoice for the given quantities ([OrderItemID => qty]); each is clamped to what
     * remains. Shipping costs and such are added on the invoice that completes the order. A discount, and VAT that is added
     * to the prices, are divided over the invoices in proportion, so Σ all invoices == Order->Total(). Returns null when
     * nothing invoiceable was requested, or when it would be more than the order.
     *
     * @param array<int|string,float|int|string> $quantities
     */
    public static function invoiceForItems(
        Order $order,
        array $quantities,
        ?Payment $payment = null,
        bool $issue = false
    ): ?ShopInvoice {
        $invoice = OrderLock::run($order->ID, static function () use ($order, $quantities, $payment, $issue): ?ShopInvoice {
            $order = OrderLock::fresh($order);
            $toInvoice = [];
            foreach (self::remainingQuantities($order) as $itemID => $left) {
                $quantity = min($left, (float) ($quantities[$itemID] ?? 0));
                if ($quantity > 0) {
                    $toInvoice[$itemID] = $quantity;
                }
            }

            return $toInvoice ? self::make($order, $toInvoice, $payment, $issue, true) : null;
        });
        // A draft is not sent until finalised.
        self::finish($invoice?->isIssued() ? [$invoice] : []);

        return $invoice;
    }

    /**
     * @param ?array<int,float> $quantities null is everything that is left
     * @param bool $withDrafts whether what is on a draft counts as invoiced
     */
    private static function make(
        Order $order,
        ?array $quantities,
        ?Payment $payment,
        bool $issue,
        bool $withDrafts
    ): ?ShopInvoice {
        $locale = ShopInvoice::resolveDocumentLocale($order);

        // Line, modifier and tax titles are in the document's locale (frozen with the document).
        return ShopInvoice::withLocale($locale, static function () use ($order, $quantities, $payment, $issue, $withDrafts, $locale) {
            $wanted = $quantities;
            if ($quantities !== null) {
                $wanted = [];
                foreach ($quantities as $itemID => $quantity) {
                    $wanted['item-' . $itemID] = $quantity;
                }
            }
            $lines = OpenLines::toInvoice($order, $quantities, $withDrafts)->take($wanted, null, !$order->ReverseCharge);
            $total = ShopInvoice::sumOf($lines);
            $balance = new OrderBalance($order);
            $isNothing = $balance->isInvoiced() && Amount::cents($total) <= 0;
            if ($issue && ($isNothing || Amount::cents($total) > max(0, Amount::cents($balance->room())))) {
                // Something was taken off the order after it was invoiced, so this would be too much. Staff have to make a
                // credit memo for that first: see InvoicesToCheckReport.
                return null;
            }

            return ShopInvoice::make([
                'OrderID' => $order->ID,
                'Currency' => $order->Currency(),
                'Locale' => $locale,
            ], $lines, $order, $payment, $issue);
        });
    }

    private static function issueDraft(ShopInvoice $draft, Payment $payment): bool
    {
        if ((float) $draft->Total <= 0) {
            return false;
        }

        try {
            $draft->PaymentID = $draft->PaymentID ?: $payment->ID;
            $draft->finalise();
        } catch (ValidationException $e) {
            // It no longer fits the order. Staff see why when they issue it.
            return false;
        }

        return true;
    }

    /**
     * What doesn't have to be in the transaction.
     *
     * @param array<ShopInvoice> $invoices
     */
    private static function finish(array $invoices): void
    {
        // One that the checks kept a draft is not sent.
        foreach (array_filter($invoices, static fn (ShopInvoice $invoice): bool => $invoice->isIssued()) as $invoice) {
            $invoice->afterIssue();
            // Optionally email the customer once the invoice is fully committed (opt-in via SiteConfig).
            if (SiteConfig::current_site_config()->InvoiceEmailOnIssue) {
                DocumentEmailService::send($invoice);
            }
        }
    }
}
