<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use WeakMap;

/**
 * Since 1.7.1. For the extensions on {@link Order} that note something while an order is saved (placed, sent, cancelled) and
 * act once that save is stored. Silverstripe makes one instance of an extension for all orders, so what a save noted is kept
 * with its own order: a save that failed may not make the next save of another order issue its invoice or credit memo.
 */
trait NotedPerOrder
{
    /**
     * @var WeakMap<Order, true>|null
     */
    private ?WeakMap $noted = null;

    private function note(Order $order): void
    {
        $noted = $this->noted();
        $noted[$order] = true;
    }

    private function forget(Order $order): void
    {
        $noted = $this->noted();
        unset($noted[$order]);
    }

    /**
     * Whether a save of this order noted it. Forgotten at once, so the order's next save doesn't act on it again.
     */
    private function takeNote(Order $order): bool
    {
        $noted = $this->noted();
        $isNoted = isset($noted[$order]);
        unset($noted[$order]);

        return $isNoted;
    }

    /**
     * @return WeakMap<Order, true>
     */
    private function noted(): WeakMap
    {
        return $this->noted ??= new WeakMap();
    }
}
