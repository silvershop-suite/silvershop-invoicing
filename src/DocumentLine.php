<?php

namespace SilverShop\Invoicing;

use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\ORM\FieldType\ShopCurrency;
use SilverStripe\Core\Validation\ValidationResult;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\NumericField;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\Security\Permission;

/**
 * A line of an invoice or credit memo. On a draft, staff can change the quantity of a product or delete the line. What follows
 * from that (a discount, the VAT, the total) is calculated again. Nothing changes any more once the document is issued.
 */
trait DocumentLine
{
    private bool $isNewLine = false;

    /**
     * Set while the module itself writes the lines of a document.
     *
     * @internal not a setting
     */
    private static bool $isWritingDocument = false;

    /**
     * @return ShopInvoice|ShopCreditMemo
     */
    abstract public function Document(): DataObject;

    /**
     * Which of the {@link OpenLines} this line comes from. Empty for one without a product or modifier, such as a refund of an
     * amount.
     */
    abstract public function openKey(): string;

    public function summaryFields(): array
    {
        return [
            'Title' => _t(self::class . '.col_Description', 'Description'),
            'Details' => _t(self::class . '.col_Details', 'Details'),
            'NiceQuantity' => _t(self::class . '.col_Qty', 'Qty'),
            'NiceAmount' => _t(self::class . '.col_Amount', 'Amount'),
        ];
    }

    /**
     * Amount via ShopCurrency::Nice(), which wraps negatives in <span class="negative">. Returned as
     * HTMLText so the CMS GridField renders the markup instead of escaping it to visible raw tags.
     */
    public function getNiceAmount(): DBHTMLText
    {
        return DBField::create_field('HTMLText', $this->dbObject('Amount')->Nice());
    }

    /**
     * The unit price without VAT, for a template. An older line has none: then the unit price as it was.
     */
    public function UnitNetAmount(): DBField
    {
        $net = (float) $this->getField('UnitNet');
        $isKnown = $net !== 0.0 || (float) $this->UnitAmount === 0.0;

        return DBField::create_field(ShopCurrency::class, $isKnown ? $net : (float) $this->UnitAmount);
    }

    /**
     * What a line has to say about its VAT itself: the margin scheme, which shows no VAT (article 226(14)).
     */
    public function VatNote(): string
    {
        return (string) $this->getField('TaxCategory') === VatCategory::MARGIN ? VatCategory::text(VatCategory::MARGIN) : '';
    }

    public function getNiceQuantity(): string
    {
        return (string) ($this->QuantityText ?: $this->Quantity);
    }

    /**
     * All decimals on a draft, where staff can change it. The column has two, and an issued document keeps printing those.
     */
    public function getQuantity()
    {
        return (float) $this->getField('ExactQuantity') > 0 && !$this->isIssuedLine()
            ? (float) $this->getField('ExactQuantity')
            : $this->getField('Quantity');
    }

    /**
     * With all its decimals. A line from before 1.3 only has two: when that is the rounded quantity of the order item, the
     * whole item was meant.
     */
    public function exactQuantity(): float
    {
        $quantity = (float) $this->getField('Quantity');
        $exact = (float) $this->getField('ExactQuantity');
        if ($exact > 0 || !$this->OrderItemID) {
            return $exact > 0 ? $exact : $quantity;
        }

        $item = $this->OrderItem();
        $ordered = $item->exists() ? (float) $item->Quantity : 0.0;

        return round($ordered, 2) === round($quantity, 2) ? $ordered : $quantity;
    }

    /**
     * Writes the lines of a new document. Their amounts are right already.
     *
     * @param iterable<ShopInvoiceLine|ShopCreditMemoLine> $lines
     */
    public static function writeAll(iterable $lines): void
    {
        $before = self::$isWritingDocument;
        self::$isWritingDocument = true;
        try {
            foreach ($lines as $line) {
                $line->write();
            }
        } finally {
            self::$isWritingDocument = $before;
        }
    }

    public function validate(): ValidationResult
    {
        $result = parent::validate();
        $key = $this->openKey();
        if (self::$isWritingDocument || !$this->isInDB() || $this->Kind !== 'Item' || $key === '' || $this->isIssuedLine()) {
            return $result;
        }

        $quantity = (float) $this->getField('Quantity');
        $left = $this->Document()->openLines()?->quantities()[$key] ?? null;
        if ($quantity <= 0) {
            $result->addFieldError('Quantity', _t(
                'SilverShop\\Invoicing\\Document.QUANTITY_NONE',
                'Delete the line if this product should not be on the document.'
            ));
        } elseif ($this->isChanged('Quantity', DataObject::CHANGE_VALUE) && $left !== null && $quantity > $left + 0.00005) {
            $result->addFieldError('Quantity', _t(
                'SilverShop\\Invoicing\\Document.QUANTITY_LEFT',
                'There are only {quantity} left for this document.',
                ['quantity' => DocumentLineText::quantity($left, $this->OrderItem()->exists() ? $this->OrderItem() : null)]
            ));
        }

        return $result;
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        $this->isNewLine = !$this->isInDB();
        if ($this->Kind !== 'Item' || self::$isWritingDocument) {
            return;
        }

        // Not when neither changed: the column has two decimals, so saving 2.375 m² again would charge 2.38.
        $isNewQuantity = $this->isChanged('Quantity', DataObject::CHANGE_VALUE);
        $isNewPrice = $this->isChanged('UnitAmount', DataObject::CHANGE_VALUE);
        $quantity = (float) $this->getField('Quantity');
        if ($isNewQuantity) {
            $this->ExactQuantity = $quantity;
        }
        if ($this->isNewLine || $isNewPrice) {
            $this->Amount = Amount::round((float) $this->UnitAmount * $quantity);
        } elseif ($isNewQuantity) {
            $key = $this->openKey();
            $amounts = $key === '' ? [] : $this->Document()->openLines()?->amounts([$key => $quantity]);
            $this->Amount = $amounts[$key] ?? Amount::round((float) $this->UnitAmount * $quantity);
        } elseif ($this->openKey() === '' && $this->isChanged('Amount', DataObject::CHANGE_VALUE)) {
            $this->UnitAmount = $this->Amount;
        }
        if (!$this->isNewLine && $this->isChanged('UnitAmount', DataObject::CHANGE_VALUE)) {
            $document = $this->Document();
            $others = $document->exists() ? $document->Lines()->exclude('ID', (int) $this->ID)->toArray() : [];
            DocumentVat::withUnitNet([...$others, $this], $document->exists() && $document->isReverseCharged());
        }

        if (!$this->isNewLine && $isNewQuantity && $this->QuantityText) {
            $item = $this->OrderItem();
            $this->QuantityText = ShopInvoice::withLocale(
                (string) $this->Document()->Locale,
                fn (): string => DocumentLineText::quantity($quantity, $item->exists() ? $item : null)
            );
        }
    }

    protected function onAfterWrite(): void
    {
        parent::onAfterWrite();
        $this->updateDraft(!$this->isNewLine);
    }

    protected function onAfterDelete(): void
    {
        parent::onAfterDelete();
        $this->updateDraft(true);
    }

    /**
     * Issued documents are frozen and never touched.
     */
    private function updateDraft(bool $withOtherLines): void
    {
        $document = $this->Document();
        if (self::$isWritingDocument || !$document->exists() || $document->isIssued()) {
            return;
        }

        $document->recalculate($withOtherLines);
    }

    private function isIssuedLine(): bool
    {
        $document = $this->Document();

        return !$document->exists() || $document->isIssued();
    }

    public function canEdit($member = null): bool
    {
        return !$this->isIssuedLine() && $this->Kind !== 'Tax' && Permission::check('CMS_ACCESS', 'any', $member);
    }

    public function canDelete($member = null): bool
    {
        return $this->canEdit($member);
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false; // lines come from the order or invoice, not added by hand
    }

    public function getCMSFields(): FieldList
    {
        $fields = parent::getCMSFields();
        $fields->removeByName([
            'InvoiceID', 'CreditMemoID', 'InvoiceLineID', 'OrderItemID', 'OrderModifierID', 'Sort', 'QuantityText', 'ExactQuantity',
            'ExemptionCode', 'TaxCountry', 'UnitNet', 'FollowsGoods', 'IsService', 'InvoiceLinePart',
        ]);

        // Only a product line's quantity is editable; every other value is a frozen snapshot. A refund of an amount has no
        // product: there the shop says what it was for, and how it is divided over the VAT rates.
        $isAmount = $this->openKey() === '' && ($this->Kind === 'Item' || $this->OrderModifierID);
        $readonly = ['Kind', 'SKU', 'Details', 'UnitAmount', 'TaxCategory', 'ExemptionText', ...($isAmount ? [] : ['Title', 'Amount'])];
        if ($this->Kind !== 'Item' || $isAmount) {
            $readonly[] = 'Quantity';
        }
        $quantity = $fields->dataFieldByName('Quantity');
        if ($quantity instanceof NumericField) {
            $quantity->setScale(4);
        }
        foreach ($readonly as $name) {
            if ($field = $fields->dataFieldByName($name)) {
                $fields->makeFieldReadonly($field);
            }
        }

        return $fields;
    }
}
