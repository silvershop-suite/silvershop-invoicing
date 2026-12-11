<?php

namespace SilverShop\Invoicing;

use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldAddNewButton;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\LiteralField;

/**
 * Applied to {@link \SilverShop\Model\Order}. Adds "Invoices" and "Credit Memos" tabs.
 *
 * Invoices are created here with the standard Add-new flow: "Create invoice" opens a new, unsaved
 * invoice form; saving it snapshots the order's still-to-invoice lines into an editable draft (adjust
 * quantities / add a note), which is then finalised with the Issue button. Credit memos are made by a
 * refund or on an invoice; only a draft can be changed.
 */
class OrderInvoiceExtension extends Extension
{
    private static array $has_many = [
        'Invoices' => ShopInvoice::class . '.Order',
        'CreditMemos' => ShopCreditMemo::class . '.Order',
    ];

    public function updateCMSFields(FieldList $fields): void
    {
        $order = $this->getOwner();
        if (!$order->isInDB()) {
            return;
        }

        // Invoices: create drafts here (Add-new), edit while draft, view once issued.
        $invoicesConfig = GridFieldConfig_RecordEditor::create();
        $balance = new OrderBalance($order);
        $add = $invoicesConfig->getComponentByType(GridFieldAddNewButton::class);
        if ($add && OpenLines::toInvoice($order)->isEmpty()) {
            $invoicesConfig->removeComponent($add);
        } elseif ($add) {
            $add->setButtonName(_t(self::class . '.CREATE_INVOICE', 'Create invoice'));
        }
        if ($balance->invoices()) {
            $fields->addFieldToTab('Root.Invoices', $this->summary($balance));
        }
        $invoicesGrid = GridField::create('Invoices', _t(self::class . '.INVOICES', 'Invoices'), $order->Invoices(), $invoicesConfig);
        $fields->addFieldToTab('Root.Invoices', $invoicesGrid);
        $fields->findOrMakeTab('Root.Invoices')->setTitle(_t(self::class . '.TAB_INVOICES', 'Invoices'));

        // A refund or the buttons on an invoice make credit memos. Edit a draft, view the others.
        $creditMemosGrid = GridField::create(
            'CreditMemos',
            _t(self::class . '.CREDIT_MEMOS', 'Credit Memos'),
            $order->CreditMemos(),
            GridFieldConfig_RecordEditor::create()->removeComponentsByType(GridFieldAddNewButton::class)
        );
        $fields->addFieldToTab('Root.CreditMemos', $creditMemosGrid);
        $fields->findOrMakeTab('Root.CreditMemos')->setTitle(_t(self::class . '.TAB_CREDIT_MEMOS', 'Credit Memos'));
    }

    /**
     * What the documents add up to, and what is wrong with that.
     */
    private function summary(OrderBalance $balance): LiteralField
    {
        $amounts = [
            'total' => Amount::nice($balance->total()),
            'invoiced' => Amount::nice($balance->invoiced()),
            'paid' => Amount::nice($balance->paid()),
        ];
        $text = _t(
            self::class . '.SUMMARY',
            'Order: {total}. Invoiced, minus credit memos: {invoiced}. Paid: {paid}.',
            $amounts
        );
        $isTooMuch = $balance->room() < 0;
        if ($isTooMuch) {
            $text .= ' ' . _t(
                self::class . '.TOO_MUCH',
                'That is {amount} too much invoiced. Cancel the invoice that should not be there, or credit a part of it.',
                ['amount' => Amount::nice(-$balance->room())]
            );
        }

        return LiteralField::create('InvoicesSummary', sprintf(
            '<p class="message %s">%s</p>',
            $isTooMuch ? 'warning' : 'notice',
            Convert::raw2xml($text)
        ));
    }

    /**
     * The order's issued invoices — for storefront templates (customer account order page). Drafts are
     * excluded; each item exposes DocumentURL() (append "/pdf") and is gated by the document's canView().
     */
    public function CustomerInvoices()
    {
        return $this->getOwner()->Invoices()->filter('Status', 'Issued');
    }

    /**
     * The order's issued credit memos — for storefront templates.
     */
    public function CustomerCreditMemos()
    {
        return $this->getOwner()->CreditMemos()->filter('Status', 'Issued');
    }
}
