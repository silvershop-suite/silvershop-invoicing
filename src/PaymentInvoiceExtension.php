<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * Applied to {@link \SilverStripe\Omnipay\Model\Payment}. When a payment is captured, issue an
 * immutable invoice for what isn't invoiced yet of its order (idempotent per payment).
 */
class PaymentInvoiceExtension extends Extension
{
    public function onAfterWrite(): void
    {
        $payment = $this->getOwner();

        // Both must allow it: the developer master switch (ShopInvoice.auto_invoice_on_capture, YAML) and
        // the merchant setting (SiteConfig → Shop → Invoicing → "Automatically create ... on capture").
        if (!ShopInvoice::config()->get('auto_invoice_on_capture')) {
            return;
        }
        if (!SiteConfig::current_site_config()->InvoiceAutoOnCapture) {
            return;
        }

        if ($payment->Status === 'Captured' && $payment->OrderID) {
            // Core places the order after the payment is saved. The customer has paid, so a problem here may not stop that.
            try {
                InvoiceService::invoiceForPayment($payment);
            } catch (Throwable $e) {
                Injector::inst()->get(LoggerInterface::class)->error(
                    sprintf('Invoicing, order %d: The invoice could not be made', $payment->OrderID),
                    ['exception' => $e]
                );
            }
        }
    }
}
