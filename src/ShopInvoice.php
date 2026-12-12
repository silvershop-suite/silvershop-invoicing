<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * An immutable financial document issued against an order: a numbered snapshot of the order's items
 * and adjustments (discount / tax / shipping) at the moment of capture. Never changed once issued.
 *
 * @property string $Number
 * @property ?string $Issued
 * @property float  $Total
 * @property ?string $Currency
 * @property ?string $PaymentStatus
 * @property float  $AmountPaid
 * @property float  $AmountDue
 * @property ?string $PayBy
 * @property ?string $SupplyDate
 * @property ?string $SupplyDateType
 * @property ?string $IssueProblem
 * @property bool   $SmallBusiness
 * @method   Order   Order()
 * @method   Payment Payment()
 * @method   \SilverStripe\ORM\HasManyList<ShopInvoiceLine> Lines()
 * @property int    $OrderID
 * @property int    $PaymentID
 */
class ShopInvoice extends DataObject
{
    use NumberedImmutableDocument;

    private static string $table_name = 'SilverShop_Invoice';

    private static array $db = [
        'Status' => "Enum('Draft,Issued','Issued')",
        'Number' => 'Varchar(30)',
        'Issued' => 'Datetime',
        'Total' => ShopCurrency::class,
        'Currency' => 'Varchar(3)',
        'CustomerNote' => 'Text',
        'EmailSent' => 'Datetime',
        'Locale' => 'Varchar(10)', // locale the document was issued/rendered in (frozen with its lines)
        // What was paid when it was issued, see DocumentPayment. NULL for an invoice from before 1.3.
        'PaymentStatus' => 'Varchar(20)',
        'AmountPaid' => ShopCurrency::class,
        'AmountDue' => ShopCurrency::class,
        'PayBy' => 'Date',
        // The date of the supply (dispatch), or of the payment when that came first. Printed when it isn't the date of issue
        // (article 226(7) of Directive 2006/112/EC). NULL on an invoice from before 1.4.
        'SupplyDate' => 'Date',
        'SupplyDateType' => "Enum('delivery,payment','delivery')",
        // Why a draft that should have issued itself (at a payment) is still a draft, see DocumentValidator.
        'IssueProblem' => 'Text',
        // Issued under the small business scheme: no VAT on it.
        'SmallBusiness' => 'Boolean',
    ];

    // New invoices start as an editable draft (CMS "Create invoice"); the auto/service paths set Issued.
    private static array $defaults = ['Status' => 'Draft'];

    private static array $has_one = [
        'Order' => Order::class,
        'Payment' => Payment::class,
    ];

    private static array $has_many = [
        'Lines' => ShopInvoiceLine::class,
        'Comments' => ShopDocumentComment::class . '.Document',
    ];

    private static array $belongs_to = [
        'Frozen' => FrozenDocument::class . '.Document',
    ];

    private static array $cascade_deletes = ['Lines', 'Frozen'];

    private static string $default_sort = '"Number" ASC';

    private static array $summary_fields = [
        'Number' => 'Invoice',
        'Status' => 'Status',
        'Issued.Nice' => 'Issued',
        'Order.Reference' => 'Order',
        'Order.Name' => 'Customer',
        'Total.Nice' => 'Total',
        'PaymentNow' => 'Payment',
        'EmailSent.Nice' => 'Emailed',
    ];

    private static array $searchable_fields = ['Number', 'Order.Reference', 'Order.LatestEmail'];

    public function summaryFields(): array
    {
        return [
            'Number' => _t(self::class . '.col_Number', 'Invoice'),
            'Status' => _t(self::class . '.col_Status', 'Status'),
            'Issued.Nice' => _t(self::class . '.col_Issued', 'Issued'),
            'Order.Reference' => _t(self::class . '.col_Order', 'Order'),
            'Order.Name' => _t(self::class . '.col_Customer', 'Customer'),
            'Total.Nice' => _t(self::class . '.col_Total', 'Total'),
            'PaymentNow' => _t(self::class . '.col_Payment', 'Payment'),
            'EmailSent.Nice' => _t(self::class . '.col_Emailed', 'Emailed'),
        ];
    }

    /**
     * Prefix for generated invoice numbers, e.g. INV-00001.
     */
    private static string $number_prefix = 'INV-';

    private static string $document_url_segment = 'invoice';

    /**
     * Automatically issue a full invoice when a payment is captured. Set false for manual / partial
     * invoicing (issue invoices yourself via InvoiceService::invoiceForItems()).
     */
    private static bool $auto_invoice_on_capture = true;

    protected function onAfterWrite(): void
    {
        parent::onAfterWrite();

        // First save of a CMS-created draft: snapshot the order's still-to-invoice lines into it.
        if ($this->skipLineSnapshot || $this->isIssued() || !$this->OrderID || $this->Lines()->exists()) {
            return;
        }

        $order = $this->Order();
        if (!$order || !$order->exists()) {
            return;
        }

        // Carry the order currency + resolved locale onto the draft (raw update — avoids re-entering
        // onAfterWrite). The locale freezes the language its snapshotted lines are written in.
        $this->Currency = $this->Currency ?: $order->Currency();
        $this->Locale = $this->Locale ?: self::resolveDocumentLocale($order);
        $lines = self::withLocale(
            (string) $this->Locale,
            fn (): array => OpenLines::toInvoice($order, null, true, $this)->take(withVat: $this->hasVatSummary())
        );
        $this->writeLines($lines);
        $this->Total = self::sumOf($lines);
        DB::prepared_query(
            'UPDATE "SilverShop_Invoice" SET "Currency" = ?, "Locale" = ?, "Total" = ? WHERE "ID" = ?',
            [(string) $this->Currency, (string) $this->Locale, $this->Total, $this->ID]
        );
    }

    /**
     * What this draft can have: what isn't on the other invoices of the order, also not on their drafts.
     */
    public function openLines(): ?OpenLines
    {
        $order = $this->Order();

        return $order->exists() ? OpenLines::toInvoice($order, null, true, $this) : null;
    }

    /**
     * Not when the customer has to pay the VAT (silvershop-suite/vat-compliance). With VAT categories each line says it, so
     * the lines with VAT have their summary, also on an order with reverse charge.
     */
    protected function hasVatSummary(): bool
    {
        $order = $this->Order();

        return !$order->exists() || !$order->ReverseCharge || DocumentVat::hasReversedCategory($this->Lines());
    }

    /**
     * The date of the supply, for an invoice that is issued now: when the order was sent, else when it was paid. Staff can
     * fill it in on a draft.
     */
    protected function recordIssue(): void
    {
        if ($this->SupplyDate) {
            return;
        }
        [$date, $type] = $this->expectedSupplyDate() ?? [null, null];
        if ($date) {
            $this->SupplyDate = $date;
            $this->SupplyDateType = $type;
        }
    }

    /**
     * The date of supply the invoice gets when it is issued now, and what it is: [Y-m-d, 'delivery' or 'payment']. Null when the
     * order is neither sent nor paid.
     *
     * @return ?array{string, string}
     */
    public function expectedSupplyDate(): ?array
    {
        $order = $this->Order();
        if (!$order->exists()) {
            return null;
        }
        if ($order->Dispatched) {
            return [date('Y-m-d', strtotime((string) $order->Dispatched)), 'delivery'];
        }
        $paid = $order->Paid ?: null;
        if (!$paid) {
            $payment = $this->Payment()->exists() && $this->Payment()->Status === 'Captured'
                ? $this->Payment()
                : $order->Payments()->filter('Status', 'Captured')->sort('Created')->first();
            $paid = $payment ? ((string) $payment->LastEdited ?: (string) $payment->Created) : null;
        }

        return $paid ? [date('Y-m-d', strtotime((string) $paid)), 'payment'] : null;
    }

    /**
     * Whether the invoice prints the date of supply: when it isn't the date of issue, or always when the country profile says so
     * (`supply_date: always`, Germany and Austria).
     */
    public function ShowSupplyDate(): bool
    {
        if (!$this->SupplyDate) {
            return false;
        }
        if (CountryProfile::current()->showsSupplyDateAlways()) {
            return true;
        }
        $issued = (string) ($this->Issued ?: DBDatetime::now()->getValue());

        return date('Y-m-d', strtotime((string) $this->SupplyDate)) !== date('Y-m-d', strtotime($issued));
    }

    public function SupplyDateLabel(): string
    {
        return $this->SupplyDateType === 'payment'
            ? _t('SilverShop\\Invoicing\\Document.PAYMENT_DATE', 'Date of payment')
            : _t('SilverShop\\Invoicing\\Document.SUPPLY_DATE', 'Date of supply');
    }

    /**
     * The rule for everything that makes an invoice: all invoices of an order, minus its credit memos, are never more than the
     * order. A shop owes the VAT on what it invoices, also when that was a mistake.
     */
    protected function checkTotal(): void
    {
        $order = $this->Order();
        if (!$order->exists()) {
            return;
        }

        $total = Amount::round($this->Total);
        $room = max(0.0, (new OrderBalance(OrderLock::fresh($order)))->room());
        if (Amount::cents($total) > Amount::cents($room)) {
            throw ValidationException::create(_t(
                'SilverShop\\Invoicing\\Document.TOO_MUCH',
                'This invoice is {total}, but only {left} of the order is not invoiced yet. Lower the quantities or delete the '
                . 'draft. If something was taken off the order after it was invoiced, make a credit memo for that first.',
                ['total' => Amount::nice($total), 'left' => Amount::nice($room)]
            ));
        }
        if ($total < 0) {
            throw ValidationException::create(_t(
                'SilverShop\\Invoicing\\Document.BELOW_ZERO',
                'An invoice can\'t be below zero. Make a credit memo for what the customer gets back.'
            ));
        }
    }

    /**
     * Render the invoice through the theme cascade so a project can override
     * templates/SilverShop/Invoicing/Invoice.ss in app/ or its theme. Once issued: the page as it was then.
     */
    public function forTemplate(): string
    {
        return $this->renderInDocumentLocale('SilverShop/Invoicing/Invoice');
    }

    protected function currentState(): DocumentPayment
    {
        return DocumentPayment::ofInvoice($this);
    }

    protected function recordPayment(): void
    {
        $payment = $this->currentState();
        $this->PaymentStatus = $payment->status;
        $this->AmountPaid = $payment->paid;
        $this->AmountDue = $payment->due;
        $this->PayBy = $payment->due > 0 ? $this->payBy() : null;
    }

    /**
     * The last day to pay (Y-m-d): as it was recorded, or for a draft with the shop's term from today.
     */
    protected function payBy(): ?string
    {
        if ($this->Number) {
            return $this->getField('PayBy') ?: null;
        }

        $days = (int) SiteConfig::current_site_config()->InvoicePaymentDays;

        return $days > 0
            ? date('Y-m-d', strtotime('+' . $days . ' days', strtotime((string) ($this->Issued ?: DBDatetime::now()->getValue()))))
            : null;
    }

    /**
     * An issued invoice of which something is left can be cancelled (via a reversing credit memo).
     */
    public function canBeCancelled(): bool
    {
        return $this->isIssued() && !OrderBalance::ofInvoice($this)->isCancelled($this);
    }

    /**
     * cms-actions handler for the "Cancel invoice" button: issues a reversing credit memo.
     */
    public function doCancelInvoice($data = null, $form = null, $controller = null): string
    {
        $memo = CreditMemoService::creditMemoForInvoice($this);
        if (!$memo) {
            return _t(self::class . '.CANCEL_FAIL', 'This invoice cannot be cancelled (already credited, or not issued).');
        }

        return _t(self::class . '.CANCEL_OK', 'Issued credit memo {number} cancelling this invoice.', ['number' => $memo->Number]);
    }

    /**
     * cms-actions handler for the "Credit a part" button: a draft with everything that is left of the invoice. Staff lower the
     * quantities and delete what the customer keeps.
     */
    public function doCreditPart($data = null, $form = null, $controller = null): string
    {
        $memo = CreditMemoService::draftForInvoice($this);

        return $memo
            ? _t(
                self::class . '.CREDIT_PART_OK',
                'There is a draft under Credit memos of this order. Change it there to what the customer returns, and issue it.'
            )
            : _t(self::class . '.CANCEL_FAIL', 'This invoice cannot be cancelled (already credited, or not issued).');
    }
}
