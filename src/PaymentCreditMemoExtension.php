<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Omnipay\Model\Payment;
use Throwable;

/**
 * Applied to {@link \SilverStripe\Omnipay\Model\Payment}. When a payment is refunded, make a credit memo for what that takes
 * off the invoices of its order (idempotent per payment).
 *
 * For a partial refund, omnipay saves the part as a payment of its own, and then the first payment with what is left of it.
 * Only after that second step is it known what the shop still has.
 */
class PaymentCreditMemoExtension extends Extension
{
    public function onAfterWrite(): void
    {
        $payment = $this->getOwner();
        if (!$payment->OrderID || $payment->isPartial()) {
            return;
        }

        if ($payment->Status === 'Refunded') {
            $this->creditMemoFor($payment);
        }
        // Not when something else of an old payment is saved.
        if (!$this->isNewAmount($payment)) {
            return;
        }
        // The newest first: that is the one that was just made.
        foreach ($payment->getPartialPayments()->filter('Status', 'Refunded') as $part) {
            $this->creditMemoFor($part);
        }
    }

    private function isNewAmount(Payment $payment): bool
    {
        $changed = $payment->getChangedFields(false, Payment::CHANGE_VALUE);

        return isset($changed['Status']) || isset($changed['MoneyAmount']) || isset($changed['Money']);
    }

    /**
     * The money is returned, so a problem here may not stop the rest.
     */
    private function creditMemoFor(Payment $payment): void
    {
        try {
            CreditMemoService::creditMemoForPayment($payment);
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, order %d: The credit memo could not be made', $payment->OrderID),
                ['exception' => $e]
            );
        }
    }
}
