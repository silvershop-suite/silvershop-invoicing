<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;
use Throwable;

/**
 * Applied to {@link \SilverShop\Model\Order}. When an order is sent (status Sent), it records the date in core's `Dispatched`
 * when nothing did, for the date of supply on the invoice and the report "Shipped, not yet invoiced". With the profile's
 * `issue_on: dispatch` it issues the invoice then.
 *
 * @extends Extension<\SilverShop\Model\Order>
 */
class OrderSupplyExtension extends Extension
{
    use NotedPerOrder;

    /**
     * A save starts clean: a dispatch noted by an earlier save of this order that failed doesn't count. Runs before core's
     * status transition (`Order::onBeforeWrite()` calls the extensions first).
     */
    protected function onBeforeWrite(): void
    {
        $this->forget($this->getOwner());
    }

    protected function onStatusChange($fromStatus, $toStatus): void
    {
        $order = $this->getOwner();
        if ($toStatus !== 'Sent' || $fromStatus === 'Sent') {
            return;
        }
        if (!$order->Dispatched) {
            $order->Dispatched = DBDatetime::now()->getValue();
        }
        $this->note($order);
    }

    protected function onAfterWrite(): void
    {
        $order = $this->getOwner();
        if (!$this->takeNote($order)) {
            return;
        }
        if (!InvoiceService::issuesAutomaticallyOn('dispatch', $order)) {
            return;
        }
        // The order is sent, so a problem here may not stop that.
        try {
            InvoiceService::invoiceForOrder($order);
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, order %d: The invoice could not be made at dispatch', $order->ID),
                ['exception' => $e]
            );
        }
    }
}
