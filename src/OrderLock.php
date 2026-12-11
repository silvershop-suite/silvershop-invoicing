<?php

namespace SilverShop\Invoicing;

use Error;
use RuntimeException;
use SilverShop\Model\Order;
use SilverStripe\ORM\DB;

/**
 * Two payments can be confirmed at the same moment, or one twice (by the payment provider and by the customer who returns), and
 * staff can press a button just then. Only one of them at a time may look what is invoiced and add a document to it.
 */
final class OrderLock
{
    /**
     * Runs the job in a transaction that nobody else can have for the same order. An error undoes everything, also the number
     * of a document.
     *
     * Not inside a transaction of your own that has read something already: MySQL would then not show what the other one did.
     *
     * @template T
     * @param callable(): T $job
     * @return T
     */
    public static function run(int $orderID, callable $job): mixed
    {
        $result = null;
        DB::get_conn()->withTransaction(static function () use ($orderID, $job, &$result): void {
            // Changes nothing, but the database gives the row to one transaction at a time. It has to be the first query: what
            // is read after it has the work of the one before. SELECT … FOR UPDATE doesn't exist in SQLite.
            DB::prepared_query(
                'UPDATE "SilverShop_Order" SET "LastEdited" = "LastEdited" WHERE "ID" = ?',
                [$orderID]
            );
            try {
                $result = $job();
            } catch (Error $e) {
                // withTransaction() only undoes an Exception. After an Error the transaction would stay open, and the rest of
                // the payment would be lost with it.
                throw new RuntimeException($e->getMessage(), 0, $e);
            }
        });

        return $result;
    }

    /**
     * As it is in the database now.
     */
    public static function fresh(Order $order): Order
    {
        return Order::get()->byID($order->ID) ?? $order;
    }
}
