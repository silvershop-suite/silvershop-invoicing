<?php

namespace SilverShop\Invoicing;

/**
 * What has been paid of a document at this moment. A document records it when it is issued, because that is what it prints;
 * the CMS and the customer's account ask for it again, because an issued document can't become paid later.
 *
 * Payments belong to the order, so they are counted for its invoices in the order in which those were issued.
 */
class DocumentPayment
{
    public const PAID = 'Paid';

    public const PARTLY_PAID = 'PartlyPaid';

    public const UNPAID = 'Unpaid';

    /** The customer has paid with a method where the shop collects the money later. */
    public const AUTHORISED = 'Authorised';

    /** A total of zero. */
    public const NOTHING_DUE = 'NothingDue';

    /** A credit memo without a refund, or an invoice of which nothing is left after its credit memos. */
    public const CREDITED = 'Credited';

    public const REFUNDED = 'Refunded';

    public function __construct(
        public readonly string $status,
        public readonly float $paid = 0.0,
        public readonly float $due = 0.0
    ) {
    }

    public static function ofCreditMemo(ShopCreditMemo $memo): self
    {
        $payment = $memo->Payment();

        return new self($payment->exists() && CreditMemoService::isReturned($payment) ? self::REFUNDED : self::CREDITED);
    }

    public static function ofInvoice(ShopInvoice $invoice): self
    {
        if (round((float) $invoice->Total, 2) <= 0) {
            return new self(self::NOTHING_DUE);
        }

        $order = $invoice->Order();
        if (!$order->exists()) {
            return new self(self::UNPAID, 0.0, (float) $invoice->Total);
        }

        $balance = new OrderBalance($order, $invoice);
        $before = $balance->leftBefore($invoice);
        $total = $balance->left($invoice);
        if ($total <= 0) {
            return new self(self::CREDITED);
        }

        // A shop can also mark an order as paid without a payment in the system, such as a bank transfer.
        if ($order->IsPaid() && !$order->Payments()->filter('Status', 'Refunded')->exists()) {
            return new self(self::PAID, $total);
        }

        // Not more than what is open on the whole order: in version 1.2 two payments for one order had an invoice each.
        $due = static fn (float $received, float $open): float => $received > 0
            ? round(max(0, min($total - min($total, max(0, $received - $before)), $open)), 2)
            : $total;
        // What was refunded is not to be paid again, also when the shop still has to issue the credit memo for it.
        $refunded = CreditMemoService::waiting($order);
        $open = $due((float) $order->TotalPaid() + $refunded, (float) $order->TotalOutstanding(false));
        if ($open <= 0) {
            return new self(self::PAID, $total);
        }
        if ($due((float) $order->TotalPaidOrAuthorized() + $refunded, (float) $order->TotalOutstanding(true)) <= 0) {
            return new self(self::AUTHORISED, $total - $open);
        }

        return new self($open < $total ? self::PARTLY_PAID : self::UNPAID, round($total - $open, 2), $open);
    }

    /**
     * In the current language.
     */
    public function label(): string
    {
        return match ($this->status) {
            self::PARTLY_PAID => _t('SilverShop\\Invoicing\\Document.PARTLY_PAID', 'Partly paid'),
            self::UNPAID => _t('SilverShop\\Invoicing\\Document.UNPAID', 'Not yet paid'),
            self::AUTHORISED => _t('SilverShop\\Invoicing\\Document.AUTHORISED', 'Payment approved'),
            self::NOTHING_DUE => _t('SilverShop\\Invoicing\\Document.NOTHING_DUE', 'Nothing to pay'),
            self::CREDITED => _t('SilverShop\\Invoicing\\Document.CREDITED', 'Credited'),
            self::REFUNDED => _t('SilverShop\\Invoicing\\Document.REFUNDED', 'Refunded'),
            default => _t('SilverShop\\Invoicing\\Document.PAID', 'Paid'),
        };
    }
}
