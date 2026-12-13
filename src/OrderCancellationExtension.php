<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * Applied to {@link \SilverShop\Model\Order}. Since 1.7. When an order that nobody paid for is cancelled (status AdminCancelled or
 * MemberCancelled), each of its issued invoices is cancelled with a reversing credit memo, as the invoice's "Cancel invoice" does,
 * and emailed when invoices are (Settings → Shop → Invoicing). Only while invoices are made by themselves. An order with money
 * paid is left to staff: its refund makes the credit memo.
 *
 * @extends Extension<\SilverShop\Model\Order>
 */
class OrderCancellationExtension extends Extension
{
    use NotedPerOrder;

    private const CANCELLED = ['AdminCancelled', 'MemberCancelled'];

    /**
     * A save starts clean: a cancellation noted by an earlier save of this order that failed doesn't count. Runs before core's
     * status transition (`Order::onBeforeWrite()` calls the extensions first).
     */
    protected function onBeforeWrite(): void
    {
        $this->forget($this->getOwner());
    }

    protected function onStatusChange($fromStatus, $toStatus): void
    {
        if (in_array((string) $toStatus, self::CANCELLED, true) && !in_array((string) $fromStatus, self::CANCELLED, true)) {
            $this->note($this->getOwner());
        } else {
            $this->forget($this->getOwner());
        }
    }

    protected function onAfterWrite(): void
    {
        $order = $this->getOwner();
        if (!$this->takeNote($order)) {
            return;
        }
        $config = SiteConfig::current_site_config();
        if (!ShopInvoice::config()->get('auto_invoice_on_capture') || !$config->InvoiceAutoOnCapture) {
            return;
        }
        // The order is cancelled, so a problem here may not stop that.
        try {
            $balance = new OrderBalance($order);
            if ($balance->paid() > 0) {
                return;
            }
            foreach ($balance->invoices() as $invoice) {
                $memo = CreditMemoService::creditMemoForInvoice($invoice);
                if ($memo && $config->InvoiceEmailOnIssue) {
                    DocumentEmailService::send($memo);
                }
            }
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, order %d: The invoice of the cancelled order could not be cancelled', $order->ID),
                ['exception' => $e]
            );
        }
    }
}
