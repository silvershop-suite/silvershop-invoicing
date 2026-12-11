<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBField;

/**
 * An immutable credit memo: the refund counterpart of a {@link ShopInvoice}. A numbered document for what is taken off an
 * invoice: all of it, some of its products, or an amount. Never changed once issued.
 *
 * @property string $Number
 * @property float  $Total
 * @property ?string $Reason
 * @property ?string $PaymentStatus
 * @property float  $ToCredit
 * @property ?string $OriginalInvoiceNumber
 * @property ?string $OriginalInvoiceDate
 * @property ?string $IssueProblem
 * @property bool   $SmallBusiness
 * @property int    $OrderID
 * @property int    $PaymentID
 * @property int    $InvoiceID
 * @method   Order       Order()
 * @method   Payment     Payment()
 * @method   ShopInvoice Invoice()
 * @method   \SilverStripe\ORM\HasManyList<ShopCreditMemoLine> Lines()
 */
class ShopCreditMemo extends DataObject
{
    use NumberedImmutableDocument {
        prepareToIssue as private prepareLines;
    }

    private static string $table_name = 'SilverShop_CreditMemo';

    private static array $db = [
        'Status' => "Enum('Draft,Issued','Issued')",
        'Number' => 'Varchar(30)',
        'Issued' => 'Datetime',
        'Total' => ShopCurrency::class,
        'Currency' => 'Varchar(3)',
        'Reason' => 'Text',
        'CustomerNote' => 'Text',
        'EmailSent' => 'Datetime',
        'Locale' => 'Varchar(10)', // locale the document was issued/rendered in (frozen with its lines)
        // Whether the money was returned when it was issued, see DocumentPayment. NULL for a memo from before 1.3.
        'PaymentStatus' => 'Varchar(20)',
        // Only for a draft that was made for a refund: what its lines have to add up to.
        'ToCredit' => ShopCurrency::class,
        // For an order that was invoiced outside this module: the invoice this memo corrects (article 219 of Directive
        // 2006/112/EC). Without it, such a memo stays a draft.
        'OriginalInvoiceNumber' => 'Varchar(30)',
        'OriginalInvoiceDate' => 'Date',
        // Why a draft that should have issued itself (at a refund) is still a draft, see DocumentValidator.
        'IssueProblem' => 'Text',
        // Issued under the small business scheme: no VAT on it.
        'SmallBusiness' => 'Boolean',
    ];

    // A refund that isn't clear gives a draft, see CreditMemoService. Code that makes a memo itself issues it.
    private static array $defaults = ['Status' => 'Issued'];

    private static array $has_one = [
        'Order' => Order::class,
        'Payment' => Payment::class,
        'Invoice' => ShopInvoice::class,
    ];

    private static array $has_many = [
        'Lines' => ShopCreditMemoLine::class,
        'Comments' => ShopDocumentComment::class . '.Document',
    ];

    private static array $belongs_to = [
        'Frozen' => FrozenDocument::class . '.Document',
    ];

    private static array $cascade_deletes = ['Lines', 'Frozen'];

    private static string $default_sort = '"Number" ASC';

    private static array $summary_fields = [
        'Number' => 'Credit Memo',
        'Status' => 'Status',
        'Issued.Nice' => 'Issued',
        'Order.Reference' => 'Order',
        'Order.Name' => 'Customer',
        'Total.Nice' => 'Total',
        'EmailSent.Nice' => 'Emailed',
    ];

    private static array $searchable_fields = ['Number', 'Order.Reference', 'Order.LatestEmail'];

    public function summaryFields(): array
    {
        return [
            'Number' => _t(self::class . '.col_Number', 'Credit Memo'),
            'Status' => _t(self::class . '.col_Status', 'Status'),
            'Issued.Nice' => _t(self::class . '.col_Issued', 'Issued'),
            'Order.Reference' => _t(self::class . '.col_Order', 'Order'),
            'Order.Name' => _t(self::class . '.col_Customer', 'Customer'),
            'Total.Nice' => _t(self::class . '.col_Total', 'Total'),
            'EmailSent.Nice' => _t(self::class . '.col_Emailed', 'Emailed'),
        ];
    }

    private static string $number_prefix = 'CM-';

    private static string $document_url_segment = 'creditmemo';

    public function forTemplate(): string
    {
        return $this->renderInDocumentLocale('SilverShop/Invoicing/CreditMemo');
    }

    /**
     * Not empty in the CMS: a refund makes it, or a button on the invoice.
     */
    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }

    protected function currentState(): DocumentPayment
    {
        return DocumentPayment::ofCreditMemo($this);
    }

    protected function recordPayment(): void
    {
        $this->PaymentStatus = $this->currentState()->status;
    }

    protected function payBy(): ?string
    {
        return null;
    }

    /**
     * Whether the lines are the total. Not on a memo of version 1.2 for a partial refund: that has all lines of the order.
     */
    public function addsUp(): bool
    {
        return Amount::cents(self::sumOf($this->Lines()->toArray())) === Amount::cents($this->Total);
    }

    /**
     * Whether it says which products are credited. One for an amount doesn't.
     */
    public function isByProduct(): bool
    {
        return $this->addsUp() && !$this->Lines()->filter(['Kind' => 'Item', 'InvoiceLineID' => 0, 'OrderItemID' => 0])->exists();
    }

    /**
     * What this draft can have: what isn't on the issued credit memos of the invoice.
     */
    public function openLines(): ?OpenLines
    {
        $invoice = $this->Invoice();

        return $invoice->exists() ? OpenLines::toCredit($invoice) : null;
    }

    protected function hasVatSummary(): bool
    {
        $invoice = $this->Invoice();

        $order = $this->Order();

        return $invoice->exists()
            ? $invoice->Lines()->filter('Kind', 'Tax')->exists()
            : !$order->exists() || !$order->ReverseCharge || DocumentVat::hasReversedCategory($this->Lines());
    }

    /**
     * Whether it says which invoice made outside this module it corrects.
     */
    public function hasOriginalInvoice(): bool
    {
        return trim((string) $this->OriginalInvoiceNumber) !== '' && (string) $this->OriginalInvoiceDate !== '';
    }

    /**
     * The number of the invoice it corrects: of this module, or made elsewhere.
     */
    public function OriginalNumber(): string
    {
        $invoice = $this->Invoice();

        return $invoice->exists() ? (string) $invoice->Number : trim((string) $this->OriginalInvoiceNumber);
    }

    /**
     * The date of that invoice (article 219; the UK and Singapore ask for it too).
     */
    public function OriginalDate(): ?DBField
    {
        $invoice = $this->Invoice();
        $date = $invoice->exists() ? (string) $invoice->Issued : (string) $this->OriginalInvoiceDate;

        return $date !== '' ? DBField::create_field('Date', date('Y-m-d', strtotime($date))) : null;
    }

    protected function withExactVat(array $vatLines, float $total): array
    {
        $invoice = $this->Invoice();
        $isLast = $invoice->exists()
            && Amount::cents($total) === Amount::cents(OrderBalance::ofInvoice($invoice)->left($invoice));

        return $isLast ? CreditMemoService::withVatThatIsLeft($invoice, $vatLines) : $vatLines;
    }

    /**
     * An invoice is checked against its order here. A draft of a memo is checked by prepareToIssue().
     */
    protected function checkTotal(): void
    {
    }

    protected function prepareToIssue(): void
    {
        $this->prepareLines();

        $total = Amount::round($this->Total);
        $invoice = $this->Invoice();
        if ($invoice->exists()) {
            $left = OrderBalance::ofInvoice($invoice)->left($invoice);
            if (Amount::cents($total) > Amount::cents($left)) {
                throw ValidationException::create(_t(
                    'SilverShop\\Invoicing\\Document.MEMO_TOO_MUCH',
                    'This credit memo is {total}, but only {left} is left of invoice {number}.',
                    ['total' => Amount::nice($total), 'left' => Amount::nice($left), 'number' => $invoice->Number]
                ));
            }
            $rate = CreditByAmount::ofInvoice($invoice)->rateWithTooMuch($this->Lines()->toArray(), $total);
            if ($rate) {
                throw ValidationException::create(_t(
                    'SilverShop\\Invoicing\\Document.RATE_TOO_MUCH',
                    'There is more on this credit memo with {rate} than is left of that on invoice {number}.',
                    ['rate' => $rate, 'number' => $invoice->Number]
                ));
            }
        }
        if ((float) $this->ToCredit > 0 && Amount::cents($this->ToCredit) !== Amount::cents($total)) {
            throw ValidationException::create(_t(
                'SilverShop\\Invoicing\\Document.NOT_THE_REFUND',
                'The lines add up to {total}, but {refund} was refunded.',
                ['total' => Amount::nice($total), 'refund' => Amount::nice((float) $this->ToCredit)]
            ));
        }

        $this->findRefund();
    }

    /**
     * Staff can return the money first and make the credit memo afterwards.
     */
    private function findRefund(): void
    {
        $order = $this->Order();
        if ($this->PaymentID || !$order->exists()) {
            return;
        }
        // Not a refund of something that was never invoiced, such as a double payment.
        $balance = new OrderBalance($order);
        if (Amount::cents($balance->invoiced() - $balance->paid()) < Amount::cents($this->Total)) {
            return;
        }
        foreach ($order->Payments()->filter('Status', 'Refunded') as $payment) {
            if (
                Amount::cents($payment->getAmount()) === Amount::cents($this->Total)
                && CreditMemoService::isReturned($payment)
                && !self::get()->filter('PaymentID', $payment->ID)->exists()
            ) {
                $this->PaymentID = $payment->ID;

                return;
            }
        }
    }

    /**
     * For staff, above a draft.
     */
    public function draftHint(): string
    {
        $invoice = $this->Invoice();
        $hint = (float) $this->ToCredit > 0
            ? _t(
                self::class . '.HINT_REFUND',
                'The customer got {amount} back. It is not known for which products that was, so please check this credit memo '
                . 'and issue it. The lines have to add up to {amount}.',
                ['amount' => Amount::nice((float) $this->ToCredit)]
            )
            : _t(
                self::class . '.HINT_PRODUCTS',
                'Lower the quantities to what the customer returns, delete the lines that stay, and issue this credit memo. The '
                . 'discount, the VAT and the total are calculated again after each change. You can return the money before or '
                . 'after that.'
            );

        return (float) $this->ToCredit > 0 && $invoice->exists() && !$this->isByProduct()
            ? $hint . ' ' . _t(
                self::class . '.HINT_SPLIT',
                'An amount is divided over the VAT rates in proportion to invoice {number}. You can change that in the lines. To '
                . 'name the products instead, delete this draft, open invoice {number} and press Credit a part.',
                ['number' => $invoice->Number]
            )
            : $hint;
    }

    /**
     * For the list of credit memos in the CMS, as long as there are drafts for a refund.
     */
    public static function notice(): ?LiteralField
    {
        $count = self::get()->filter(['Status' => 'Draft', 'PaymentID:GreaterThan' => 0])->count();

        return $count ? LiteralField::create('CreditMemosToIssueNotice', sprintf(
            '<p class="message warning">%s</p>',
            Convert::raw2xml(_t(
                self::class . '.NOTICE',
                'Refunds that wait for you to check and issue the credit memo: {count}. They are in this list as Draft.',
                ['count' => $count]
            ))
        )) : null;
    }
}
