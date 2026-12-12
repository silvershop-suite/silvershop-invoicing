<?php

namespace SilverShop\Invoicing;

use LeKoala\CmsActions\CustomAction;
use LeKoala\CmsActions\CustomLink;
use Psr\Log\LoggerInterface;
use SilverShop\Invoicing\Check\DocumentCheck;
use SilverShop\Invoicing\Check\DocumentValidator;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\Order;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Control\Director;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddExistingAutocompleter;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldDeleteAction;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\ReadonlyField;
use SilverStripe\Model\ArrayData;
use SilverStripe\Model\List\ArrayList;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDate;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\i18n\i18n;
use SilverStripe\Security\Member;
use SilverStripe\Security\Permission;
use SilverStripe\Security\Security;
use SilverStripe\SiteConfig\SiteConfig;
use SilverStripe\View\SSViewer;
use Throwable;

/**
 * Shared behaviour for immutable, sequentially-numbered financial documents (invoice, credit memo):
 * assigns a `Number` (prefixed via the class's `number_prefix` config) and `Issued` date on create,
 * and blocks any change or deletion afterwards. The using class must declare `Number` + `Issued` in
 * `$db` and a `number_prefix` config.
 */
trait NumberedImmutableDocument
{
    /**
     * Numbering scheme: 'year' → per-year series that resets each year (e.g. INV-2026-00001);
     * 'continuous' → one ever-increasing series (e.g. INV-00001). Padding is the minimum digit
     * width; start is the first number in each series.
     */
    private static string $number_series = 'year';

    private static int $number_padding = 5;

    private static int $number_start = 1;

    /**
     * Since 1.5. The month in which the year of a 'year' series starts: 1 for the calendar year, 4 for April to March. Null takes
     * the country profile's `number_year_start_month`. A fiscal year is named after the year it starts in.
     */
    private static ?int $number_year_start_month = null;

    /**
     * Since 1.5. Your own form of the number, with {prefix}, {year} (the year of the series), {fy} (2026, or 2026-27 for a
     * fiscal year) and {number} (with its padding), e.g. '{prefix}{number}/{year}'. The series starts again when what is around
     * {number} changes. Empty: '{prefix}{year}-{number}' for a 'year' series and '{prefix}{number}' for a 'continuous' one, as
     * before. A number that exists already is never given again: the series goes on to the next one.
     */
    private static string $number_pattern = '';

    /**
     * Fields allowed to change after a document is issued. The financial content stays frozen; these
     * are status flags only (e.g. the "emailed to customer" timestamp).
     */
    private static array $mutable_fields = ['EmailSent'];

    /**
     * Set by code that makes its own lines, such as the services. A draft that is made in the CMS has no lines yet, so it gets
     * what is left to invoice when it is saved for the first time.
     */
    public bool $skipLineSnapshot = false;

    /**
     * While the page is made that will be recorded, forTemplate() has to make it instead of reading it.
     */
    private bool $isRecording = false;

    protected function onBeforeWrite(): void
    {
        // Assign the gap-free number + issue date only when the document becomes Issued — never for a
        // draft, so a draft consumes no number and can be discarded without leaving a gap in the series.
        if ($this->isIssued() && !$this->Number) {
            if (!$this->Issued) {
                $this->Issued = DBDatetime::now()->getValue();
            }
            $this->recordIssue();
            // Before the number, so that an error in it doesn't use one up.
            $this->checkTotal();
            if (!$this->PaymentStatus) {
                $this->recordPayment();
            }
            $this->Number = $this->generateNumber();
        }

        // Freeze the document once issued (drafts stay fully editable). The issue transition is allowed.
        $wasAlreadyIssued = $this->isInDB() && $this->isIssued() && !$this->isChanged('Status');
        if ($wasAlreadyIssued && $this->hasImmutableChanges()) {
            throw new ValidationException(static::class . ' records are immutable once issued.');
        }

        parent::onBeforeWrite();
    }

    /**
     * What a document records when it is issued, besides its number and payment: the date of supply of an invoice.
     */
    protected function recordIssue(): void
    {
    }

    /**
     * A finalised document (numbered, frozen). Drafts are editable and unnumbered until issued.
     */
    public function isIssued(): bool
    {
        return $this->Status === 'Issued';
    }

    /**
     * Whether a "Cancel" action applies. Default false; {@link ShopInvoice} overrides it (an issued
     * invoice that hasn't already been credited).
     */
    public function canBeCancelled(): bool
    {
        return false;
    }

    /**
     * A new document with these lines. It starts as a draft, also when it is issued right away: a problem with a line then
     * doesn't use up a number, and the total is always that of the lines.
     *
     * @param array<string, mixed> $fields
     * @param list<ShopInvoiceLine|ShopCreditMemoLine> $lines not saved yet
     */
    public static function make(array $fields, array $lines, Order $order, ?Payment $payment, bool $issue): static
    {
        $document = static::create();
        $document->skipLineSnapshot = true;
        $profile = ['SmallBusiness' => CountryProfile::current()->isSmallBusiness()];
        foreach (['Status' => 'Draft', 'PaymentID' => (int) $payment?->ID] + $fields + $profile as $field => $value) {
            $document->$field = $value;
        }
        $total = self::sumOf($lines);
        $document->Total = $total;
        // Extension point: adjust the document from its order/payment before it is written & frozen.
        $document->extend('updateDocumentFromOrder', $order, $payment);
        if (Amount::cents($document->Total) !== Amount::cents($total)) {
            $lines = self::withDifference($lines, (float) $document->Total - $total);
        }
        $document->Status = 'Draft';
        $document->write();
        $document->writeLines($lines);

        if ($issue && $document->holdIfNotRight()) {
            $issue = false;
        }
        if ($issue) {
            $document->Status = 'Issued';
            $document->write();
        }

        return $document;
    }

    /**
     * The checks before issuing, see {@link DocumentValidator}.
     */
    public function checkBeforeIssue(): DocumentCheck
    {
        return Injector::inst()->get(DocumentValidator::class)->check($this);
    }

    /**
     * For a document that issues itself (a payment, a refund, a dispatch): when the checks find an error, it stays a draft with
     * the reason, the log says so, and it is in Reports → Invoices to check. Never an exception: that would stop a payment.
     *
     * @return bool whether it is held
     */
    public function holdIfNotRight(): bool
    {
        try {
            $check = $this->checkBeforeIssue();
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error('Invoicing: the checks before issuing failed', ['exception' => $e]);

            return false;
        }
        if ($check->isOk()) {
            if ($this->IssueProblem) {
                $this->setIssueProblem('');
            }

            return false;
        }

        $this->setIssueProblem($check->message());
        Injector::inst()->get(LoggerInterface::class)->warning(sprintf(
            'Invoicing, order %d: %s %d stays a draft: %s',
            $this->OrderID,
            static::class,
            $this->ID,
            $check->message()
        ));

        return true;
    }

    /**
     * Without writing the document: that would snapshot or recalculate it.
     */
    private function setIssueProblem(string $problem): void
    {
        $this->setField('IssueProblem', $problem === '' ? null : $problem);
        DB::prepared_query(
            sprintf('UPDATE "%s" SET "IssueProblem" = ? WHERE "ID" = ?', static::getSchema()->tableName(static::class)),
            [$problem === '' ? null : $problem, $this->ID]
        );
    }

    /**
     * Finalise a draft: assign the gap-free number + issue date and freeze it. No-op if already issued.
     *
     * @throws ValidationException when the amounts aren't right, with a message for staff. It stays a draft then.
     */
    public function issue(): void
    {
        if ($this->isIssued()) {
            return;
        }

        $this->finalise();
        $this->afterIssue();
    }

    /**
     * Without afterIssue(), for code that has a transaction.
     *
     * @throws ValidationException
     */
    public function finalise(): void
    {
        try {
            OrderLock::run((int) $this->OrderID, function (): void {
                if ($this->isInDB() && static::get()->filter(['ID' => $this->ID, 'Status' => 'Issued'])->exists()) {
                    throw ValidationException::create(
                        _t('SilverShop\\Invoicing\\Document.ALREADY_ISSUED', 'This document is already issued.')
                    );
                }
                $this->prepareToIssue();
                $this->Status = 'Issued';
                $this->write();
            });
        } catch (Throwable $e) {
            foreach (['Status' => 'Draft', 'Number' => null, 'Issued' => null, 'PaymentStatus' => null] as $field => $value) {
                $this->setField($field, $value);
            }
            throw $e;
        }
    }

    /**
     * What doesn't have to be in the transaction that issues it.
     */
    public function afterIssue(): void
    {
        // Reference this document from its ledger posting entry (no-op without silvershop-suite/ledger).
        LedgerDocumentLink::linkDocument($this);
        $this->freezeWhenIssued();

        // Since 1.6. For a module that records or sends something for an issued document (silvershop-suite/e-invoice,
        // silvershop-suite/peppol). This may be in the middle of a payment: a problem is logged, never thrown.
        try {
            $this->extend('onAfterIssue');
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, %s: an extension failed after issuing', $this->Number),
                ['exception' => $e]
            );
        }
    }

    /**
     * Staff can change the lines until it is issued, and the order can have changed since the draft was made.
     */
    protected function prepareToIssue(): void
    {
        $this->recalculate();
        if (!$this->Lines()->exists()) {
            throw ValidationException::create(_t(
                'SilverShop\\Invoicing\\Document.NO_LINES',
                'There is nothing on this document. Delete the draft.'
            ));
        }
        $check = $this->checkBeforeIssue();
        if (!$check->isOk()) {
            throw ValidationException::create($check->message());
        }
        $this->setField('IssueProblem', null);
    }

    /**
     * For a draft: what follows from its products and costs. That is the discount, VAT that is a line of its own, the VAT
     * summary and the total.
     *
     * @param bool $withOtherLines false for only the total
     */
    public function recalculate(bool $withOtherLines = true): void
    {
        if ($this->isIssued()) {
            return;
        }

        $lines = $this->Lines()->exclude('Kind', 'Tax')->toArray();
        if ($withOtherLines) {
            $quantities = [];
            $costs = [];
            foreach ($lines as $line) {
                if ($line->Kind === 'Item') {
                    $quantities[$line->openKey()] = $line->exactQuantity();
                } else {
                    $costs[] = $line->openKey();
                }
            }
            $following = array_filter(array_keys($quantities)) || array_filter($costs)
                ? $this->openLines()?->followingAmounts($quantities, $costs) ?? []
                : [];
            $changed = [];
            foreach ($lines as $line) {
                $amount = $following[$line->openKey()] ?? null;
                if ($amount !== null && Amount::cents($line->Amount) !== Amount::cents($amount)) {
                    $line->Amount = $amount;
                    $changed[] = $line;
                }
            }
            $this->writeLines($changed, false);
            $this->updateVatSummary($lines);
        }

        $total = self::sumOf($lines);
        if (Amount::cents($this->Total) !== Amount::cents($total)) {
            // Staff can delete the last line: that isn't a new draft that needs its lines.
            $this->skipLineSnapshot = true;
            $this->Total = $total;
            $this->write();
        }
    }

    private function updateVatSummary(array $lines): void
    {
        $old = $this->Lines()->filter('Kind', 'Tax')->sort(['TaxRate' => 'ASC', 'ID' => 'ASC'])->toArray();
        $lineClass = $this->Lines()->dataClass();
        $new = $this->hasVatSummary()
            ? self::withLocale((string) $this->Locale, static fn (): array => DocumentLineSnapshotter::taxLines($lines, $lineClass))
            : [];
        $new = $this->withExactVat($new, self::sumOf($lines));
        $amounts = static fn (array $each): array => array_map(
            static fn ($line): array => [round((float) $line->TaxRate, 4), Amount::cents($line->Amount)],
            $each
        );
        if ($amounts($old) === $amounts($new)) {
            return;
        }

        foreach ($old as $line) {
            DB::prepared_query(
                sprintf('DELETE FROM "%s" WHERE "ID" = ?', static::getSchema()->tableName($lineClass)),
                [$line->ID]
            );
        }
        $this->writeLines($new, true, (int) $this->Lines()->max('Sort'));
    }

    /**
     * @param list<ShopInvoiceLine|ShopCreditMemoLine> $vatLines
     * @return list<ShopInvoiceLine|ShopCreditMemoLine>
     */
    protected function withExactVat(array $vatLines, float $total): array
    {
        return $vatLines;
    }

    /**
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     */
    protected function writeLines(array $lines, bool $areNew = true, int $sort = 0): void
    {
        $parent = $this instanceof ShopInvoice ? 'InvoiceID' : 'CreditMemoID';
        foreach ($areNew ? $lines : [] as $line) {
            $line->$parent = $this->ID;
            $line->Sort = ++$sort;
        }
        if ($areNew) {
            DocumentVat::withUnitNet($lines, $this->isReverseCharged());
        }
        $this->Lines()->dataClass()::writeAll($lines);
    }

    /**
     * Without the VAT summary, which is in the prices.
     *
     * @param array<ShopInvoiceLine|ShopCreditMemoLine> $lines
     */
    public static function sumOf(array $lines): float
    {
        $sum = 0.0;
        foreach ($lines as $line) {
            $sum += $line->Kind === 'Tax' ? 0.0 : (float) $line->Amount;
        }

        return Amount::round($sum);
    }

    /**
     * For a module that changes the total: the lines still add up to it.
     */
    private static function withDifference(array $lines, float $difference): array
    {
        $lineClass = static::singleton()->Lines()->dataClass();
        $others = array_values(array_filter($lines, static fn ($line): bool => $line->Kind !== 'Tax'));
        $others[] = $lineClass::create([
            'Kind' => 'Modifier',
            'Title' => _t('SilverShop\\Invoicing\\Document.DIFFERENCE', 'Difference with the total'),
            'Quantity' => 1,
            'Amount' => Amount::round($difference),
        ]);

        return count($others) <= count($lines) ? [...$others, ...DocumentLineSnapshotter::taxLines($others, $lineClass)] : $others;
    }

    /**
     * Records what the document looks like at this moment, once. From then on everybody gets that. Issuing does this; for a
     * document from before version 1.3 it happens when it is opened, emailed or printed for the first time, or with
     * {@link FreezeDocumentsTask}. Null for a draft.
     */
    public function freeze(bool $whenIssued = false): ?FrozenDocument
    {
        if (!$this->isIssued() || !$this->isInDB()) {
            return null;
        }

        $frozen = FrozenDocument::of($this);
        if ($frozen) {
            return $frozen;
        }

        // As it is in the database, without what is only in this object.
        $document = static::get()->byID($this->ID) ?? $this;
        $document->isRecording = true;
        try {
            return FrozenDocument::record($document, (string) $document->forTemplate(), $whenIssued);
        } finally {
            $document->isRecording = false;
        }
    }

    /**
     * For the code that issues a document, after its lines are saved. Never throws, because the document itself is fine and
     * this may be in the middle of a payment: what fails here is tried again when somebody opens the document.
     */
    public function freezeWhenIssued(): void
    {
        try {
            $this->freeze(true);
        } catch (Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, %s: The page could not be made', $this->Number),
                ['exception' => $e]
            );
        }
    }

    /**
     * The page (HTML): as it was recorded for an issued document, as it would be now for a draft.
     */
    public function DocumentPage(): string
    {
        return $this->freeze()?->html() ?? (string) $this->forTemplate();
    }

    /**
     * The PDF: always the same file for an issued document. Use this one to send or show it.
     */
    public function PdfData(): string
    {
        return $this->freeze()?->pdf() ?? PdfRenderer::pdf((string) $this->forTemplate());
    }

    public function PdfFileName(): string
    {
        return trim((string) preg_replace('/[^A-Za-z0-9._-]+/', '-', (string) ($this->Number ?: 'draft')), '-.') . '.pdf';
    }

    /**
     * Whether it was issued before version 1.3. Such a document keeps what it printed then: always "Paid" or "Refunded", and
     * the same font.
     */
    public function IsFromBefore13(): bool
    {
        return $this->isIssued() && !$this->PaymentStatus;
    }

    /**
     * What the document says about its payment, for the templates:
     * Label, Paid, Due (amounts, empty when they are zero), PayBy (a date), Via (the payment method) and IsApproved.
     */
    public function PrintedPayment(): ArrayData
    {
        if ($this->IsFromBefore13()) {
            $isInvoice = $this instanceof ShopInvoice;
            $payment = new DocumentPayment($isInvoice ? DocumentPayment::PAID : DocumentPayment::REFUNDED);
        } elseif ($this->isIssued()) {
            $payment = new DocumentPayment((string) $this->PaymentStatus, (float) $this->AmountPaid, (float) $this->AmountDue);
        } else {
            $payment = $this->currentState();
        }
        $money = $this->Payment();
        $isSettled = $money->exists()
            && ($this->IsFromBefore13() || in_array($money->Status, ['Captured', 'Refunded'], true));

        return $this->paymentData($payment)->setField('Via', $isSettled ? (string) $money->Gateway : '');
    }

    /**
     * The same as it is now, to show next to the document.
     */
    public function CurrentPayment(): ArrayData
    {
        return $this->paymentData($this->currentState());
    }

    /**
     * CurrentPayment() in a few words: "Paid", or "€ 20.00 to pay by 9 Jan 2027".
     */
    public function PaymentNow(): string
    {
        $payment = $this->CurrentPayment();
        if (!$payment->Due) {
            return (string) $payment->Label;
        }

        $amount = ['amount' => strip_tags((string) $payment->Due->Nice())];

        // The term starts when it is issued.
        return $payment->PayBy && $this->isIssued()
            ? _t('SilverShop\\Invoicing\\Document.TO_PAY_BY', '{amount} to pay by {date}', $amount + [
                'date' => $payment->PayBy->Nice(),
            ])
            : _t('SilverShop\\Invoicing\\Document.TO_PAY_AMOUNT', '{amount} to pay', $amount);
    }

    private function paymentData(DocumentPayment $payment): ArrayData
    {
        $amount = static fn (float $value): ?DBField => $value > 0 ? DBField::create_field(ShopCurrency::class, $value) : null;
        $by = $payment->due > 0 ? $this->payBy() : null;

        return ArrayData::create([
            'Label' => $payment->label(),
            'Paid' => $amount($payment->paid),
            'Due' => $amount($payment->due),
            'PayBy' => $by ? DBField::create_field('Date', $by) : null,
            'IsApproved' => $payment->status === DocumentPayment::AUTHORISED,
        ]);
    }

    /**
     * The address of the PDF for the customer. With the key of the order, if it has one (silvershop-suite/order-confirmation),
     * a guest doesn't need to log in.
     */
    public function PdfLink(): string
    {
        $url = $this->DocumentURL();
        $order = $this->Order();
        $key = $order->exists() ? (string) $order->getField('GuestToken') : '';

        return $url === '' ? '' : $url . '/pdf' . ($key === '' ? '' : '?t=' . rawurlencode($key));
    }

    /**
     * True when a frozen (non-{@link $mutable_fields}) field has changed on an already-issued document.
     */
    protected function hasImmutableChanges(): bool
    {
        $allowed = array_merge((array) $this->config()->get('mutable_fields'), ['LastEdited']);
        $changed = array_keys($this->getChangedFields(true, DataObject::CHANGE_VALUE));

        return (bool) array_diff($changed, $allowed);
    }

    /**
     * Gap-free, concurrency-safe number: reserved atomically from a per-series counter
     * ({@link DocumentNumberSequence}) inside the document's write transaction.
     */
    protected function generateNumber(): string
    {
        $prefix = (string) $this->config()->get('number_prefix');
        $padding = max(1, (int) $this->config()->get('number_padding'));
        $start = max(1, (int) $this->config()->get('number_start'));
        $yearly = $this->config()->get('number_series') !== 'continuous';
        $pattern = trim((string) $this->config()->get('number_pattern'));

        $issued = (string) $this->Issued ?: DBDatetime::now()->getValue();
        [$year, $fiscalYear] = self::numberYear($issued, $this->numberYearStartMonth());
        $tokens = ['{prefix}' => $prefix, '{year}' => (string) $year, '{fy}' => $fiscalYear];

        // Without a pattern of its own the series is named as before 1.5, so a series that has numbers goes on.
        $seriesKey = $pattern === ''
            ? rtrim($prefix, '-') . ($yearly ? '-' . $year : '')
            : trim(strtr(str_replace('{number}', '', $pattern), $tokens), '-/ ');
        $pattern = $pattern !== '' ? $pattern : ($yearly ? '{prefix}{year}-{number}' : '{prefix}{number}');

        for ($tries = 0; $tries < 1000; $tries++) {
            $next = DocumentNumberSequence::reserve($seriesKey, $start);
            $number = strtr($pattern, $tokens + ['{number}' => str_pad((string) $next, $padding, '0', STR_PAD_LEFT)]);
            if (!static::get()->filter('Number', $number)->exists()) {
                return $number;
            }
        }

        throw ValidationException::create('There is no free number in the series ' . $seriesKey . '.');
    }

    /**
     * The month in which the year of the series starts: of this class, else of the country profile.
     */
    private function numberYearStartMonth(): int
    {
        $month = (int) $this->config()->get('number_year_start_month');

        return $month >= 1 && $month <= 12 ? $month : CountryProfile::current()->numberYearStartMonth();
    }

    /**
     * The year of the series for a date: the year in which its (fiscal) year starts, and its name ("2026", or "2026-27").
     *
     * @return array{int, string}
     */
    public static function numberYear(string $date, int $startMonth = 1): array
    {
        $time = strtotime($date) ?: time();
        $year = (int) date('Y', $time);
        if ($startMonth > 1 && (int) date('n', $time) < $startMonth) {
            $year--;
        }

        return [$year, $startMonth > 1 ? $year . '-' . substr((string) ($year + 1), -2) : (string) $year];
    }

    public function canEdit($member = null): bool
    {
        // Drafts are editable by staff; issued documents are frozen.
        return !$this->isIssued() && Permission::check('CMS_ACCESS', 'any', $member);
    }

    public function canDelete($member = null): bool
    {
        // Drafts can be discarded; issued documents are permanent (cancel via a credit memo instead).
        return !$this->isIssued() && Permission::check('CMS_ACCESS', 'any', $member);
    }

    public function canCreate($member = null, $context = []): bool
    {
        // Staff can create a draft (from an order); it is finalised via the Issue action.
        return Permission::check('CMS_ACCESS', 'any', $member);
    }

    /**
     * Staff (CMS access) or the customer who placed the order may view the document. This gates the
     * customer-facing PDF download in {@link ShopDocumentController}.
     */
    public function canView($member = null): bool
    {
        $member = $member ?: Security::getCurrentUser();

        if (Permission::check('CMS_ACCESS', 'any', $member)) {
            return true;
        }

        $order = $this->Order();

        // A draft isn't sent yet and can still change.
        return $this->isIssued() && $order && $order->exists() && $member && (int) $order->MemberID === (int) $member->ID;
    }

    /**
     * Human-readable title (used in CMS breadcrumbs, dropdowns, etc.) — the document number plus the
     * customer, instead of the default "#<id>".
     */
    public function getTitle(): string
    {
        $number = (string) $this->Number ?: 'Draft';
        $order = $this->Order();
        if ($order && $order->exists() && $order->Name) {
            return $number . ' — ' . $order->Name;
        }

        return $number;
    }

    /**
     * Template helpers: split the snapshot lines into product lines (the itemised table) and
     * adjustment lines (the totals block), with the item subtotal.
     */
    public function ItemLines()
    {
        return $this->Lines()->filter('Kind', 'Item');
    }

    /**
     * Whether the product lines have the texts of {@link DocumentLineText}. A document from before 1.3 doesn't, and keeps
     * the columns it was issued with.
     */
    public function HasLineTexts(): bool
    {
        return (string) $this->ItemLines()->first()?->QuantityText !== '';
    }

    public function ModifierLines()
    {
        // Hide zero-amount adjustments (e.g. a $0 discount) — they only add noise.
        return $this->Lines()->filter('Kind', 'Modifier')->exclude('Amount', 0);
    }

    /**
     * Informational tax lines (e.g. VAT already included in the prices). Shown as a memo below the
     * total — they never change it.
     */
    public function TaxLines()
    {
        return $this->Lines()->filter('Kind', 'Tax')->exclude('Amount', 0);
    }

    /**
     * The VAT table under the totals: for each rate the amount without VAT and the VAT, and the totals of both. See
     * {@link DocumentVat::table()}. In a template: Rows (each with Rate, Note, Net, Vat), Net, Vat and IsReverseCharge.
     *
     * Since version 1.4 a row per VAT category too, with its text: zero rate, exempt (with the reason), intra-Community supply,
     * reverse charge, export, outside the scope. Goods under the margin scheme, and everything with the small business scheme,
     * show no VAT at all: they are in Notes (each with Text and Amount) instead of the rows. HasRows says whether there are rows.
     *
     * Null for a document without VAT, and for one from before version 1.3: that keeps the page it was issued with.
     */
    public function VatTable(): ?ArrayData
    {
        if ($this->IsFromBefore13()) {
            return null;
        }

        $isReverseCharge = $this->isReverseCharged();
        $lines = $this->Lines()->toArray();
        $table = DocumentVat::table($lines, $isReverseCharge);
        $groups = DocumentVat::describe($lines);
        $profile = CountryProfile::current();
        $money = static fn (float $amount): DBField => DBField::create_field(ShopCurrency::class, $amount);
        $isCategorised = (bool) array_filter($groups, static fn (array $group): bool => $group['category'] !== null);
        $isWholeReversed = $isReverseCharge && !DocumentVat::hasReversedCategory($lines);

        $rows = [];
        $notes = [];
        $hasVat = false;
        foreach ($table as $key => [$without, $in]) {
            [$category, $rate] = DocumentVat::parseKey($key);
            $group = $groups[$key] ?? ['category' => $category, 'rate' => $rate, 'code' => null, 'text' => null];
            if ($this->getField('SmallBusiness') || $category === VatCategory::MARGIN) {
                // No VAT may be shown: only the text, with the amount.
                $text = $this->getField('SmallBusiness') ? VatCategory::smallBusinessText($profile) : VatCategory::text($category, $profile);
                $notes[$text] = ($notes[$text] ?? 0) + Amount::cents($without) + Amount::cents($in);
                continue;
            }
            if ($category === null) {
                $label = $rate > 0 ? DocumentVat::percentage($rate) : _t('SilverShop\\Invoicing\\VatTable.NONE', 'No VAT');
                $note = $isWholeReversed ? DocumentVat::reverseChargeText() : '';
                $id = $key;
                $hasVat = $hasVat || $rate > 0 || $isWholeReversed;
            } else {
                $label = VatCategory::text($category, $profile);
                $note = $category === VatCategory::EXEMPT ? (string) $group['text'] : '';
                // Each category is one row, whatever rate the prices were made with.
                $id = $category . ':' . $note;
                $hasVat = true;
            }
            $rows[$id] ??= ['Rate' => $label, 'RateValue' => $category === null ? $rate : 0.0, 'Note' => $note, 'Net' => 0, 'Vat' => 0,
                'Category' => (string) $category];
            $rows[$id]['Net'] += Amount::cents($without);
            $rows[$id]['Vat'] += Amount::cents($in);
        }
        if (!$hasVat && !$isReverseCharge && !$notes) {
            return null;
        }
        if (!$hasVat && !$isReverseCharge && !$isCategorised) {
            $rows = [];
        }

        $list = ArrayList::create();
        $net = 0;
        $vat = 0;
        foreach ($rows as $row) {
            $net += $row['Net'];
            $vat += $row['Vat'];
            $list->push(ArrayData::create(['Net' => $money(Amount::fromCents($row['Net'])), 'Vat' => $money(Amount::fromCents($row['Vat']))] + $row));
        }
        $noteList = ArrayList::create();
        foreach ($notes as $text => $cents) {
            $noteList->push(ArrayData::create(['Text' => $text, 'Amount' => $money(Amount::fromCents($cents))]));
        }

        return ArrayData::create([
            'Rows' => $list,
            'HasRows' => $list->count() > 0,
            'Net' => $money(Amount::fromCents($net)),
            'Vat' => $money(Amount::fromCents($vat)),
            'IsReverseCharge' => $isReverseCharge,
            // Whether a row already says that the customer pays the VAT (intra-Community supply, reverse charge): then the
            // document needs no note of its own for it.
            'ShowsReverseCharge' => (bool) array_filter(
                $rows,
                static fn (array $row): bool => in_array($row['Category'], VatCategory::REVERSED, true)
                    || ($row['Category'] === '' && $row['Note'] !== '')
            ),
            'Notes' => $noteList,
        ]);
    }

    /**
     * Whether the customer pays the VAT (silvershop-suite/vat-compliance). A credit memo follows its invoice.
     */
    public function isReverseCharged(): bool
    {
        $invoice = $this instanceof ShopCreditMemo ? $this->Invoice() : $this;
        $order = $this->Order();
        $lines = $this->isInDB() ? $this->Lines()->toArray() : [];

        return ($invoice->exists() && $invoice->getField('ReverseCharge'))
            || ($order->exists() && $order->getField('ReverseCharge'))
            || (bool) array_filter($lines, [DocumentVat::class, 'isRemovedVat'])
            || DocumentVat::hasReversedCategory($lines);
    }

    /**
     * Whether the customer is a business: it gave a VAT number or a company name (silvershop-suite/vat-compliance asks for
     * both at the checkout).
     */
    public function IsBusinessBuyer(): bool
    {
        $order = $this->Order();
        if (trim((string) $this->BuyerVat()) !== '' || ($order->exists() && $order->getField('IsBusiness'))) {
            return true;
        }
        foreach ($order->exists() ? [$order->BillingAddress(), $order->ShippingAddress()] : [] as $address) {
            if ($address && $address->exists() && trim((string) $address->Company) !== '') {
                return true;
            }
        }

        return false;
    }

    /**
     * Whether the order has the customer's address: street, city and country.
     */
    public function HasBuyerAddress(): bool
    {
        $order = $this->Order();
        $address = $order->exists() ? $order->BillingAddress() : null;
        if (!$address || !$address->exists()) {
            $address = $order->exists() ? $order->ShippingAddress() : null;
        }

        return $address && $address->exists() && trim((string) $address->Address) !== '' && trim((string) $address->City) !== ''
            && trim((string) $address->Country) !== '';
    }

    /**
     * The customer's VAT number: as the document recorded it (silvershop-suite/vat-compliance), else that of its invoice, else
     * that of the order.
     */
    public function BuyerVat(): string
    {
        $own = $this->hasField('BuyerVatNumber') ? trim((string) $this->getField('BuyerVatNumber')) : '';
        $invoice = $this instanceof ShopCreditMemo ? $this->Invoice() : null;
        $fromInvoice = $invoice && $invoice->exists() && $invoice->hasField('BuyerVatNumber')
            ? trim((string) $invoice->getField('BuyerVatNumber'))
            : '';
        $order = $this->Order();
        $fromOrder = $order->exists() && $order->hasField('VATNumber') ? trim((string) $order->getField('VATNumber')) : '';

        return $own ?: $fromInvoice ?: $fromOrder;
    }

    /**
     * Whether the prices on the document have the VAT in them (no tax modifier adds it).
     */
    public function PricesIncludeVat(): bool
    {
        return !array_filter($this->Lines()->toArray(), [DocumentVat::class, 'isAddedVat']);
    }

    /**
     * The texts that the rules of the country ask for under the totals, each with Text: for a business customer on an invoice
     * (the profile's `business_notes`, such as the payment terms in France), and on a credit memo that shows VAT
     * (`credit_memo_notes`, such as Belgium's "VAT to be repaid"). None on a document from before version 1.3.
     */
    public function CountryNotes(): ArrayList
    {
        $notes = ArrayList::create();
        if ($this->IsFromBefore13()) {
            return $notes;
        }
        $profile = CountryProfile::current();
        $keys = [];
        if ($this instanceof ShopInvoice && $this->IsBusinessBuyer()) {
            $keys = $profile->enabled('business_notes');
        } elseif ($this instanceof ShopCreditMemo && $this->showsVat()) {
            $keys = $profile->enabled('credit_memo_notes');
        }
        if (!$keys) {
            return $notes;
        }

        $config = SiteConfig::current_site_config();
        $payment = $this->PrintedPayment();
        $due = $payment->PayBy ?: DBDate::create()->setValue((string) ($this->Issued ?: DBDatetime::now()->getValue()));
        $terms = trim((string) $config->getField('InvoiceEarlyPaymentTerms'));
        $rate = trim((string) $config->getField('InvoiceLatePaymentRate'));
        // Without the shop's own terms: those of the profile, such as the rate of the law.
        $injection = [
            'date' => (string) $due->Nice(),
            'terms' => $terms !== '' ? $terms : CountryProfile::text((string) $profile->get('early_payment_default', '')),
            'rate' => $rate !== '' ? $rate : CountryProfile::text((string) $profile->get('late_payment_default', '')),
        ];
        foreach ($keys as $key) {
            $text = CountryProfile::text($key, $injection);
            if ($text !== '') {
                $notes->push(ArrayData::create(['Text' => $text]));
            }
        }

        return $notes;
    }

    /**
     * Whether the title of the document is long in the language it is made in (German "Rechnungskorrektur"): the template makes it
     * a little smaller, so the name of the shop stays on one line.
     */
    public function HasLongTitle(): bool
    {
        $title = $this instanceof ShopInvoice
            ? _t('SilverShop\\Invoicing\\Document.INVOICE_TITLE', 'Invoice')
            : _t('SilverShop\\Invoicing\\Document.CREDITMEMO_TITLE', 'Credit Memo');

        return mb_strlen($title) > 15;
    }

    /**
     * Whether the document has VAT in its table: a rate with VAT, not only categories without it.
     */
    public function showsVat(): bool
    {
        if ($this->getField('SmallBusiness')) {
            return false;
        }
        foreach (DocumentVat::table($this->Lines()->toArray(), $this->isReverseCharged()) as [, $vat]) {
            if (Amount::cents($vat) !== 0) {
                return true;
            }
        }

        return false;
    }

    /**
     * For staff: until when an issued document has to be kept, from the country profile's `retention_years`. Empty when the
     * profile doesn't say.
     */
    public function KeepUntil(): string
    {
        $profile = CountryProfile::current();
        $until = $this->isIssued() ? $profile->keepUntil((string) $this->Issued) : null;

        if (!$until) {
            return '';
        }

        return _t(
            'SilverShop\\Invoicing\\Document.KEEP_UNTIL_VALUE',
            '{date} ({years} years from the end of the year of issue)',
            ['date' => DBDate::create()->setValue($until)->Nice(), 'years' => $profile->retentionYears()]
        );
    }

    /**
     * Which unit prices the lines show: "net", "gross" or "both", from the profile's `unit_price_display`. A document from
     * before version 1.4 has no unit price without VAT, and keeps its column.
     */
    public function UnitPriceColumns(): string
    {
        $first = $this->ItemLines()->first();
        if (!$first || ((float) $first->UnitNet === 0.0 && (float) $first->UnitAmount !== 0.0)) {
            return 'gross';
        }

        return match (CountryProfile::current()->unitPriceDisplay()) {
            'net' => 'net',
            'both' => 'both',
            'net_for_business' => $this->IsBusinessBuyer() ? 'net' : 'gross',
            default => 'gross',
        };
    }

    /**
     * For staff in the CMS: the problem that kept the document from being issued by itself, and the checks of a draft.
     */
    public function CheckSummary(): ?DocumentCheck
    {
        if ($this->isIssued() || !$this->isInDB()) {
            return null;
        }
        try {
            return $this->checkBeforeIssue();
        } catch (Throwable $e) {
            return null;
        }
    }

    public function Subtotal(): DBField
    {
        return DBField::create_field(ShopCurrency::class, (float) $this->ItemLines()->sum('Amount'));
    }

    /**
     * The two-letter language of the current locale, for the document's <html lang="…"> attribute.
     */
    public function DocumentLang(): string
    {
        $locale = $this->Locale ?: i18n::get_locale();
        return substr((string) $locale, 0, 2) ?: 'en';
    }

    /**
     * The locale a document should be issued/rendered in. With the SiteConfig opt-in enabled, use the
     * order's locale (then the customer's member locale), falling back to the shop's configured default.
     * Disabled (default), always the shop default, so documents stay in the native shop language.
     */
    public static function resolveDocumentLocale($order): string
    {
        $default = (string) (i18n::config()->get('default_locale') ?: i18n::get_locale());
        $config = SiteConfig::current_site_config();
        if (!$config || !$config->InvoiceUseCustomerLocale || !$order || !$order->exists()) {
            return $default;
        }
        $locale = (string) $order->Locale;
        if (!$locale && ($member = $order->Member()) && $member->exists()) {
            $locale = (string) $member->Locale;
        }
        return $locale ?: $default;
    }

    /**
     * Run a callback with i18n temporarily switched to $locale, restoring afterwards. Used to snapshot
     * line/modifier/tax titles in the document's locale. (Item product names come from content and, in a
     * Fluent shop, follow Fluent's own locale — out of scope here.)
     *
     * @template T
     * @param callable():T $fn
     * @return T
     */
    public static function withLocale(string $locale, callable $fn)
    {
        if (!$locale || $locale === i18n::get_locale()) {
            return $fn();
        }
        $previous = i18n::get_locale();
        i18n::set_locale($locale);
        try {
            return $fn();
        } finally {
            i18n::set_locale($previous);
        }
    }

    /**
     * For forTemplate(): the recorded page, or a new one in the language of the document and with the templates of the shop.
     * In the CMS those of the CMS are active, so a copy of the template in a theme wouldn't be found there.
     */
    protected function renderInDocumentLocale(string $template): string
    {
        if (!$this->isRecording && $frozen = $this->freeze()) {
            return $frozen->html();
        }

        $themes = SSViewer::get_themes();
        $isCMS = class_exists(LeftAndMain::class) && $themes === LeftAndMain::config()->uninherited('admin_themes');
        if ($isCMS) {
            SSViewer::set_themes((array) SSViewer::config()->uninherited('themes'));
        }
        $render = fn (): string => (string) $this->renderWith($template);
        $locale = (string) $this->Locale;
        try {
            return $locale ? self::withLocale($locale, fn (): string => self::withContentLocale($locale, $render)) : $render();
        } finally {
            if ($isCMS) {
                SSViewer::set_themes($themes);
            }
        }
    }

    /**
     * With tractorcow/silverstripe-fluent, the settings that are printed have to be in the language of the document too.
     */
    private static function withContentLocale(string $locale, callable $render): string
    {
        $state = 'TractorCow\\Fluent\\State\\FluentState';
        $locales = 'TractorCow\\Fluent\\Model\\Locale';
        if (!class_exists($state) || !$locales::getByLocale($locale)) {
            return $render();
        }

        // The first versions of CMS 6 give back settings that were read before, in the other language.
        $forget = static fn () => SiteConfig::singleton()->flushCache(false);
        try {
            return $state::singleton()->withState(static function ($state) use ($locale, $render, $forget): string {
                $state->setLocale($locale);
                $forget();

                return $render();
            });
        } finally {
            $forget();
        }
    }

    /**
     * Absolute URL of the printable document (HTML view). Append "/pdf" for the PDF.
     * Uses the class's `document_url_segment` config (e.g. "invoice", "creditmemo").
     */
    public function DocumentURL(): string
    {
        $segment = (string) $this->config()->get('document_url_segment');
        if (!$segment || !$this->ID) {
            return '';
        }

        return Director::absoluteURL('invoicing/' . $segment . '/' . $this->ID);
    }

    /**
     * Append a note to this document's history (see {@link ShopDocumentComment}). Used both by staff
     * (CMS) and by the module itself to log events such as "invoice emailed to customer".
     */
    public function addComment(
        string $body,
        bool $notifyCustomer = false,
        bool $visibleOnFront = false,
        ?Member $author = null
    ): ShopDocumentComment {
        $comment = ShopDocumentComment::create();
        $comment->Body = $body;
        $comment->NotifyCustomer = $notifyCustomer;
        $comment->VisibleOnFront = $visibleOnFront;
        $comment->DocumentID = $this->ID;
        $comment->DocumentClass = static::class;
        if ($author) {
            $comment->AuthorID = $author->ID;
        }
        $comment->write();

        return $comment;
    }

    /**
     * Add a "Preview" tab that embeds the rendered document in an iframe, so the whole
     * invoice / credit memo is visible inside the CMS without leaving the record.
     */
    public function getCMSFields()
    {
        $fields = parent::getCMSFields();

        // New (unsaved) draft: explain the Add-new flow. Lines are snapshotted on save (onAfterWrite).
        $fields->removeByName('ToCredit');
        if (!$this->isInDB()) {
            $fields->addFieldToTab('Root.Main', LiteralField::create(
                'NewDraftHint',
                '<p class="message notice" style="display:flex;align-items:flex-start;gap:.5em">'
                . '<span class="font-icon-info-circled" aria-hidden="true"></span><span>'
                . _t(
                    'SilverShop\\Invoicing\\Document.NEW_DRAFT_HINT',
                    'Saving creates a <strong>draft</strong> invoice from the order&rsquo;s still-to-invoice '
                    . 'items. You can then adjust the line quantities, add a note, and <strong>Issue</strong> it.'
                )
                . '</span></p>'
            ));
        }

        if ($this instanceof ShopCreditMemo && $this->isInDB() && !$this->isIssued()) {
            $fields->addFieldToTab('Root.Main', LiteralField::create(
                'DraftMemoHint',
                '<p class="message warning">' . Convert::raw2xml($this->draftHint()) . '</p>'
            ), 'Status');
        }

        // What the checks before issuing say about this draft (the details of the shop, the customer, the VAT).
        $check = $this->CheckSummary();
        $messages = $check ? [...array_map(static fn (string $error): array => ['error', $error], $check->errors),
            ...array_map(static fn (string $warning): array => ['warning', $warning], $check->warnings)] : [];
        foreach ($messages as $i => [$type, $message]) {
            $fields->addFieldToTab('Root.Main', LiteralField::create(
                'DocumentCheck' . $i,
                sprintf('<p class="message %s">%s</p>', $type === 'error' ? 'bad' : 'warning', Convert::raw2xml($message))
            ), 'Status');
        }
        $fields->removeByName(['IssueProblem', 'SupplyDateType']);
        if (!$this instanceof ShopCreditMemo || $this->InvoiceID) {
            $fields->removeByName(['OriginalInvoiceNumber', 'OriginalInvoiceDate']);
        }
        $fields->dataFieldByName('SupplyDate')?->setDescription(_t(
            'SilverShop\\Invoicing\\Document.SUPPLY_DATE_DESC',
            'When the order was delivered, if that was before this invoice. Empty: the date it was sent, or paid. Printed when it '
            . 'is not the date of the invoice.'
        ));
        $fields->dataFieldByName('OriginalInvoiceNumber')?->setDescription(_t(
            'SilverShop\\Invoicing\\Document.ORIGINAL_DESC',
            'The order has no invoice in this module. A credit memo has to name the invoice it corrects: fill in its number and date.'
        ));

        // Show who/what the document is for, next to the order relation.
        $order = $this->Order();
        if ($order && $order->exists()) {
            $summary = [
                ReadonlyField::create('SummaryCustomer', _t('SilverShop\\Invoicing\\Document.CUSTOMER', 'Customer'), $order->Name),
                ReadonlyField::create('SummaryEmail', _t('SilverShop\\Invoicing\\Document.EMAIL', 'Email'), $order->LatestEmail),
                ReadonlyField::create('SummaryOrderStatus', _t('SilverShop\\Invoicing\\Document.ORDER_STATUS', 'Order status'), $order->Status),
            ];
            if ($fields->dataFieldByName('Order')) {
                foreach ($summary as $field) {
                    $fields->insertBefore('Order', $field);
                }
            } else {
                $fields->addFieldsToTab('Root.Main', $summary);
            }
        }

        $fields->removeByName(['PaymentStatus', 'AmountPaid', 'AmountDue', 'PayBy']);
        if ($this->isInDB()) {
            // What is true now, next to what the document says: that can't change any more.
            $isIssued = $this->isIssued();
            $summary = array_filter([
                $isIssued && $this->KeepUntil() !== '' ? ReadonlyField::create(
                    'SummaryKeepUntil',
                    _t('SilverShop\\Invoicing\\Document.KEEP_UNTIL', 'Keep until'),
                    $this->KeepUntil()
                ) : null,
                $isIssued ? ReadonlyField::create(
                    'SummaryFrozen',
                    _t('SilverShop\\Invoicing\\Document.FROZEN', 'Recorded'),
                    $this->FrozenSummary()
                ) : null,
                $isIssued ? ReadonlyField::create(
                    'SummaryPrinted',
                    _t('SilverShop\\Invoicing\\Document.PRINTED', 'On the document'),
                    $this->PrintedPayment()->Label
                ) : null,
                $this instanceof ShopInvoice ? ReadonlyField::create(
                    'SummaryPayment',
                    _t('SilverShop\\Invoicing\\Document.PAYMENT_NOW', 'Payment now'),
                    $this->PaymentNow()
                ) : null,
            ]);
            // Each one goes right below the currency, so the last one is on top.
            foreach ($summary as $field) {
                $fields->insertAfter('Currency', $field);
            }
        }

        // The Comments has_many auto-scaffolds its own tab; DocumentCommentsFormExtension re-enables
        // that grid for adding (the rest of the read-only form stays frozen).

        // Preview tab: embed the real rendered PDF (not the HTML), so it matches the download exactly.
        $url = $this->DocumentURL();
        if ($url) {
            $fields->addFieldToTab(
                'Root.Preview',
                LiteralField::create(
                    'DocumentPreview',
                    sprintf(
                        '<div class="invoicing-preview" style="margin-top:12px">'
                        . '<iframe src="%s/pdf" title="%s" style="width:100%%;height:80vh;'
                        . 'border:1px solid rgba(0,0,0,.12);border-radius:6px;background:#fff"></iframe></div>',
                        Convert::raw2att($url),
                        Convert::raw2att((string) $this->Number)
                    )
                )
            );
        }

        // A draft is editable: keep the header/relation fields read-only (issue via the button, not by
        // hand), let staff edit only the customer note and the line quantities.
        foreach (['Status', 'Number', 'Issued', 'Total', 'Currency', 'Locale', 'EmailSent', 'Order', 'Payment', 'Invoice', 'SmallBusiness'] as $name) {
            if ($field = $fields->dataFieldByName($name)) {
                $fields->makeFieldReadonly($field);
            }
        }
        $fields->dataFieldByName('CustomerNote')?->setDescription(_t(
            'SilverShop\\Invoicing\\Document.CUSTOMER_NOTE_DESC',
            'Optional note printed on the invoice (e.g. payment terms or a message). Editable while draft.'
        ));

        // Level-2 editing: staff may change line quantities on a draft or delete lines, but not add arbitrary lines.
        $linesGrid = $fields->dataFieldByName('Lines');
        if ($linesGrid instanceof GridField) {
            $linesGrid->getConfig()
                ->removeComponentsByType(GridFieldAddNewButton::class)
                ->removeComponentsByType(GridFieldAddExistingAutocompleter::class)
                // "Unlink" would leave the line in the database, and the total as it was.
                ->removeComponentsByType(GridFieldDeleteAction::class)
                ->addComponent(GridFieldDeleteAction::create());
        }

        // Extension point: modify the final field list (after this module's own additions).
        $this->extend('updateDocumentCMSFields', $fields);

        return $fields;
    }

    /**
     * For staff: since when the document can't change any more, and whether its file is there.
     */
    public function FrozenSummary(): string
    {
        $frozen = FrozenDocument::of($this);
        if (!$frozen) {
            return _t(
                'SilverShop\\Invoicing\\Document.FROZEN_NOT',
                'Not yet. This happens when it is opened or emailed. Until then it follows the settings of the shop.'
            );
        }

        $date = ['date' => DBDatetime::create()->setValue($frozen->Created)->Nice()];
        $summary = [$frozen->WhenIssued
            ? _t('SilverShop\\Invoicing\\Document.FROZEN_ISSUED', 'When it was issued, {date}.', $date)
            : _t(
                'SilverShop\\Invoicing\\Document.FROZEN_LATER',
                'Since {date}. Before that it followed the settings of the shop, so an earlier copy can look different.',
                $date
            )];
        if ($frozen->Checksum) {
            $checksum = ['checksum' => $frozen->Checksum, 'file' => $frozen->FileName];
            $summary[] = $frozen->hasFile()
                ? _t('SilverShop\\Invoicing\\Document.FILE_OK', 'The PDF is kept (SHA-256 {checksum}).', $checksum)
                : _t(
                    'SilverShop\\Invoicing\\Document.FILE_GONE',
                    'The PDF is not in the protected files, or damaged: {file} (SHA-256 {checksum}). '
                    . 'It is made again from the recorded page each time.',
                    $checksum
                );
        }

        return implode(' ', $summary);
    }

    /**
     * Add a "Download PDF" button to the detail-view bottom bar via
     * lekoala/silverstripe-cms-actions. Opens in a new tab.
     */
    public function getCMSActions()
    {
        $actions = parent::getCMSActions();

        // A new (unsaved) record only needs the standard Create/Save button.
        if (!$this->isInDB()) {
            return $actions;
        }

        $url = $this->DocumentURL();
        $order = $this->Order();
        $hasRecipient = $order && $order->exists() && $order->LatestEmail;

        if (!$this->isIssued()) {
            // Draft: finalise it (optionally emailing), plus a draft PDF preview.
            $actions->push(
                (new CustomAction('doIssue', $this instanceof ShopInvoice
                    ? _t('SilverShop\\Invoicing\\Document.ISSUE', 'Issue invoice')
                    : _t('SilverShop\\Invoicing\\Document.ISSUE_MEMO', 'Issue credit memo')))
                    ->setButtonIcon('check-mark-circle')
                    ->addExtraClass('btn-primary')
            );
            if ($hasRecipient) {
                $actions->push(
                    (new CustomAction('doIssueAndEmail', _t('SilverShop\\Invoicing\\Document.ISSUE_EMAIL', 'Issue & email customer')))
                        ->setButtonIcon('p-mail')
                );
            }
            if ($url) {
                $actions->push(
                    (new CustomLink('previewDraftPdf', _t('SilverShop\\Invoicing\\Document.PREVIEW_PDF', 'Preview PDF'), $url . '/pdf'))
                        ->setButtonIcon('down-circled')
                        ->setNewWindow(true)
                );
            }
        } else {
            // Issued: download the PDF and (re-)email it.
            if ($url) {
                $actions->push(
                    (new CustomLink('downloadDocumentPdf', _t('SilverShop\\Invoicing\\Document.PDF', 'Download PDF'), $url . '/pdf'))
                        ->setButtonIcon('down-circled')
                        ->setNewWindow(true)
                        ->addExtraClass('btn-primary')
                );
            }
            if ($hasRecipient) {
                $label = $this->EmailSent
                    ? _t('SilverShop\\Invoicing\\Document.EMAIL_RESEND', 'Re-email to customer')
                    : _t('SilverShop\\Invoicing\\Document.EMAIL_BUTTON', 'Email to customer');
                $actions->push(
                    (new CustomAction('emailToCustomer', $label))
                        ->setButtonIcon('p-mail')
                        ->removeExtraClass('btn-info') // cms-actions default; Bootstrap orders it after success
                        ->addExtraClass('btn-success')
                );
            }
            if ($this->canBeCancelled()) {
                $actions->push(
                    CustomAction::create('doCreditPart', _t('SilverShop\\Invoicing\\Document.CREDIT_PART', 'Credit a part'))
                        ->setButtonIcon('back-in-time')
                );
                $actions->push(
                    (new CustomAction('doCancelInvoice', _t('SilverShop\\Invoicing\\Document.CANCEL', 'Cancel invoice')))
                        ->setButtonIcon('back-in-time')
                        ->setConfirmation(_t(
                            'SilverShop\\Invoicing\\Document.CANCEL_CONFIRM',
                            'Cancel this invoice by issuing a reversing credit memo? The invoice itself is kept.'
                        ))
                        ->addExtraClass('btn-danger')
                );
            }
        }

        // Extension point: add/remove/relabel the document's action buttons.
        $this->extend('updateDocumentCMSActions', $actions);

        return $actions;
    }

    /**
     * cms-actions handler for the "Email to customer" button: sends the document (PDF attached) to the
     * order's email address, records it and returns a status message.
     */
    public function emailToCustomer($data = null, $form = null, $controller = null): string
    {
        $order = $this->Order();
        $recipient = ($order && $order->exists()) ? (string) $order->LatestEmail : '';
        if (!$recipient) {
            return _t('SilverShop\\Invoicing\\Document.EMAIL_NONE', 'No customer email address on the order.');
        }

        if (DocumentEmailService::send($this, Security::getCurrentUser())) {
            return _t('SilverShop\\Invoicing\\Document.EMAIL_OK', 'Emailed to {email}', ['email' => $recipient]);
        }

        return _t('SilverShop\\Invoicing\\Document.EMAIL_FAIL', 'The email could not be sent.');
    }

    /**
     * The buttons don't save the form, and after this the texts can't be added any more.
     */
    private function takeNote(mixed $data): void
    {
        foreach (['CustomerNote', 'Reason', 'SupplyDate', 'OriginalInvoiceNumber', 'OriginalInvoiceDate'] as $field) {
            if (is_array($data) && is_string($data[$field] ?? null) && $this->hasDatabaseField($field)) {
                $this->$field = $data[$field] === '' && str_contains($field, 'Date') ? null : $data[$field];
            }
        }
    }

    /**
     * cms-actions handler: finalise the draft (assign its number + freeze it).
     */
    public function doIssue($data = null, $form = null, $controller = null): string
    {
        if ($this->isIssued()) {
            return _t('SilverShop\\Invoicing\\Document.ALREADY_ISSUED', 'This document is already issued.');
        }

        $this->takeNote($data);
        $this->issue();

        return trim(_t('SilverShop\\Invoicing\\Document.ISSUED_OK', 'Issued {number}.', ['number' => $this->Number]) . ' '
            . $this->warningsAfterIssue());
    }

    /**
     * The warnings of the checks, for the message after issuing.
     */
    private function warningsAfterIssue(): string
    {
        try {
            return implode(' ', $this->checkBeforeIssue()->warnings);
        } catch (Throwable $e) {
            return '';
        }
    }

    /**
     * cms-actions handler: finalise the draft and email it to the customer.
     */
    public function doIssueAndEmail($data = null, $form = null, $controller = null): string
    {
        if (!$this->isIssued()) {
            $this->takeNote($data);
            $this->issue();
        }

        $order = $this->Order();
        $recipient = ($order && $order->exists()) ? (string) $order->LatestEmail : '';
        if ($recipient && DocumentEmailService::send($this, Security::getCurrentUser())) {
            return _t('SilverShop\\Invoicing\\Document.ISSUED_EMAILED', 'Issued {number} and emailed it to {email}.', [
                'number' => $this->Number,
                'email' => $recipient,
            ]);
        }

        return _t('SilverShop\\Invoicing\\Document.ISSUED_NOEMAIL', 'Issued {number}, but the email could not be sent.', [
            'number' => $this->Number,
        ]);
    }
}
