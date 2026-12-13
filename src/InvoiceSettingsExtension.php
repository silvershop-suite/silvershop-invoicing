<?php

namespace SilverShop\Invoicing;

use SilverShop\Model\TaxClass;
use SilverStripe\AssetAdmin\Forms\UploadField;
use SilverStripe\Assets\Image;
use SilverStripe\Core\Convert;
use SilverStripe\Core\Extension;
use SilverStripe\Forms\CheckboxField;
use SilverStripe\Forms\DropdownField;
use SilverStripe\Forms\FieldList;
use SilverStripe\Forms\GridField\GridField;
use SilverStripe\Forms\GridField\GridFieldConfig_RecordEditor;
use SilverStripe\Forms\GridField\GridFieldDataColumns;
use SilverStripe\Forms\LiteralField;
use SilverStripe\Forms\NumericField;
use SilverStripe\Forms\TextareaField;
use SilverStripe\Forms\TextField;
use SilverStripe\ORM\FieldType\DBField;
use SilverStripe\ORM\FieldType\DBHTMLText;
use SilverStripe\i18n\i18n;

/**
 * Central invoice settings, stored on SiteConfig: seller identity (logo, name, address, VAT /
 * registration numbers), a document footer, and the PDF paper size (A4 default for EU, or US Letter).
 * Surfaced on every invoice / credit memo document via `$SiteConfig.*` template calls.
 *
 * @property string $InvoiceSellerName
 * @property string $InvoiceSellerAddress
 * @property string $InvoiceVatNumber
 * @property string $InvoiceRegistrationNumber
 * @property string $InvoiceFooterText
 * @property string $InvoicePaperSize
 * @property int    $InvoicePaymentDays
 * @property string $InvoicePaymentText
 * @property string $InvoiceSellerCountry
 * @property bool   $InvoiceSmallBusiness
 * @property string $InvoiceIssueOn
 * @property string $InvoiceLatePaymentRate
 * @property string $InvoiceEarlyPaymentTerms
 * @property string $InvoiceTaxNumber
 */
class InvoiceSettingsExtension extends Extension
{
    /** The lang namespace of the texts on documents. */
    private const DOCUMENT = 'SilverShop\\Invoicing\\Document';

    private static array $db = [
        'InvoiceSellerName' => 'Varchar(255)',
        'InvoiceSellerAddress' => 'Text',
        'InvoiceVatNumber' => 'Varchar(64)',
        'InvoiceRegistrationNumber' => 'Varchar(64)',
        'InvoiceFooterText' => 'Text',
        'InvoicePaperSize' => "Enum('A4,Letter','A4')",
        'InvoiceAutoOnCapture' => 'Boolean(1)',
        'InvoiceEmailOnIssue' => 'Boolean',
        'InvoiceUseCustomerLocale' => 'Boolean',
        'InvoicePaymentDays' => 'Int',
        'InvoicePaymentText' => 'Text',
        // The shop's country for the rules of its documents (CountryProfile), when silvershop-suite/store-profile has none.
        'InvoiceSellerCountry' => 'Varchar(2)',
        // The small business scheme (KOR in the Netherlands): documents show no VAT.
        'InvoiceSmallBusiness' => 'Boolean',
        // When an invoice is made by itself: placement (since 1.7), payment or dispatch. Empty: what the country profile says
        // (issue_on).
        'InvoiceIssueOn' => 'Varchar(16)',
        // Since 1.5. Payment terms that a country prints on invoices to businesses (the profile's business_notes; France).
        'InvoiceLatePaymentRate' => 'Varchar(100)',
        'InvoiceEarlyPaymentTerms' => 'Varchar(255)',
        // Since 1.5. The number at the tax office (Germany: Steuernummer), when silvershop-suite/store-profile has none.
        'InvoiceTaxNumber' => 'Varchar(64)',
    ];

    private static array $has_one = [
        'InvoiceLogo' => Image::class,
    ];

    private static array $owns = ['InvoiceLogo'];

    public function updateCMSFields(FieldList $fields): void
    {
        // Nest under SilverShop's central "Shop" settings tab (a sub-tab), falling back to a top-level
        // tab if SilverShop's ShopConfigExtension hasn't added the Shop tab.
        $tab = $fields->fieldByName('Root.Shop') ? 'Root.Shop.ShopTabs.Invoicing' : 'Root.Invoicing';

        // The seller identity (name, address, VAT, logo) comes from silvershop-suite/store-profile when it is
        // installed; otherwise these fields live here so invoicing works standalone.
        $identity = $this->usesStoreProfile()
            ? [
                LiteralField::create('SellerFromProfile', '<p class="message notice">' . _t(
                    self::class . '.SELLER_FROM_PROFILE',
                    'The legal name, address, country, VAT number, registration number and logo come from the '
                    . '<strong>Store profile</strong> tab.'
                ) . '</p>'),
            ]
            : [
                UploadField::create('InvoiceLogo', _t(self::class . '.LOGO', 'Logo'))
                    ->setFolderName('invoicing')
                    ->setAllowedFileCategories('image'),
                TextField::create('InvoiceSellerName', _t(self::class . '.SELLER_NAME', 'Seller name'))
                    ->setDescription(_t(self::class . '.SELLER_NAME_DESC', 'Shown as the sender. Defaults to the site title when empty.')),
                TextareaField::create('InvoiceSellerAddress', _t(self::class . '.SELLER_ADDRESS', 'Seller address')),
                DropdownField::create('InvoiceSellerCountry', _t(self::class . '.SELLER_COUNTRY', 'Country'), self::countries())
                    ->setEmptyString(_t(self::class . '.SELLER_COUNTRY_NONE', '(not set: no country rules)'))
                    ->setDescription(_t(
                        self::class . '.SELLER_COUNTRY_DESC',
                        'The rules for documents of this country: VAT on shipping, unit prices, required details.'
                    )),
                TextField::create('InvoiceVatNumber', _t(self::class . '.VAT_NUMBER', 'VAT number')),
                TextField::create('InvoiceTaxNumber', _t(self::class . '.TAX_NUMBER', 'Tax number'))
                    ->setDescription(_t(
                        self::class . '.TAX_NUMBER_DESC',
                        'The number at the tax office (Germany: Steuernummer). Printed on documents when filled in; in Germany it '
                        . 'can take the place of the VAT number.'
                    )),
            ];

        $fields->addFieldsToTab($tab, array_merge([
            DropdownField::create('InvoicePaperSize', _t(self::class . '.PAPER_SIZE', 'PDF paper size'), [
                'A4' => 'A4',
                'Letter' => _t(self::class . '.PAPER_LETTER', 'Letter (US)'),
            ])
                ->setDescription(_t(self::class . '.PAPER_SIZE_DESC', 'A4 is the European standard; Letter is US.')),
        ], $identity, [
            TextField::create('InvoiceRegistrationNumber', _t(self::class . '.REG_NUMBER', 'Registration / company no.'))
                ->setDescription($this->usesStoreProfile() && $this->getOwner()->hasField('RegistrationNumber')
                    ? _t(self::class . '.REG_NUMBER_FALLBACK', 'Only printed when the store profile has no registration number.')
                    : ''),
            CheckboxField::create('InvoiceSmallBusiness', _t(self::class . '.SMALL_BUSINESS', 'Small business scheme'))
                ->setDescription(_t(
                    self::class . '.SMALL_BUSINESS_DESC',
                    'On: invoices and credit memos show no VAT, and say why. Set the rate of your tax classes to 0% too.'
                )),
            NumericField::create('InvoicePaymentDays', _t(self::class . '.PAYMENT_DAYS', 'Days to pay'))
                ->setDescription(_t(self::class . '.PAYMENT_DAYS_DESC', 'Only on an invoice that is not paid yet: prints the last day to pay. 0 prints no date.')),
            TextareaField::create('InvoicePaymentText', _t(self::class . '.PAYMENT_TEXT', 'How to pay'))
                ->setDescription(_t(self::class . '.PAYMENT_TEXT_DESC', 'Only on an invoice that is not paid yet, such as the bank account and what to mention.')),
            ...$this->paymentTermFields(),
            TextareaField::create('InvoiceFooterText', _t(self::class . '.FOOTER_TEXT', 'Document footer text'))
                ->setDescription(_t(self::class . '.FOOTER_TEXT_DESC', 'Payment terms / thank-you note printed at the bottom of every document.')),
            CheckboxField::create('InvoiceAutoOnCapture', _t(self::class . '.AUTO_ON_CAPTURE', 'Create and issue invoices automatically'))
                ->setDescription(_t(self::class . '.AUTO_ON_CAPTURE_DESC', 'On: an order gets a finalised invoice by itself, at the moment chosen below. Later payments are counted on it. When an order that isn\'t paid is cancelled, its invoice is cancelled with a credit memo. Off: staff create invoices by hand (as drafts) from each order.')),
            $this->issueOnField(),
            CheckboxField::create('InvoiceEmailOnIssue', _t(self::class . '.EMAIL_ON_ISSUE', 'Email the invoice to the customer when it is issued'))
                ->setDescription(_t(self::class . '.EMAIL_ON_ISSUE_DESC', 'Emails the PDF to the order email when an invoice is issued by itself. You can also email by hand from each document.')),
            CheckboxField::create('InvoiceUseCustomerLocale', _t(self::class . '.USE_CUSTOMER_LOCALE', 'Issue documents in the customer\'s language'))
                ->setDescription(_t(self::class . '.USE_CUSTOMER_LOCALE_DESC', 'On: each invoice / credit memo is written and rendered in the order\'s locale (falling back to the shop language). Off: all documents use the shop language.')),
        ]));
        $fields->findOrMakeTab($tab)->setTitle(_t(self::class . '.TAB_INVOICING', 'Invoicing'));

        // Tax classes: a small editor under Shop settings. They rarely change, so this lives here rather
        // than in a top-level ModelAdmin. SilverShop core ships no admin for them at all.
        $taxTab = $fields->fieldByName('Root.Shop') ? 'Root.Shop.ShopTabs.Tax' : 'Root.Tax';
        $taxGrid = GridField::create('ShopTaxClasses', _t(self::class . '.TAX_CLASSES', 'Tax classes'), TaxClass::get(), GridFieldConfig_RecordEditor::create());
        $taxColumns = $taxGrid->getConfig()->getComponentByType(GridFieldDataColumns::class);
        if ($taxColumns) {
            // Rate as a percentage (not the raw fraction) + which class is the default for new products.
            $taxColumns->setDisplayFields([
                'Title' => _t(self::class . '.COL_TITLE', 'Title'),
                'RatePercent' => _t(self::class . '.COL_RATE', 'Rate'),
                'VatCategoryLabel' => _t(self::class . '.COL_KIND', 'Kind'),
                'DefaultLabel' => _t(self::class . '.COL_DEFAULT', 'Default'),
            ]);
        }
        $fields->addFieldsToTab($taxTab, [
            $taxGrid,
            LiteralField::create(
                'TaxClassesNote',
                '<p class="message notice" style="display:flex;align-items:flex-start;gap:.5em">'
                . '<span class="font-icon-info-circled" aria-hidden="true"></span><span>'
                . _t(
                    self::class . '.TAX_CLASSES_NOTE',
                    'A tax class sets a VAT rate (e.g. 21% standard, 9% food). Assign one to a product on its '
                    . '<strong>Pricing</strong> tab; invoices and credit memos then show a VAT line per rate.'
                )
                . '</span></p>'
            ),
        ]);
        $fields->findOrMakeTab($taxTab)->setTitle(_t(self::class . '.TAB_TAX', 'Tax'));
    }

    /**
     * The payment terms that the country prints on invoices to businesses: only when its profile has such texts, or when they are
     * filled in.
     *
     * @return list<TextField>
     */
    private function paymentTermFields(): array
    {
        $owner = $this->getOwner();
        $isUsed = (bool) CountryProfile::current()->enabled('business_notes')
            || trim((string) $owner->InvoiceLatePaymentRate . $owner->InvoiceEarlyPaymentTerms) !== '';
        if (!$isUsed) {
            return [];
        }

        return [
            TextField::create('InvoiceLatePaymentRate', _t(self::class . '.LATE_RATE', 'Late payment interest'))
                ->setDescription(_t(
                    self::class . '.LATE_RATE_DESC',
                    'On invoices to businesses, where the country asks for it (France). Empty: the rate of the law.'
                )),
            TextField::create('InvoiceEarlyPaymentTerms', _t(self::class . '.EARLY_TERMS', 'Discount for early payment'))
                ->setDescription(_t(
                    self::class . '.EARLY_TERMS_DESC',
                    'On invoices to businesses, where the country asks for it (France). Empty: none.'
                )),
        ];
    }

    /**
     * When an invoice is made by itself: when the order is placed, at payment or when the order is sent. Empty follows the
     * country profile.
     */
    private function issueOnField(): DropdownField
    {
        $moments = self::issueMoments();
        $default = $moments[CountryProfile::current()->profileIssueOn()] ?? '';

        return DropdownField::create('InvoiceIssueOn', _t(self::class . '.ISSUE_ON', 'When the invoice is made'), [
            'placement' => $moments['placement'],
            'payment' => $moments['payment'],
            'dispatch' => $moments['dispatch'],
        ])
            ->setEmptyString(_t(self::class . '.ISSUE_ON_DEFAULT', 'Default of the country: {moment}', [
                'moment' => mb_strtolower(mb_substr($default, 0, 1)) . mb_substr($default, 1),
            ]))
            ->setDescription(_t(
                self::class . '.ISSUE_ON_DESC',
                'Only when invoices are made by themselves (above). When the order is placed: also orders that are not paid yet, such as a bank transfer. When the order is sent: an order with nothing to send, such as a download, is invoiced at payment.'
            ));
    }

    /**
     * @return array<string, string> issue_on => label
     */
    public static function issueMoments(): array
    {
        return [
            'placement' => _t(self::class . '.ISSUE_ON_PLACEMENT', 'When the order is placed'),
            'payment' => _t(self::class . '.ISSUE_ON_PAYMENT', 'When the payment is received'),
            'dispatch' => _t(self::class . '.ISSUE_ON_DISPATCH', 'When the order is sent'),
            'manual' => _t(self::class . '.ISSUE_ON_MANUAL', 'Only by hand'),
        ];
    }

    /**
     * Whether silvershop-suite/store-profile is installed (its SiteConfig extension is present).
     */
    private function usesStoreProfile(): bool
    {
        return $this->getOwner()->hasMethod('StoreProfileName');
    }

    /**
     * The name of the seller as a document prints it first: the legal name. From the central store profile when installed
     * (its legal name, else its shop name), else our own field, else the site title.
     *
     * Since version 1.4 the legal name comes first: an invoice needs it (article 226(5) of Directive 2006/112/EC), a trade
     * name only counts when it is registered. {@link InvoiceTradingName()} gives the shop name next to it.
     */
    public function InvoiceSellerNameOrDefault(): string
    {
        $owner = $this->getOwner();
        if ($this->usesStoreProfile()) {
            $name = (string) ($owner->getField('LegalName') ?: $owner->StoreProfileName());
            if ($name !== '') {
                return $name;
            }
        }

        return (string) ($owner->InvoiceSellerName ?: $owner->Title);
    }

    /**
     * The legal name only, without the site title: empty when it isn't filled in.
     */
    public function InvoiceSellerLegalName(): string
    {
        $owner = $this->getOwner();

        return trim((string) ($this->usesStoreProfile() ? $owner->getField('LegalName') : $owner->InvoiceSellerName));
    }

    /**
     * The shop name, when it is not the legal name: a document prints it as "trading as". Empty otherwise.
     */
    public function InvoiceTradingName(): string
    {
        $owner = $this->getOwner();
        if (!$this->usesStoreProfile()) {
            return '';
        }
        $legal = trim((string) $owner->getField('LegalName'));
        $shop = trim((string) $owner->getField('ShopName'));

        return $legal !== '' && $shop !== '' && mb_strtolower($shop) !== mb_strtolower($legal) ? $shop : '';
    }

    public function InvoiceSellerHasAddress(): bool
    {
        $owner = $this->getOwner();
        if ($this->usesStoreProfile() && call_user_func([$owner, 'hasStoreAddress'])) {
            return true;
        }

        return trim((string) $owner->InvoiceSellerAddress) !== '';
    }

    /**
     * The registration number at the chamber of commerce (KVK, KBO, HRB): from the store profile when it has one, else our own.
     */
    public function InvoiceRegistrationNumberOrDefault(): string
    {
        $owner = $this->getOwner();
        $own = (string) ($this->usesStoreProfile() && $owner->hasField('RegistrationNumber') ? $owner->getField('RegistrationNumber') : '');

        return trim($own) !== '' ? trim($own) : trim((string) $owner->InvoiceRegistrationNumber);
    }

    /**
     * Its label on a document: of the country profile ("KVK" in the Netherlands), else of the store profile, else "Reg.".
     */
    public function InvoiceRegistrationLabel(): string
    {
        $owner = $this->getOwner();
        $label = CountryProfile::text((string) CountryProfile::current()->get('registration_label', ''));
        if ($label === '' && $this->usesStoreProfile() && $owner->hasMethod('StoreRegistrationLabel')) {
            $label = (string) call_user_func([$owner, 'StoreRegistrationLabel'], true);
        }

        return $label !== '' ? $label : _t('SilverShop\\Invoicing\\Document.REG', 'Reg.');
    }

    /**
     * The company details of the store profile (silvershop-suite/store-profile 1.3) that are filled in, as one line for the
     * foot of a document, with the labels of the country: "GmbH · Sitz: München · Registergericht: Amtsgericht München ·
     * Geschäftsführer: Erika Muster". The legal form only when the legal name doesn't already say it. Empty without them.
     */
    public function InvoiceCompanyDetails(): string
    {
        $owner = $this->getOwner();
        if (!$owner->hasMethod('StoreCompanyDetails')) {
            return '';
        }
        $details = (array) call_user_func([$owner, 'StoreCompanyDetails']);
        $profile = CountryProfile::current();
        $parts = [];
        $form = (string) ($details['LegalForm'] ?? '');
        if ($form !== '' && !self::nameHasForm($this->InvoiceSellerNameOrDefault(), $form)) {
            $parts[] = $form;
        }
        if (isset($details['RegisteredOffice'])) {
            $parts[] = _t(self::DOCUMENT . '.COMPANY_SEAT', 'Registered office: {seat}', ['seat' => $details['RegisteredOffice']]);
        }
        if (isset($details['RegisterCourt'])) {
            $court = (string) $details['RegisterCourt'];
            $label = CountryProfile::text((string) $profile->get('register_court_label', ''), ['court' => $court]);
            $parts[] = match (true) {
                $label === '' => $court,
                str_contains($label, $court) => $label,
                default => $label . ' ' . $court,
            };
        }
        if (isset($details['Directors'])) {
            $parts[] = _t(self::DOCUMENT . '.COMPANY_DIRECTORS', 'Managing directors: {names}', ['names' => $details['Directors']]);
        }
        if (isset($details['ShareCapital'])) {
            $parts[] = _t(self::DOCUMENT . '.COMPANY_CAPITAL', 'Share capital: {capital}', ['capital' => $details['ShareCapital']]);
        }
        if (isset($details['BankAccount'])) {
            $parts[] = _t(self::DOCUMENT . '.COMPANY_BANK', 'Bank account: {account}', ['account' => $details['BankAccount']]);
        }

        return implode(' · ', $parts);
    }

    /**
     * Whether a legal name already has its legal form as a word of its own ("Example GmbH", "Voorbeeld B.V." for BV).
     */
    private static function nameHasForm(string $name, string $form): bool
    {
        $plain = static fn (string $text): string => str_replace('.', '', mb_strtolower(trim($text)));
        $form = $plain($form);

        return $form !== '' && (bool) preg_match('/(^|[^\\p{L}])' . preg_quote($form, '/') . '($|[^\\p{L}])/u', $plain($name));
    }

    /**
     * The number at the tax office (Germany: Steuernummer): of the store profile (1.3) when it has one, else our own. Empty when
     * neither is filled in.
     */
    public function InvoiceTaxNumberOrDefault(): string
    {
        $owner = $this->getOwner();
        $own = $this->usesStoreProfile() && $owner->hasField('TaxNumber') ? trim((string) $owner->getField('TaxNumber')) : '';

        return $own !== '' ? $own : trim((string) $owner->InvoiceTaxNumber);
    }

    /**
     * Its label on a document: of the country profile ("Steuernummer" in Germany), else "Tax number".
     */
    public function InvoiceTaxNumberLabel(): string
    {
        $label = CountryProfile::text((string) CountryProfile::current()->get('tax_number_label', ''));

        return $label !== '' ? $label : _t(self::DOCUMENT . '.TAX_NUMBER', 'Tax number');
    }

    /**
     * VAT number: the central store profile when installed, else our own field.
     */
    public function InvoiceVatNumberOrDefault(): string
    {
        $owner = $this->getOwner();
        if ($this->usesStoreProfile() && $owner->VatNumber) {
            return (string) $owner->VatNumber;
        }

        return (string) $owner->InvoiceVatNumber;
    }

    /**
     * PDF paper size, guaranteed to be a supported value (defaults to A4).
     */
    public function InvoicePaperSizeOrDefault(): string
    {
        $size = (string) $this->getOwner()->InvoicePaperSize;

        return in_array($size, ['A4', 'Letter'], true) ? $size : 'A4';
    }

    /**
     * The logo as an inline data-URI <img> (scaled down), so it renders in both the browser and in
     * dompdf (which has remote fetching disabled). Empty when no logo is set.
     */
    public function InvoiceLogoImageTag(): DBHTMLText
    {
        $empty = DBField::create_field('HTMLFragment', '');
        $owner = $this->getOwner();
        $storeLogo = $this->usesStoreProfile() ? $owner->Logo() : null;
        $logo = ($storeLogo && $storeLogo->exists()) ? $storeLogo : $owner->InvoiceLogo();
        if (!$logo || !$logo->exists()) {
            return $empty;
        }

        try {
            $scaled = $logo->ScaleMaxWidth(260) ?: $logo;
            $data = $scaled->getString();
            if (!$data) {
                return $empty;
            }

            return DBField::create_field('HTMLFragment', sprintf(
                '<img class="brand__logo" src="data:%s;base64,%s" alt="%s" />',
                $scaled->getMimeType(),
                base64_encode($data),
                Convert::raw2att($this->InvoiceSellerNameOrDefault())
            ));
        } catch (\Throwable $e) {
            return $empty;
        }
    }

    public function InvoiceSellerAddressHTML(): DBHTMLText
    {
        $owner = $this->getOwner();
        if ($this->usesStoreProfile() && $owner->hasStoreAddress()) {
            return DBField::create_field('HTMLFragment', $owner->StoreFormattedAddress(true));
        }

        return $this->multilineToHtml((string) $owner->InvoiceSellerAddress);
    }

    public function InvoiceFooterTextHTML(): DBHTMLText
    {
        return $this->multilineToHtml((string) $this->getOwner()->InvoiceFooterText);
    }

    public function InvoicePaymentTextHTML(): DBHTMLText
    {
        return $this->multilineToHtml((string) $this->getOwner()->InvoicePaymentText);
    }

    /**
     * @return array<string, string> ISO code => name
     */
    private static function countries(): array
    {
        $options = [];
        foreach (i18n::getData()->getCountries() as $code => $name) {
            $options[strtoupper((string) $code)] = (string) $name;
        }
        asort($options);

        return $options;
    }

    private function multilineToHtml(string $text): DBHTMLText
    {
        $safe = nl2br(Convert::raw2xml(trim($text)), false);

        return DBField::create_field('HTMLFragment', $safe);
    }
}
