<?php

namespace SilverShop\Invoicing;

use SilverShop\Admin\OrdersAdmin;
use SilverShop\Model\Order;
use SilverStripe\Core\Convert;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Reports\Report;

/**
 * Orders that are sent but not (fully) invoiced, with the last day for the invoice from the country profile
 * (`invoice_deadline`; in the Netherlands the 15th of the month after the supply, article 34g Wet OB). For a shop that invoices
 * by hand or at dispatch, such as business orders on account. It only reads.
 */
class ShippedNotInvoicedReport extends Report
{
    public function title()
    {
        return _t(self::class . '.TITLE', 'Shipped, not yet invoiced');
    }

    public function description()
    {
        return _t(
            self::class . '.DESCRIPTION',
            'Orders that are sent, of which not everything is invoiced. A business customer needs its invoice by the date in '
            . 'the list. This list changes nothing: open the order and create the invoice there.'
        );
    }

    public function group()
    {
        return _t('SilverShop\\Reports.GROUP', 'Shop');
    }

    public function sourceRecords($params = [], $sort = null, $limit = null)
    {
        $records = ArrayList::create();
        $profile = CountryProfile::current();
        $today = date('Y-m-d', strtotime((string) DBDatetime::now()->getValue()));
        $ids = self::orderIDs();
        foreach ($ids ? Order::get()->byIDs($ids)->sort(['Dispatched' => 'ASC', 'ID' => 'ASC']) : [] as $order) {
            // Invoices only: a credit memo for returned goods doesn't make the order "not invoiced".
            $balance = new OrderBalance($order);
            $invoiced = array_sum(array_map(static fn (ShopInvoice $each): float => (float) $each->Total, $balance->invoices()));
            $left = Amount::round($balance->total() - $invoiced);
            if (Amount::cents($left) <= 0) {
                continue;
            }
            $sent = $order->Dispatched ? date('Y-m-d', strtotime((string) $order->Dispatched)) : '';
            $deadline = $sent !== '' ? $profile->invoiceDeadline($sent) : null;
            $records->push(ArrayData::create([
                'Link' => OrdersAdmin::singleton()->getCMSEditLinkForManagedDataObject($order),
                'Reference' => $order->Reference,
                'Customer' => $order->Name,
                'Sent' => $sent,
                'InvoiceBy' => (string) $deadline,
                'Late' => $deadline !== null && $deadline < $today ? _t(self::class . '.LATE', 'Late') : '',
                'NotInvoiced' => Amount::nice($left),
            ]));
        }

        return $records;
    }

    public function columns()
    {
        return [
            'Reference' => [
                'title' => _t(self::class . '.ORDER', 'Order'),
                'formatting' => static fn ($value, $item): string => sprintf(
                    '<a href="%s">%s</a>',
                    Convert::raw2att($item->Link),
                    Convert::raw2xml($value)
                ),
            ],
            'Customer' => _t(self::class . '.CUSTOMER', 'Customer'),
            'Sent' => _t(self::class . '.SENT', 'Sent'),
            'InvoiceBy' => _t(self::class . '.INVOICE_BY', 'Invoice by'),
            'Late' => _t(self::class . '.LATE_COLUMN', 'Late'),
            'NotInvoiced' => _t(self::class . '.NOT_INVOICED', 'Not invoiced'),
        ];
    }

    /**
     * Sent orders (a dispatch date, or the status Sent or Complete) of which the issued invoices are less than their total.
     *
     * @return list<int>
     */
    public static function orderIDs(): array
    {
        $query = DB::query(<<<SQL
            SELECT "SilverShop_Order"."ID"
            FROM "SilverShop_Order"
            LEFT JOIN (
                SELECT "SilverShop_Invoice"."OrderID", SUM("SilverShop_Invoice"."Total") AS "Invoiced"
                FROM "SilverShop_Invoice" WHERE "SilverShop_Invoice"."Status" = 'Issued'
                GROUP BY "SilverShop_Invoice"."OrderID"
            ) AS "Invoices" ON "Invoices"."OrderID" = "SilverShop_Order"."ID"
            WHERE ("SilverShop_Order"."Dispatched" IS NOT NULL OR "SilverShop_Order"."Status" IN ('Sent', 'Complete'))
                AND "SilverShop_Order"."Status" NOT IN ('Cart', 'AdminCancelled', 'MemberCancelled')
                AND COALESCE("SilverShop_Order"."Total", 0) - COALESCE("Invoices"."Invoiced", 0) > 0.004
            SQL);

        return array_map('intval', $query->column('ID'));
    }
}
