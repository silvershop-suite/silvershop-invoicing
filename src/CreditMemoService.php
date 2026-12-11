<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Makes {@link ShopCreditMemo}s. A credit memo is always for one invoice, and copies its lines.
 *
 * After a refund:
 * - Everything is returned: the memo has the lines of the invoice (or what earlier memos left of it).
 * - A part is returned: the memo has that amount, as a part of the invoice. See {@link CreditByAmount}.
 * - It isn't certain which invoice or which VAT rate it was for: the memo is a draft, which the shop checks and issues.
 *
 * A refund of money that was never invoiced (the customer paid twice, or too much) needs no credit memo.
 */
class CreditMemoService
{
    /**
     * Create (or return the existing) credit memo for a refunded payment. Idempotent per payment. With several invoices there
     * can be more than one; this is the first.
     *
     * Null when there is nothing to credit: what was returned wasn't invoiced, or is on a credit memo that staff made before.
     */
    public static function creditMemoForPayment(Payment $payment): ?ShopCreditMemo
    {
        $order = $payment->Order();
        if (!$order || !$order->exists()) {
            return null;
        }

        $made = [];
        $memo = OrderLock::run($order->ID, static function () use ($order, $payment, &$made): ?ShopCreditMemo {
            $existing = ShopCreditMemo::get()->filter('PaymentID', $payment->ID)->sort('ID')->first();
            if ($existing) {
                return $existing;
            }
            $order = OrderLock::fresh($order);
            $amount = self::amountToCredit($order, $payment);
            $made = $amount > 0 ? self::credit($order, $amount, $payment) : [];

            return $made[0] ?? null;
        });
        self::finish($made);

        return $memo;
    }

    /**
     * Credits what is left of all invoices of the order, or a part of it for a payment. Returns the first credit memo. When
     * everything is credited already, that is the last one there is.
     *
     * For an order without an invoice in this module (invoiced elsewhere, or before the shop had it), give the number and date
     * of the original invoice: a credit memo has to refer to it. Without them that memo stays a draft, for staff to fill in.
     */
    public static function creditMemoForOrder(
        Order $order,
        ?Payment $payment = null,
        ?string $reason = null,
        ?string $originalInvoiceNumber = null,
        ?string $originalInvoiceDate = null
    ): ShopCreditMemo {
        $made = [];
        $original = array_filter(['OriginalInvoiceNumber' => $originalInvoiceNumber, 'OriginalInvoiceDate' => $originalInvoiceDate]);
        $memo = OrderLock::run($order->ID, static function () use ($order, $payment, $reason, $original, &$made): ShopCreditMemo {
            $order = OrderLock::fresh($order);
            $balance = new OrderBalance($order);
            $all = $balance->invoices() ? $balance->invoiced() : $balance->total();
            $amount = $payment ? min($all, Amount::round($payment->getAmount())) : $all;
            $made = self::credit($order, $amount, $payment, $reason, $original);

            return $made[0] ?? ShopCreditMemo::get()->filter('OrderID', $order->ID)->sort('ID', 'DESC')->first();
        });
        self::finish($made);

        return $memo;
    }

    /**
     * Cancel an issued invoice by issuing a reversing credit memo — the compliant "cancellation": the
     * invoice keeps its number and the credit memo offsets it (net zero). Copies the invoice's exact
     * lines, or what earlier credit memos left of them. Returns null if the invoice isn't issued or
     * nothing is left of it. Not auto-emailed.
     */
    public static function creditMemoForInvoice(ShopInvoice $invoice, ?string $reason = null): ?ShopCreditMemo
    {
        $memo = OrderLock::run((int) $invoice->OrderID, static function () use ($invoice, $reason): ?ShopCreditMemo {
            if (!$invoice->isIssued() || OrderBalance::ofInvoice($invoice)->isCancelled($invoice)) {
                return null;
            }

            return self::make($invoice, self::rest($invoice), null, $reason ?: self::inLanguageOf($invoice, static fn (): string => _t(
                'SilverShop\\Invoicing\\Document.CANCELLATION',
                'Cancellation of invoice {number}',
                ['number' => $invoice->Number]
            )), true);
        });
        $memo?->afterIssue();

        return $memo;
    }

    /**
     * A credit memo for products that the shop names: [OrderItemID => quantity], each at most what is left of it on the
     * invoice. A discount and the VAT follow in proportion. Like {@link InvoiceService::invoiceForItems()}.
     *
     * Make it before the refund, and the refund of that amount belongs to it: the draft is then issued.
     *
     * @param array<int|string, float|int|string> $quantities
     * @param ?bool $withCosts whether shipping costs and such are returned; null: when all products are
     */
    public static function creditMemoForItems(
        ShopInvoice $invoice,
        array $quantities,
        ?Payment $payment = null,
        bool $issue = false,
        ?bool $withCosts = null
    ): ?ShopCreditMemo {
        $memo = OrderLock::run(
            (int) $invoice->OrderID,
            static function () use ($invoice, $quantities, $payment, $issue, $withCosts): ?ShopCreditMemo {
                if (!$invoice->isIssued()) {
                    return null;
                }
                $lines = self::inLanguageOf($invoice, static function () use ($invoice, $quantities, $withCosts): array {
                    $wanted = [];
                    foreach (OpenLines::toCredit($invoice)->quantitiesByItem() as $key => [$item, $left]) {
                        $quantity = min($left, (float) ($quantities[$item] ?? 0));
                        if ($quantity > 0) {
                            $wanted[$key] = $quantity;
                        }
                    }
                    $open = OpenLines::toCredit($invoice, $wanted);
                    $costs = match ($withCosts) {
                        null => null,
                        true => $open->costs(),
                        false => [],
                    };

                    return $wanted || $withCosts ? $open->take($wanted, $costs, self::hasVatSummary($invoice)) : [];
                });
                $total = ShopCreditMemo::sumOf($lines);
                if ($total <= 0 || Amount::cents($total) > Amount::cents(OrderBalance::ofInvoice($invoice)->left($invoice))) {
                    return null;
                }

                return self::make($invoice, $lines, $payment, null, $issue);
            }
        );
        self::finish($memo ? [$memo] : []);

        return $memo;
    }

    /**
     * For staff: a draft with everything that is left of the invoice, to change. Returns the draft that is there already, if
     * it wasn't made for a refund.
     */
    public static function draftForInvoice(ShopInvoice $invoice): ?ShopCreditMemo
    {
        return OrderLock::run((int) $invoice->OrderID, static function () use ($invoice): ?ShopCreditMemo {
            if (!$invoice->isIssued() || OrderBalance::ofInvoice($invoice)->left($invoice) <= 0) {
                return null;
            }
            $draft = ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Draft', 'PaymentID' => 0])->first();
            if ($draft) {
                return $draft;
            }
            $lines = self::inLanguageOf(
                $invoice,
                static fn (): array => OpenLines::toCredit($invoice)->take(null, null, self::hasVatSummary($invoice))
            );

            // After a refund of an amount it isn't known which products are left.
            $isLeft = Amount::cents(ShopCreditMemo::sumOf($lines)) === Amount::cents(OrderBalance::ofInvoice($invoice)->left($invoice));

            return self::make($invoice, $isLeft ? $lines : self::rest($invoice), null, null, false);
        });
    }

    /**
     * Whether money went back to the customer.
     */
    public static function isReturned(Payment $payment): bool
    {
        return $payment->Status === 'Refunded' && !self::isNeverTaken($payment);
    }

    /**
     * When a shop collects less than the customer approved, omnipay also calls the rest "Refunded".
     */
    private static function isNeverTaken(Payment $payment): bool
    {
        return $payment->Status === 'Refunded' && $payment->getPartialPayments()?->filter('Status', 'Captured')->exists();
    }

    /**
     * What a refund takes off the invoices: never more than was refunded, and only as far as the invoices are more than what
     * the shop still has.
     */
    private static function amountToCredit(Order $order, Payment $payment): float
    {
        $amount = Amount::round($payment->getAmount());
        $balance = new OrderBalance($order);
        if (!$balance->invoices()) {
            // Invoices that were made elsewhere, or before the shop had this module.
            return min($amount, self::leftWithoutInvoice($order));
        }

        $paid = $balance->paid();
        // Staff can also enter a refund as a payment of its own, next to the one they received.
        if (($payment->getChangedFields(true)['Status']['before'] ?? '') === 'Created') {
            $paid -= $amount;
        }

        return min($amount, Amount::round($balance->invoiced() - self::waiting($order) - $paid));
    }

    /**
     * @return list<ShopCreditMemo>
     */
    /**
     * @param array<string, string> $original the number and date of an invoice made outside this module
     */
    private static function credit(Order $order, float $amount, ?Payment $payment, ?string $reason = null, array $original = []): array
    {
        $balance = new OrderBalance($order);
        if (!$balance->invoices()) {
            return self::creditWithoutInvoice($order, $amount, $payment, $reason, $original);
        }
        $prepared = $payment ? self::issuePrepared($order, $amount, $payment) : null;
        if ($prepared) {
            return [$prepared];
        }

        $invoices = array_filter($balance->invoices(), static fn (ShopInvoice $each): bool => $balance->left($each) > 0)
            ?: array_filter($balance->invoices(), static fn (ShopInvoice $each): bool => !$balance->isCancelled($each));
        $isWaiting = self::waiting($order) > 0;
        $isAll = !$isWaiting && Amount::cents($amount) >= Amount::cents($balance->invoiced());
        $isNeverTaken = $payment && self::isNeverTaken($payment);

        // Payments are counted for the oldest invoice first, so a refund is for the newest one first.
        $parts = [];
        foreach (array_reverse($invoices) as $invoice) {
            $parts[$invoice->ID] = $isAll
                ? $balance->left($invoice)
                : min($amount, Amount::round($balance->left($invoice) - self::waiting($order, $invoice)));
            $amount = Amount::round($amount - max(0.0, $parts[$invoice->ID]));
        }

        $made = [];
        foreach ($invoices as $invoice) {
            $part = $parts[$invoice->ID];
            if (!$isAll && $part <= 0) {
                continue;
            }
            $byAmount = self::inLanguageOf($invoice, static fn (): CreditByAmount => CreditByAmount::ofInvoice($invoice));
            $isCertain = !$isNeverTaken && ($isAll || (count($invoices) === 1 && !$isWaiting && $byAmount->isCertain()));
            $isRest = !$isWaiting && Amount::cents($part) === Amount::cents($balance->left($invoice));
            $lines = $isRest ? self::rest($invoice) : self::inLanguageOf(
                $invoice,
                static fn (): array => $byAmount->lines($part, self::partTitle($byAmount, $payment && !$isNeverTaken))
            );
            $text = $reason ?? ($isNeverTaken ? self::inLanguageOf($invoice, static fn (): string => _t(
                'SilverShop\\Invoicing\\Document.NOT_COLLECTED',
                'You approved this part of the payment, but we did not collect it.'
            )) : null);
            $made[] = self::make($invoice, $lines, $payment, $text, $isCertain, $isCertain ? 0.0 : $part);
        }

        return $made;
    }

    /**
     * For an order without an invoice in this module. The memo has to name the invoice it corrects (article 219 of Directive
     * 2006/112/EC): without its number and date it stays a draft, which says so in the CMS.
     *
     * @param array<string, string> $original OriginalInvoiceNumber, OriginalInvoiceDate
     * @return list<ShopCreditMemo>
     */
    private static function creditWithoutInvoice(
        Order $order,
        float $amount,
        ?Payment $payment,
        ?string $reason,
        array $original = []
    ): array {
        $memos = ShopCreditMemo::get()->filter('OrderID', $order->ID)->toArray();
        $total = (new OrderBalance($order))->total();
        $left = self::leftWithoutInvoice($order);
        $amount = min($amount, $left);
        if ($memos && $amount <= 0) {
            return [];
        }

        $locale = ShopCreditMemo::resolveDocumentLocale($order);
        [$lines, $isCertain] = ShopCreditMemo::withLocale($locale, static function () use ($order, $amount, $total, $left, $memos): array {
            $lines = OpenLines::toInvoice($order, null, false, null, ShopCreditMemoLine::class)
                ->take(null, null, !$order->ReverseCharge);
            if (!$memos && Amount::cents($amount) === Amount::cents($total)) {
                return [$lines, true];
            }
            $byAmount = CreditByAmount::ofOrder($order, $lines, $memos, $total, $left);

            return [
                $byAmount->lines($amount, self::partTitle($byAmount, true)),
                $byAmount->isCertain() || Amount::cents($amount) === Amount::cents($left),
            ];
        });

        return [ShopCreditMemo::make([
            'OrderID' => $order->ID,
            'Currency' => $order->Currency(),
            'Locale' => $locale,
            'Reason' => $reason,
            'ToCredit' => $isCertain ? 0.0 : $amount,
        ] + $original, $lines, $order, $payment, $isCertain)];
    }

    /**
     * Everything that is left of an invoice: its products, or an amount when an earlier memo was for an amount.
     *
     * @return list<ShopCreditMemoLine>
     */
    private static function rest(ShopInvoice $invoice): array
    {
        return self::inLanguageOf($invoice, static function () use ($invoice): array {
            $left = OrderBalance::ofInvoice($invoice)->left($invoice);
            $memos = ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Issued'])->toArray();
            $byProduct = 0.0;
            foreach ($memos as $memo) {
                $byProduct += $memo->isByProduct() ? (float) $memo->Total : 0.0;
            }
            $lines = Amount::cents($byProduct) === Amount::cents((float) $invoice->Total - $left)
                ? OpenLines::toCredit($invoice)->take(null, null, self::hasVatSummary($invoice))
                : [];
            if (Amount::cents(ShopCreditMemo::sumOf($lines)) !== Amount::cents($left)) {
                $byAmount = CreditByAmount::ofInvoice($invoice);
                $lines = $byAmount->lines(
                    $left,
                    _t('SilverShop\\Invoicing\\Document.REST_OF', 'Rest of {what}', ['what' => $byAmount->of()])
                );
            }

            return self::withVatThatIsLeft($invoice, $lines);
        });
    }

    /**
     * For the last memo of an invoice. VAT is rounded once on the invoice and once on each memo, so this one gets what is left.
     *
     * @param list<ShopCreditMemoLine> $lines
     * @return list<ShopCreditMemoLine>
     */
    public static function withVatThatIsLeft(ShopInvoice $invoice, array $lines): array
    {
        $memos = ShopCreditMemo::get()->filter(['InvoiceID' => $invoice->ID, 'Status' => 'Issued'])->toArray();
        foreach ($lines as $line) {
            if ($line->Kind !== 'Tax') {
                continue;
            }
            $vat = self::vatOf($invoice, (float) $line->TaxRate);
            foreach ($memos as $memo) {
                $vat -= self::vatOf($memo, (float) $line->TaxRate);
            }
            // More than a rounding is a memo of version 1.2, with the VAT of the whole order.
            if (abs(Amount::cents($vat) - Amount::cents($line->Amount)) <= count($memos) + 1) {
                $line->Amount = Amount::round($vat);
            }
        }

        return $lines;
    }

    private static function vatOf(ShopInvoice|ShopCreditMemo $document, float $rate): float
    {
        $vat = 0.0;
        foreach ($document->Lines()->filter('Kind', 'Tax') as $line) {
            $vat += abs((float) $line->TaxRate - $rate) < 0.00005 ? (float) $line->Amount : 0.0;
        }

        return $vat;
    }

    /**
     * @param float $toCredit for a draft: what its lines have to add up to
     */
    private static function make(
        ShopInvoice $invoice,
        array $lines,
        ?Payment $payment,
        ?string $reason,
        bool $issue,
        float $toCredit = 0.0
    ): ShopCreditMemo {
        return ShopCreditMemo::make([
            'OrderID' => $invoice->OrderID,
            'InvoiceID' => $invoice->ID,
            'Currency' => $invoice->Currency,
            'Locale' => $invoice->Locale,
            'Reason' => $reason,
            'ToCredit' => $toCredit,
            // As its invoice, also when the shop's setting changed since.
            'SmallBusiness' => (bool) $invoice->getField('SmallBusiness'),
        ], $lines, $invoice->Order(), $payment, $issue);
    }

    /**
     * A draft that staff made before they returned the money, when it is for the same amount.
     */
    private static function issuePrepared(Order $order, float $amount, Payment $payment): ?ShopCreditMemo
    {
        foreach (ShopCreditMemo::get()->filter(['OrderID' => $order->ID, 'Status' => 'Draft', 'PaymentID' => 0]) as $draft) {
            if (Amount::cents($draft->Total) !== Amount::cents($amount)) {
                continue;
            }
            $draft->PaymentID = $payment->ID;
            if (!$draft->checkBeforeIssue()->isOk()) {
                // It is for this refund, but not right yet: it waits for staff, and no second memo is made.
                $draft->skipLineSnapshot = true;
                $draft->write();
                $draft->holdIfNotRight();

                return $draft;
            }
            try {
                $draft->finalise();

                return $draft;
            } catch (ValidationException $e) {
                // Not right (any more). Staff see why when they issue it.
                continue;
            }
        }

        return null;
    }

    /**
     * What the drafts for earlier refunds will take off the invoices.
     */
    public static function waiting(Order $order, ?ShopInvoice $invoice = null): float
    {
        $drafts = ShopCreditMemo::get()->filter(['OrderID' => $order->ID, 'Status' => 'Draft', 'PaymentID:GreaterThan' => 0]);

        return Amount::round(array_sum(($invoice ? $drafts->filter('InvoiceID', $invoice->ID) : $drafts)->column('Total')));
    }

    private static function leftWithoutInvoice(Order $order): float
    {
        $credited = array_sum(ShopCreditMemo::get()->filter('OrderID', $order->ID)->column('Total'));

        return max(0.0, Amount::round((new OrderBalance($order))->total() - $credited));
    }

    private static function partTitle(CreditByAmount $byAmount, bool $isRefund): string
    {
        $what = ['what' => $byAmount->of()];

        return $isRefund
            ? _t('SilverShop\\Invoicing\\Document.PARTIAL_REFUND', 'Partial refund of {what}', $what)
            : _t('SilverShop\\Invoicing\\Document.PART_OF', 'Part of {what}', $what);
    }

    private static function hasVatSummary(ShopInvoice $invoice): bool
    {
        return $invoice->Lines()->filter('Kind', 'Tax')->exists();
    }

    /**
     * @template T
     * @param callable(): T $job
     * @return T
     */
    private static function inLanguageOf(ShopInvoice $invoice, callable $job): mixed
    {
        return ShopCreditMemo::withLocale((string) $invoice->Locale, $job);
    }

    /**
     * @param list<ShopCreditMemo> $memos
     */
    private static function finish(array $memos): void
    {
        foreach ($memos as $memo) {
            if (!$memo->isIssued()) {
                continue;
            }
            $memo->afterIssue();
            if (SiteConfig::current_site_config()->InvoiceEmailOnIssue) {
                DocumentEmailService::send($memo);
            }
        }
    }
}
