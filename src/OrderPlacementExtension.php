<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverStripe\Core\Extension;
use SilverStripe\Core\Injector\Injector;
use Throwable;

/**
 * Applied to {@link \SilverShop\Model\Order}. Since 1.7. With `issue_on: placement` (Settings → Shop → Invoicing → "When the
 * order is placed") it issues the invoice when the order is placed, also when it isn't paid yet (a bank transfer, a manual
 * payment, a business customer on account). Core places the order and saves it right after `onPlaceOrder`; the invoice is made
 * when that save is done. An online payment comes before the placement and has made the invoice already: then nothing more is
 * made.
 *
 * @extends Extension<\SilverShop\Model\Order>
 */
class OrderPlacementExtension extends Extension
{
    use NotedPerOrder;

    /**
     * Noted for this order only. Core saves the order right after this hook, so the note can't be cleared when a save starts;
     * when that save fails, only a later save of this same order (placed in memory) acts on it.
     */
    protected function onPlaceOrder(): void
    {
        $this->note($this->getOwner());
    }

    protected function onAfterWrite(): void
    {
        $order = $this->getOwner();
        if (!$this->takeNote($order)) {
            return;
        }
        if (!InvoiceService::issuesAutomaticallyOn('placement', $order)) {
            return;
        }
        // The customer has placed the order, so a problem here may not stop that.
        try {
            InvoiceService::invoiceForOrder($order);
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, order %d: The invoice could not be made at placement', $order->ID),
                ['exception' => $e]
            );
        }
    }
}
