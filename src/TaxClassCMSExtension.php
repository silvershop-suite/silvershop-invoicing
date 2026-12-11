<?php

namespace SilverShop\Invoicing;

use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RelationEditor;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\ORM\DB;

/**
 * Enriches SilverShop's TaxClass for the "Tax" editor under Shop settings: explains the rate is a decimal
 * fraction, adds a single "default for new products" flag, a Products grid, and percentage/label helpers.
 *
 * Since 1.4 a tax class also says what kind of VAT it is, for the text on documents (see Tax\VatCategory): standard (a
 * rate, or 0%), zero rate, exempt (with the reason that the document prints), or the margin scheme for second-hand goods
 * (documents show no VAT for it).
 *
 * @property bool $IsDefault
 * @property string $VatCategory
 * @property ?string $VatExemptionText
 * @property ?string $VatExemptionCode
 */
class TaxClassCMSExtension extends Extension
{
    private static array $db = [
        // The class pre-selected on new products (see ProductInvoiceExtension). Only one is kept default.
        'IsDefault' => 'Boolean',
        'VatCategory' => "Enum('standard,zero,exempt,margin','standard')",
        'VatExemptionText' => 'Varchar(255)',
        'VatExemptionCode' => 'Varchar(30)',
    ];

    public function updateFieldLabels(&$labels): void
    {
        $labels['VatCategory'] = _t(self::class . '.VAT_CATEGORY', 'Kind of VAT');
        $labels['VatExemptionText'] = _t(self::class . '.EXEMPTION_TEXT', 'Reason for the exemption');
        $labels['VatExemptionCode'] = _t(self::class . '.EXEMPTION_CODE', 'Exemption code (VATEX)');
    }

    public function updateCMSFields(FieldList $fields): void
    {
        $category = $fields->dataFieldByName('VatCategory');
        if ($category instanceof DropdownField) {
            $category->setSource(self::categories())->setDescription(_t(
                self::class . '.VAT_CATEGORY_NOTE',
                'For the text on invoices. Standard: the rate above (0% is the zero rate). Exempt: say why below. Margin '
                . 'scheme: second-hand goods, documents show no VAT for them.'
            ));
        }
        $fields->dataFieldByName('VatExemptionText')?->setDescription(_t(
            self::class . '.EXEMPTION_TEXT_NOTE',
            'Only for exempt: printed on the document, e.g. "Exempt from VAT, article 132(1)(i) Directive 2006/112/EC".'
        ));
        $fields->dataFieldByName('VatExemptionCode')?->setDescription(_t(
            self::class . '.EXEMPTION_CODE_NOTE',
            'Optional, for e-invoices: the code of the reason, e.g. VATEX-EU-132-1I.'
        ));

        $rate = $fields->dataFieldByName('Rate');
        if ($rate) {
            $rate->setDescription(_t(
                self::class . '.RATE_NOTE',
                'Enter as a decimal fraction: 0.21 = 21%, 0.09 = 9%, 0 = no tax.'
            ));
        }

        $title = $fields->dataFieldByName('Title');
        if ($title) {
            $title->setDescription(_t(
                self::class . '.TITLE_NOTE',
                'Shown on the product Tax-class dropdown, e.g. "Standard rate" or "Reduced rate — food".'
            ));
        }

        $fields->addFieldToTab('Root.Main', CheckboxField::create('IsDefault', _t(self::class . '.DEFAULT_FIELD', 'Default for new products'))
            ->setDescription(_t(
                self::class . '.DEFAULT_NOTE',
                'New products start with this tax class pre-selected. Only one class can be the default.'
            )));

        // Inside SiteConfig's nested edit form the scaffolder downgrades the Products has_many to a
        // load-everything token field (unusable with thousands of products) instead of the grid-on-a-tab
        // it produces at top level. Restore that: the same GridFieldConfig_RelationEditor scaffolding
        // would use, on a "Products" tab. (Products are normally assigned a class from their Pricing tab.)
        if ($fields->dataFieldByName('Products')) {
            $fields->removeByName('Products');
            $grid = GridField::create(
                'Products',
                _t(self::class . '.PRODUCTS', 'Products with this tax class'),
                $this->getOwner()->Products(),
                GridFieldConfig_RelationEditor::create()
            );
            $columns = $grid->getConfig()->getComponentByType(GridFieldDataColumns::class);
            if ($columns) {
                $columns->setDisplayFields([
                    'InternalItemID' => _t(self::class . '.COL_SKU', 'SKU'),
                    'Title' => _t(self::class . '.COL_PRODUCT', 'Product'),
                ]);
            }
            $fields->addFieldToTab('Root.Products', $grid);
        }
    }

    /**
     * Keep a single default: when this class is marked default, clear the flag on every other class.
     * Direct SQL so sibling writes don't recurse back into this hook.
     */
    protected function onAfterWrite(): void
    {
        $owner = $this->getOwner();
        if ($owner->IsDefault) {
            DB::prepared_query(
                'UPDATE "SilverShop_TaxClass" SET "IsDefault" = 0 WHERE "ID" != ? AND "IsDefault" = 1',
                [$owner->ID]
            );
        }
    }

    /**
     * A tax class that still has products assigned must not be deleted — that would silently strip the
     * rate from those products. Reassign them to another class first. (null = abstain, so admins can
     * otherwise delete unused classes.)
     */
    public function canDelete($member = null): ?bool
    {
        return $this->getOwner()->Products()->exists() ? false : null;
    }

    /**
     * The rate formatted as a percentage for the list view, e.g. 0.21 -> "21%".
     */
    public function getRatePercent(): string
    {
        $rate = (float) $this->getOwner()->Rate;
        return rtrim(rtrim(number_format($rate * 100, 2, '.', ''), '0'), '.') . '%';
    }

    /**
     * The kind of VAT, for the list view.
     */
    public function getVatCategoryLabel(): string
    {
        $categories = self::categories();

        return $categories[(string) $this->getOwner()->VatCategory] ?? $categories['standard'];
    }

    /**
     * @return array<string, string>
     */
    public static function categories(): array
    {
        return [
            'standard' => _t(self::class . '.CAT_STANDARD', 'Standard'),
            'zero' => _t(self::class . '.CAT_ZERO', 'Zero rate'),
            'exempt' => _t(self::class . '.CAT_EXEMPT', 'Exempt'),
            'margin' => _t(self::class . '.CAT_MARGIN', 'Margin scheme (second-hand goods)'),
        ];
    }

    /**
     * A tick / dash for the "Default" column of the list view.
     */
    public function getDefaultLabel(): string
    {
        return $this->getOwner()->IsDefault ? '✓' : '—';
    }
}
