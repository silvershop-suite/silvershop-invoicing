<?php

namespace SilverShop\Invoicing;

use SilverShop\Admin\OrdersAdmin;
use SilverShop\Model\Order;
use SilverStripe\Core\Convert;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\ORM\DB;
use SilverStripe\Reports\Report;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Orders of which the documents aren't right:
 *
 * - More is invoiced than the order. Until version 1.3 that happened when an order was paid in parts, or paid after somebody
 *   had made the invoice. It also happens when an order is made cheaper after it was invoiced.
 * - The customer has paid more than is invoiced, and the module couldn't make the invoice itself.
 *
 * It only reads. What has to be done is up to the shop: see the README.
 */
class InvoicesToCheckReport extends Report
{
    public function title()
    {
        return _t(self::class . '.TITLE', 'Invoices to check');
    }

    public function description()
    {
        return _t(
            self::class . '.DESCRIPTION',
            'Orders of which more is invoiced than they cost, or more is paid than is invoiced, and documents that could not '
            . 'issue themselves. This list changes nothing. If an order has an invoice too many, open that invoice and press '
            . 'Cancel invoice: that makes a credit memo.'
        );
    }

    public function group()
    {
        return _t('SilverShop\\Reports.GROUP', 'Shop');
    }

    public function sourceRecords($params = [], $sort = null, $limit = null)
    {
        $records = ArrayList::create();
        $ids = self::orderIDs();
        foreach ($ids ? Order::get()->byIDs($ids)->sort('ID', 'DESC') : [] as $order) {
            $balance = new OrderBalance($order);
            $tooMuch = -$balance->room();
            $records->push(ArrayData::create([
                'Link' => OrdersAdmin::singleton()->getCMSEditLinkForManagedDataObject($order),
                'Reference' => $order->Reference,
                'Customer' => $order->Name,
                'Problem' => self::heldProblem($order) ?? ($tooMuch > 0
                    ? _t(self::class . '.TOO_MUCH', '{amount} too much invoiced', ['amount' => Amount::nice($tooMuch)])
                    : _t(self::class . '.NOT_INVOICED', '{amount} paid and not invoiced', [
                        'amount' => Amount::nice(min($balance->paid(), $balance->total()) - $balance->invoiced()),
                    ])),
                'Total' => Amount::nice($balance->total()),
                'Invoiced' => Amount::nice($balance->invoiced()),
                'Paid' => Amount::nice($balance->paid()),
                'Invoices' => implode(', ', array_map(
                    static fn (ShopInvoice $invoice): string => $invoice->Number . ' (' . Amount::nice($balance->left($invoice)) . ')',
                    $balance->invoices()
                )),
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
            'Problem' => _t(self::class . '.PROBLEM', 'What'),
            'Total' => _t(self::class . '.ORDER_TOTAL', 'Order total'),
            'Invoiced' => _t(self::class . '.INVOICED', 'Invoiced, minus credit memos'),
            'Paid' => _t(self::class . '.PAID', 'Paid'),
            'Invoices' => _t(self::class . '.INVOICES', 'Invoices (what is left of them)'),
        ];
    }

    /**
     * For the list of invoices in the CMS, as long as there is something to check.
     */
    public static function notice(): ?LiteralField
    {
        $count = count(self::orderIDs());
        if (!$count) {
            return null;
        }

        return LiteralField::create('InvoicesToCheckNotice', sprintf(
            '<p class="message warning">%s <a href="%s">%s</a></p>',
            Convert::raw2xml(_t(
                self::class . '.NOTICE',
                'Orders of which more is invoiced than they cost, or more is paid than is invoiced: {count}.',
                ['count' => $count]
            )),
            Convert::raw2att(self::singleton()->getLink()),
            Convert::raw2xml(_t(self::class . '.NOTICE_LINK', 'See which'))
        ));
    }

    /**
     * Only orders that have an invoice of this module. The database adds up all orders at once.
     *
     * @return list<int>
     */
    public static function orderIDs(): array
    {
        $invoiced = '"Sums"."Invoiced" - COALESCE("Sums"."Credited", 0)';
        $total = 'COALESCE("SilverShop_Order"."Total", 0)';
        // A shop that makes its invoices itself, per delivery, has paid orders that aren't invoiced yet all the time.
        $isAutomatic = ShopInvoice::config()->get('auto_invoice_on_capture')
            && SiteConfig::current_site_config()->InvoiceAutoOnCapture
            && in_array(CountryProfile::current()->issueOn(), ['payment', 'placement'], true);
        $notInvoiced = $isAutomatic
            ? ' OR (COALESCE("Sums"."Paid", 0) - (' . $invoiced . ') > 0.004 AND ' . $total . ' - (' . $invoiced . ') > 0.004'
                . ' AND "SilverShop_Order"."Status" NOT IN (\'AdminCancelled\', \'MemberCancelled\'))'
            : '';
        $query = DB::query(<<<SQL
            SELECT "SilverShop_Order"."ID"
            FROM "SilverShop_Order"
            INNER JOIN (
                SELECT "Invoices"."OrderID", "Invoices"."Invoiced",
                    (
                        SELECT SUM("SilverShop_CreditMemo"."Total") FROM "SilverShop_CreditMemo"
                        WHERE "SilverShop_CreditMemo"."OrderID" = "Invoices"."OrderID" AND "SilverShop_CreditMemo"."Status" = 'Issued'
                    ) AS "Credited",
                    (
                        SELECT SUM("Omnipay_Payment"."MoneyAmount") FROM "Omnipay_Payment"
                        WHERE "Omnipay_Payment"."OrderID" = "Invoices"."OrderID" AND "Omnipay_Payment"."Status" = 'Captured'
                    ) AS "Paid"
                FROM (
                    SELECT "SilverShop_Invoice"."OrderID", SUM("SilverShop_Invoice"."Total") AS "Invoiced"
                    FROM "SilverShop_Invoice"
                    WHERE "SilverShop_Invoice"."Status" = 'Issued'
                    GROUP BY "SilverShop_Invoice"."OrderID"
                ) AS "Invoices"
            ) AS "Sums" ON "Sums"."OrderID" = "SilverShop_Order"."ID"
            WHERE ($invoiced) - $total > 0.004$notInvoiced
            SQL);

        return array_values(array_unique([...array_map('intval', $query->column('ID')), ...self::heldOrderIDs()]));
    }

    /**
     * Orders with a document that should have issued itself, but that the checks kept a draft (see DocumentValidator).
     *
     * @return list<int>
     */
    public static function heldOrderIDs(): array
    {
        $ids = [];
        foreach ([ShopInvoice::class, ShopCreditMemo::class] as $class) {
            $ids = [...$ids, ...$class::get()->filter('Status', 'Draft')->exclude('IssueProblem', [null, ''])->column('OrderID')];
        }

        return array_values(array_unique(array_map('intval', $ids)));
    }

    /**
     * What a held draft of the order says, or null.
     */
    private static function heldProblem(Order $order): ?string
    {
        foreach ([ShopInvoice::class, ShopCreditMemo::class] as $class) {
            $draft = $class::get()->filter(['OrderID' => $order->ID, 'Status' => 'Draft'])->exclude('IssueProblem', [null, ''])->first();
            if ($draft) {
                return _t(self::class . '.HELD', 'A draft that could not be issued: {problem}', ['problem' => $draft->IssueProblem]);
            }
        }

        return null;
    }
}
