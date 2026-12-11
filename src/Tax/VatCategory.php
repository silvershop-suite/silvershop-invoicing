<?php

namespace SilverShop\Invoicing\Tax;

use SilverShop\Invoicing\CountryProfile;

/**
 * The VAT category of a line: the codes of the European standard for e-invoices (EN 16931, code list UNCL5305), which Peppol
 * and the national formats use as well. A line without a category is read as before: with a rate it is taxed, without one it
 * has no VAT.
 *
 * Each category has a text that an invoice needs (article 226 of Directive 2006/112/EC, points 11, 11a and 14). The texts are in
 * the lang files, `SilverShop\Invoicing\VatCategory.<code>`, and a country profile can name other keys (`category_texts`).
 */
final class VatCategory
{
    /** Taxed at a rate above zero. */
    public const STANDARD = 'S';

    /** Taxed at 0%. */
    public const ZERO = 'Z';

    /** Exempt, with the reason in the exemption text. Also the small business scheme. */
    public const EXEMPT = 'E';

    /** Reverse charge: the customer accounts for the VAT (services to a business in another EU country, article 196). */
    public const REVERSE_CHARGE = 'AE';

    /** Intra-Community supply of goods (article 138). */
    public const INTRA_COMMUNITY = 'K';

    /** Export of goods outside the EU (article 146). */
    public const EXPORT = 'G';

    /** Outside the scope of VAT. */
    public const OUTSIDE_SCOPE = 'O';

    /**
     * Margin scheme for second-hand goods (articles 311-325). UNCL5305 code F. Peppol's subset has no code of its own for it:
     * an exporter writes E with exemption code VATEX-EU-F.
     */
    public const MARGIN = 'F';

    /** The categories in which the customer accounts for the VAT, so a shop with prices with VAT takes it out of the price. */
    public const REVERSED = [self::INTRA_COMMUNITY, self::REVERSE_CHARGE];

    /** The order of the rows in a VAT table, after the rates. */
    public const ORDER = [self::ZERO, self::EXEMPT, self::INTRA_COMMUNITY, self::REVERSE_CHARGE, self::EXPORT, self::OUTSIDE_SCOPE,
        self::MARGIN];

    /** The exemption reason codes of the VATEX list, where one exists. */
    public const EXEMPTION_CODES = [
        self::REVERSE_CHARGE => 'VATEX-EU-AE',
        self::INTRA_COMMUNITY => 'VATEX-EU-IC',
        self::EXPORT => 'VATEX-EU-G',
        self::OUTSIDE_SCOPE => 'VATEX-EU-O',
        self::MARGIN => 'VATEX-EU-F',
    ];

    /** The values of TaxClass.VatCategory (silvershop-suite/invoicing) and the category each gives. */
    public const OF_TAX_CLASS = [
        'standard' => self::STANDARD,
        'zero' => self::ZERO,
        'exempt' => self::EXEMPT,
        'margin' => self::MARGIN,
    ];

    /**
     * Whether VAT is charged on a line of this category.
     */
    public static function isCharged(?string $category, float $rate): bool
    {
        return ($category === null || $category === '' || $category === self::STANDARD) && $rate > 0;
    }

    /**
     * The text for a category, in the language that is active: "Intra-Community supply, article 138(1) …".
     */
    public static function text(string $category, ?CountryProfile $profile = null): string
    {
        $profile ??= CountryProfile::current();
        $keys = (array) $profile->get('category_texts');
        $key = (string) ($keys[$category] ?? '') ?: 'SilverShop\\Invoicing\\VatCategory.' . $category;

        return _t($key, self::DEFAULTS[$category] ?? $category);
    }

    /**
     * The text of the small business scheme of the country (KOR in the Netherlands).
     */
    public static function smallBusinessText(?CountryProfile $profile = null): string
    {
        $profile ??= CountryProfile::current();
        $key = (string) $profile->get('small_business_text') ?: 'SilverShop\\Invoicing\\VatCategory.SMALL_BUSINESS';

        return _t($key, self::DEFAULTS['SMALL_BUSINESS']);
    }

    /** English defaults, also in lang/en.yml. */
    private const DEFAULTS = [
        self::STANDARD => 'VAT',
        self::ZERO => '0%',
        self::EXEMPT => 'Exempt from VAT',
        self::REVERSE_CHARGE => 'Reverse charge',
        self::INTRA_COMMUNITY => 'Intra-Community supply, article 138(1) Directive 2006/112/EC',
        self::EXPORT => 'Export, 0% (article 146 Directive 2006/112/EC)',
        self::OUTSIDE_SCOPE => 'Outside the scope of VAT',
        self::MARGIN => 'Margin scheme: second-hand goods',
        'SMALL_BUSINESS' => 'Exempt from VAT: small business scheme',
    ];
}
