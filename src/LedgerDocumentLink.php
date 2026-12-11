<?php

namespace SilverShop\Invoicing;

use SilverShop\Ledger\ShopPostingEntry;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\ORM\DataObject;

/**
 * Links a financial document (invoice / credit memo) to its matching ledger posting entry, so the ledger
 * references the source document. Order-independent: called both after a document is created and when a
 * posting entry is created (whichever happens second completes the link). No-op if silvershop-suite/ledger is
 * not installed.
 */
class LedgerDocumentLink
{
    /**
     * Document class → the ShopPostingEntry Type that represents it in the ledger.
     *
     * @var array<class-string, string>
     */
    private const ENTRY_TYPE_FOR_DOCUMENT = [
        ShopInvoice::class => 'Captured',
        ShopCreditMemo::class => 'Refunded',
    ];

    /**
     * Attach a just-created document to the matching ledger entry for its payment (if that entry exists and
     * is still unlinked).
     */
    public static function linkDocument(DataObject $document): void
    {
        if (!class_exists(ShopPostingEntry::class)) {
            return;
        }

        if (($document instanceof ShopInvoice || $document instanceof ShopCreditMemo) && $document->PaymentID) {
            self::linkPayment($document->Payment(), $document);
        }
    }

    /**
     * Attach a document to the ledger entry of a payment that it also covers: one invoice can have several payments.
     */
    public static function linkPayment(Payment $payment, ShopInvoice|ShopCreditMemo $document): void
    {
        $type = self::ENTRY_TYPE_FOR_DOCUMENT[$document->ClassName] ?? null;
        // A draft can still be thrown away, and an entry gets its document only once.
        if (!class_exists(ShopPostingEntry::class) || !$type || !$document->isIssued()) {
            return;
        }

        $entry = ShopPostingEntry::get()->filter(['PaymentID' => $payment->ID, 'Type' => $type])->first();
        if ($entry && !$entry->DocumentID) {
            $entry->attachDocument($document);
        }
    }

    /**
     * The source document for a posting entry (by payment + type), or null. Used to link an entry to an
     * already-existing document *before* the entry is first written (so no second, immutable write is
     * needed) — see {@link PostingEntryDocumentExtension}.
     */
    public static function documentFor(ShopPostingEntry $entry): ?DataObject
    {
        if (!$entry->PaymentID) {
            return null;
        }

        $documentClass = array_search($entry->Type, self::ENTRY_TYPE_FOR_DOCUMENT, true);
        if (!$documentClass) {
            return null;
        }

        $own = $documentClass::get()->filter(['PaymentID' => $entry->PaymentID, 'Status' => 'Issued'])->sort('ID')->first();
        if ($own) {
            return $own;
        }

        // Or the document that was there before the money moved.
        return $entry->Type === 'Captured' ? self::invoiceThatCovers($entry) : self::memoThatCovers($entry);
    }

    private static function invoiceThatCovers(ShopPostingEntry $entry): ?DataObject
    {
        $order = $entry->Order();
        $payment = $entry->Payment();
        if (!$order->exists() || !$payment->exists()) {
            return null;
        }
        $balance = new OrderBalance($order);

        return Amount::cents($balance->paid()) <= Amount::cents($balance->invoiced()) ? $balance->invoiceOf($payment) : null;
    }

    private static function memoThatCovers(ShopPostingEntry $entry): ?DataObject
    {
        foreach (ShopCreditMemo::get()->filter(['OrderID' => $entry->OrderID, 'Status' => 'Issued', 'PaymentID' => 0]) as $memo) {
            if (Amount::cents($memo->Total) === Amount::cents($entry->Amount)) {
                return $memo;
            }
        }

        return null;
    }
}
