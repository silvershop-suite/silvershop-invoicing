<?php

namespace SilverShop\Invoicing\Tests;

use PHPUnit\Framework\Attributes\DataProvider;
use SilverShop\Invoicing\CountryProfile;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemoLine;
use SilverShop\Invoicing\ShopInvoiceLine;
use SilverShop\Invoicing\Tax\VatCategory;
use SilverShop\Model\TaxClass;
use SilverStripe\Core\Config\Config;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The profiles of Belgium, Germany, France, Luxembourg and Austria (since 1.5), in _config/profiles.yml, with the law behind each
 * rule in its comments.
 */
class CountryProfilesTest extends SapphireTest
{
    use CountryTestHelpers;

    protected $usesDatabase = true;

    protected static $extra_dataobjects = [
        ExclusiveTaxTestModifier::class,
        NamedTestModifier::class,
        TestDetailedOrderItem::class,
    ];

    protected static $required_extensions = [
        ShopInvoiceLine::class => [RatedCostTestExtension::class],
        ShopCreditMemoLine::class => [RatedCostTestExtension::class],
    ];

    /**
     * What each profile says, and that the Netherlands, the EU default and the generic profile are as they were.
     */
    public function testTheProfiles(): void
    {
        $expect = [
            // name, required seller fields, supply date, deadline, retention, rounding, small business text
            'BE' => ['BE', ['LegalName', 'Address', 'VatNumber', 'RegistrationNumber'], 'when_different', 'next_month_15', 10],
            'DE' => ['DE', ['LegalName', 'Address', 'VatNumber'], 'always', 'months_6', 8],
            'FR' => ['FR', ['LegalName', 'Address', 'VatNumber', 'RegistrationNumber'], 'always', 'days_0', 10],
            'LU' => ['LU', ['LegalName', 'Address', 'VatNumber'], 'when_different', 'next_month_15', 10],
            'AT' => ['AT', ['LegalName', 'Address', 'VatNumber'], 'always', 'months_6', 7],
            'NL' => ['NL', ['LegalName', 'Address', 'VatNumber', 'RegistrationNumber'], 'when_different', 'next_month_15', 7],
            'IT' => ['eu', ['LegalName', 'Address', 'VatNumber'], 'when_different', '', 10],
            'US' => ['generic', [], 'when_different', '', 0],
        ];
        foreach ($expect as $country => [$name, $required, $supply, $deadline, $years]) {
            $profile = CountryProfile::forCountry($country);
            $this->assertSame($name, $profile->name(), $country);
            $this->assertSame($required, $profile->enabled('required_seller_fields'), $country);
            $this->assertSame($supply, $profile->get('supply_date'), $country);
            $this->assertSame($supply === 'always', $profile->showsSupplyDateAlways(), $country);
            $this->assertSame($deadline, (string) $profile->get('invoice_deadline'), $country);
            $this->assertSame($years, $profile->retentionYears(), $country);
            $this->assertFalse($profile->roundsVatPerLine(), $country);
            $this->assertSame(1, $profile->numberYearStartMonth(), $country);
            $this->assertSame($country === 'US' ? 'none' : 'follow_goods', $profile->get('ancillary_vat'), $country);
        }

        // The Netherlands as in version 1.4.
        $nl = CountryProfile::forCountry('NL');
        $this->assertSame('KVK', $nl->get('registration_label'));
        $this->assertSame('net_for_business', $nl->unitPriceDisplay());
        $this->assertSame(['1a', '1b', '1c', '1e', '3a', '3b'], array_keys($nl->get('vat_return_boxes')));
        $this->assertSame([], $nl->enabled('business_notes'));
        $this->assertSame([], $nl->enabled('credit_memo_notes'));
        $this->assertSame([], $nl->enabled('recommended_seller_fields'));
        $this->assertSame(0.0, (float) $nl->get('buyer_vat_threshold'));
        $this->assertFalse((bool) $nl->get('tax_number_instead_of_vat'));
        $this->assertSame(['from' => '', 'text' => ''], $nl->get('domestic_business_einvoice'));
        $this->assertSame('both', CountryProfile::forCountry('BE')->unitPriceDisplay());
        $this->assertSame('2026-01-01', CountryProfile::forCountry('BE')->get('domestic_business_einvoice')['from']);
        $this->assertTrue((bool) CountryProfile::forCountry('DE')->get('tax_number_instead_of_vat'));
        $this->assertFalse((bool) CountryProfile::forCountry('AT')->get('tax_number_instead_of_vat'));
        $this->assertSame(10000.0, (float) CountryProfile::forCountry('AT')->get('buyer_vat_threshold'));
    }

    public function testInvoiceDeadlines(): void
    {
        $this->assertSame('2027-01-15', CountryProfile::forCountry('BE')->invoiceDeadline('2026-12-10'));
        $this->assertSame('2027-06-10', CountryProfile::forCountry('DE')->invoiceDeadline('2026-12-10'));
        $this->assertSame('2026-12-10', CountryProfile::forCountry('FR')->invoiceDeadline('2026-12-10'));
        $this->assertSame('2027-01-15', CountryProfile::forCountry('LU')->invoiceDeadline('2026-12-10'));
        $this->assertSame('2027-06-10', CountryProfile::forCountry('AT')->invoiceDeadline('2026-12-10'));
        $this->assertNull(CountryProfile::forCountry('US')->invoiceDeadline('2026-12-10'));
    }

    /**
     * A label is a text ("KVK") or, since 1.5, a lang key: Belgium has three languages.
     */
    public function testLabelsAreTextsOrLangKeys(): void
    {
        $this->countryShop('BE');
        $config = SiteConfig::current_site_config();
        $this->assertSame('Enterprise number', $config->InvoiceRegistrationLabel());
        $this->inLanguage('nl_NL');
        $this->assertSame('Ondernemingsnummer', $config->InvoiceRegistrationLabel());
        $this->inLanguage('fr_FR');
        $this->assertSame("Numéro d'entreprise", $config->InvoiceRegistrationLabel());
        $this->assertSame('RPM Antwerpen', CountryProfile::text('SilverShop\\Invoicing\\CountryText.BE_REGISTER', ['court' => 'Antwerpen']));
        $this->inLanguage('en_US');

        // A text is itself, also with dots or spaces.
        $this->assertSame('KVK', CountryProfile::text('KVK'));
        $this->assertSame('R.C.S. Luxembourg', CountryProfile::text('R.C.S. Luxembourg'));
        $this->assertSame('RCS Lyon', CountryProfile::text('RCS {court}', ['court' => 'Lyon']));
        $this->countryShop('LU');
        $this->assertSame('R.C.S. Luxembourg', SiteConfig::current_site_config()->InvoiceRegistrationLabel());
        $this->countryShop('NL');
        $this->assertSame('KVK', SiteConfig::current_site_config()->InvoiceRegistrationLabel());
    }

    /**
     * @return array<string, list<mixed>> country, goods, shipping, rows of the invoice, what is credited, rows of the credit memo
     */
    public static function salesPerCountry(): array
    {
        return [
            'Belgium 6% and 21%' => ['BE', ['Coffee' => [12.50, 2, 0.06], 'Mug' => [9.95, 3, 0.21]], 6.95, [
                '6%' => ['26.58', '1.59'],
                '21%' => ['27.79', '5.84'],
                '=' => ['54.37', '7.43'],
            ], 'Mug', ['21%' => ['8.22', '1.73'], '=' => ['8.22', '1.73']]],
            'Germany 7% and 19%' => ['DE', ['Coffee' => [8.99, 2, 0.07], 'Mug' => [12.90, 1, 0.19]], 4.90, [
                '7%' => ['19.47', '1.36'],
                '19%' => ['12.56', '2.39'],
                '=' => ['32.03', '3.75'],
            ], 'Mug', ['19%' => ['10.84', '2.06'], '=' => ['10.84', '2.06']]],
            'France 5.5% and 20%' => ['FR', ['Coffee' => [7.50, 2, 0.055], 'Mug' => [14.00, 2, 0.20]], 5.90, [
                '5.5%' => ['16.17', '0.89'],
                '20%' => ['26.53', '5.31'],
                '=' => ['42.70', '6.20'],
            ], 'Mug', ['20%' => ['11.67', '2.33'], '=' => ['11.67', '2.33']]],
            'Luxembourg 3% and 17%' => ['LU', ['Coffee' => [9.00, 2, 0.03], 'Mug' => [11.70, 1, 0.17]], 5.00, [
                '3%' => ['20.42', '0.61'],
                '17%' => ['11.68', '1.99'],
                '=' => ['32.10', '2.60'],
            ], 'Mug', ['17%' => ['10.00', '1.70'], '=' => ['10.00', '1.70']]],
            'Austria 10% and 20%' => ['AT', ['Coffee' => [9.90, 2, 0.10], 'Mug' => [12.00, 1, 0.20]], 5.90, [
                '10%' => ['21.34', '2.13'],
                '20%' => ['11.86', '2.37'],
                '=' => ['33.20', '4.50'],
            ], 'Mug', ['20%' => ['10.00', '2.00'], '=' => ['10.00', '2.00']]],
        ];
    }

    /**
     * Per country: a consumer and a business buy coffee and mugs at the two rates of the country, with shipping that follows the
     * goods; then a credit memo for one mug. Exact cents, worked out by hand: the shipping is divided over the rates in
     * proportion to the goods, the VAT rounded once per rate (half up).
     *
     * @param array<string, array{float, int, float}> $goods
     * @param array<string, array{string, string}> $rows
     * @param array<string, array{string, string}> $memoRows
     */
    #[DataProvider('salesPerCountry')]
    public function testExactCentsPerCountry(string $country, array $goods, float $shipping, array $rows, string $credit, array $memoRows): void
    {
        $this->countryShop($country);
        $total = 0.0;
        foreach ($goods as [$price, $quantity]) {
            $total += round($price * $quantity, 2);
        }

        $consumer = InvoiceService::invoiceForOrder($this->withAddress($this->sale($goods, ['Shipping' => $shipping]), $country));
        $this->assertTrue($consumer->isIssued(), (string) $consumer->IssueProblem);
        $this->assertSame(round($total + $shipping, 2), (float) $consumer->Total);
        $this->assertSame($rows, $this->rowsOf($consumer));
        // Belgium: the unit price without VAT on every invoice, KB nr. 1 art. 5 §1, 8°.
        $this->assertSame($country === 'BE' ? 'both' : 'gross', $consumer->UnitPriceColumns());

        $order = $this->withAddress($this->sale($goods, ['Shipping' => $shipping]), $country, 'Kunde SARL');
        $business = InvoiceService::invoiceForOrder($order);
        $this->assertTrue($business->isIssued(), (string) $business->IssueProblem);
        $this->assertSame($rows, $this->rowsOf($business));
        $this->assertSame($country === 'BE' ? 'both' : 'net', $business->UnitPriceColumns(), 'the unit price without VAT for a business');
        $summary = [];
        foreach ($rows as $label => [, $vat]) {
            if ($label !== '=') {
                $summary['VAT ' . $label] = $vat;
            }
        }
        $this->assertSame($summary, $this->summaryOf($business), 'the VAT summary that the reports count');

        $memo = $this->creditOne($business, $credit);
        $this->assertSame($memoRows, $this->rowsOf($memo));
    }

    /**
     * Rounding per line instead of once per rate (`vat_rounding: per_line`): the same amounts, the VAT can differ by a cent.
     */
    public function testVatRoundedPerLine(): void
    {
        $this->countryShop('BE');
        Config::modify()->merge(CountryProfile::class, 'profiles', ['BE' => ['vat_rounding' => 'per_line']]);
        $invoice = InvoiceService::invoiceForOrder($this->withAddress(
            $this->sale(['Coffee' => [12.50, 2, 0.06], 'Mug' => [9.95, 3, 0.21]], ['Shipping' => 6.95]),
            'BE'
        ));
        // Per rate it is 26.58 + 1.59: the coffee 25.00 has 1.42 and its part of the shipping (3.17) 0.18, together 1.60.
        $this->assertSame([
            '6%' => ['26.57', '1.60'],
            '21%' => ['27.79', '5.84'],
            '=' => ['54.36', '7.44'],
        ], $this->rowsOf($invoice));
        $this->assertSame(['VAT 6%' => '1.60', 'VAT 21%' => '5.84'], $this->summaryOf($invoice));

        // Three lines of 0.03 with 21%: 0.01 each, 0.03 together; per rate it is 0.02.
        $lines = $this->sale(['A' => [0.03, 1, 0.21], 'B' => [0.03, 1, 0.21], 'C' => [0.03, 1, 0.21]]);
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($lines, 'BE'));
        $this->assertSame(['21%' => ['0.06', '0.03'], '=' => ['0.06', '0.03']], $this->rowsOf($invoice));
        Config::modify()->merge(CountryProfile::class, 'profiles', ['BE' => ['vat_rounding' => 'per_rate']]);
        $lines = $this->sale(['D' => [0.03, 1, 0.21], 'E' => [0.03, 1, 0.21], 'F' => [0.03, 1, 0.21]]);
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($lines, 'BE'));
        $this->assertSame(['21%' => ['0.07', '0.02'], '=' => ['0.07', '0.02']], $this->rowsOf($invoice));
    }

    /**
     * Germany and Austria: the date of supply on every invoice, also when it is the date of the invoice (§14(4) Nr 6 UStG; §11(1)
     * Z 3 lit d UStG). The Netherlands and Belgium only when it is another date.
     */
    public function testDateOfSupplyOnEveryInvoice(): void
    {
        foreach (['DE' => true, 'AT' => true, 'FR' => true, 'BE' => false, 'LU' => false, 'NL' => false] as $country => $isPrinted) {
            $this->countryShop($country);
            $order = $this->withAddress($this->mugs(), $country);
            $this->purchase($order, 50);
            [$invoice] = $this->invoices($order);
            $this->assertTrue($invoice->isIssued(), $country . ': ' . $invoice->IssueProblem);
            $this->assertSame($isPrinted, $invoice->ShowSupplyDate(), $country);
            $this->assertSame($isPrinted, str_contains($this->page($invoice), 'Date of payment Dec 10, 2026'), $country);
        }

        // Not sent and not paid: nobody knows the date yet, so the checks say so.
        $this->countryShop('DE', ['InvoiceAutoOnCapture' => false]);
        $order = $this->withAddress($this->mugs(), 'DE');
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);
        $this->assertStringContainsString('date of supply on every invoice', implode(' ', $draft->CheckSummary()->warnings));
        $this->countryShop('BE', ['InvoiceAutoOnCapture' => false]);
        $this->assertStringNotContainsString('date of supply', implode(' ', $draft->CheckSummary()->warnings));
    }

    /**
     * In German VAT law "Gutschrift" is self-billing (§14(2) UStG; §11(7) UStG in Austria): a credit memo is a
     * "Rechnungskorrektur".
     */
    public function testGermanCreditMemoIsNotAGutschrift(): void
    {
        $this->countryShop('DE');
        $this->inLanguage('de_DE');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'DE'));
        $page = $this->page($this->creditOne($invoice, 'Mug'));

        $this->assertStringContainsString('<div class="doc__title doc__title--long">Rechnungskorrektur</div>', $page);
        $this->assertStringContainsString('USt-IdNr. DE123456789', $page);
        $this->assertStringNotContainsString('Gutschrift', $page);
        $this->assertStringContainsString('Rechnung', $this->page($invoice));
    }

    /**
     * Belgium, KB nr. 4 art. 4 §1, 3°: a credit note with VAT says that the VAT goes back to the State. Not on an invoice, and not
     * on a credit memo without VAT.
     */
    public function testBelgianCreditNoteSaysTheVatGoesBack(): void
    {
        $this->countryShop('BE');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'BE', 'Klant BV'));
        $text = 'VAT to be repaid to the State insofar as it was originally deducted.';
        $this->assertStringNotContainsString($text, $this->page($invoice));
        $this->assertStringContainsString($text, $this->page($this->creditOne($invoice, 'Mug')));

        // A credit memo is in the language of its invoice.
        $this->inLanguage('nl_NL');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'BE', 'Klant BV'));
        $memo = $this->creditOne($invoice, 'Mug');
        $this->assertStringContainsString(
            'Btw terug te storten aan de Staat in de mate waarin ze oorspronkelijk in aftrek werd gebracht.',
            $this->page($memo)
        );

        // Without VAT.
        $this->inLanguage('en_US');
        $free = InvoiceService::invoiceForOrder($this->withAddress($this->sale(['Leaflet' => [5, 2]]), 'BE'));
        $this->assertStringNotContainsString($text, $this->page($this->creditOne($free, 'Leaflet')));

        // Another country: never.
        $this->countryShop('NL');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL'));
        $this->assertStringNotContainsString($text, $this->page($this->creditOne($invoice, 'Mug')));
    }

    /**
     * France, Code de commerce L441-9, L441-10 and D441-5: an invoice to a business has the due date, the discount for early
     * payment, the late payment penalties and the fixed 40 euro. Not for a consumer.
     */
    public function testFrenchPaymentTermsForBusinesses(): void
    {
        $this->countryShop('FR', ['InvoicePaymentDays' => 30]);
        $business = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'FR', 'Café Martin SARL'));
        $page = $this->page($business);
        $this->assertStringContainsString('<p>Due date: Jan 9, 2027.</p>', $page);
        $this->assertStringContainsString('<p>Discount for early payment: none.</p>', $page);
        $this->assertStringContainsString(
            '<p>Late payment penalties: the ECB rate plus 10 percentage points, due from the day after the due date.</p>',
            $page
        );
        $this->assertStringContainsString('<p>Fixed compensation for recovery costs in case of late payment: €40.</p>', $page);

        $consumer = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'FR'));
        $this->assertStringNotContainsString('Due date', $this->page($consumer));
        $this->assertStringNotContainsString('€40', $this->page($consumer));

        // The shop's own terms, in French; a paid invoice is due on its date.
        $this->shop(['InvoiceLatePaymentRate' => '12,40 % par an', 'InvoiceEarlyPaymentTerms' => '2 % sous 8 jours', 'InvoicePaymentDays' => 0]);
        $this->inLanguage('fr_FR');
        $order = $this->withAddress($this->mugs(), 'FR', 'Café Martin SARL');
        $this->purchase($order, 50);
        [$paid] = $this->invoices($order);
        $page = $this->page($paid);
        $this->assertStringContainsString('<p>Date d&#039;échéance : ', $page);
        $this->assertStringContainsString('<p>Escompte pour paiement anticipé : 2 % sous 8 jours.</p>', $page);
        $this->assertStringContainsString(
            '<p>Pénalités de retard : 12,40 % par an, exigibles dès le jour suivant la date d&#039;échéance.</p>',
            $page
        );
        $this->assertStringContainsString('Indemnité forfaitaire pour frais de recouvrement en cas de retard de paiement : 40 €.', $page);
    }

    /**
     * Belgium: the unit price without VAT on every invoice (KB nr. 1 art. 5 §1, 8°), so a consumer sees both.
     */
    public function testBelgianUnitPricesForEverybody(): void
    {
        $this->countryShop('BE');
        foreach (['' => 'a consumer', 'Klant BV' => 'a business'] as $company => $who) {
            $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'BE', $company));
            $page = $this->page($invoice);
            $this->assertSame('both', $invoice->UnitPriceColumns(), $who);
            $this->assertStringContainsString('<th class="num">Unit excl. VAT</th> <th class="num">Unit incl. VAT</th> '
                . '<th class="num">Amount incl. VAT</th>', $page, $who);
            // 10.00 with 21%: 8.2645 without VAT, printed with two decimals.
            $this->assertStringContainsString('<td class="num">$8.26</td> <td class="num">$10.00</td> <td class="num">$50.00</td>', $page, $who);
        }
    }

    /**
     * Belgium, since 1 January 2026: an invoice between Belgian VAT-registered businesses is a structured e-invoice through Peppol
     * (law of 6 February 2024). The module makes PDFs, so staff get a warning; the document doesn't change.
     */
    public function testBelgianBusinessNeedsAnEInvoice(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->countryShop('BE', ['InvoiceAutoOnCapture' => false]);
        $warnings = function (string $company, string $vatNumber): string {
            $order = $this->withAddress($this->mugs(), 'BE', $company, $vatNumber);
            $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);

            return implode(' ', $draft->CheckSummary()->warnings);
        };

        $this->assertStringContainsString(
            'Since Jan 1, 2026 an invoice or credit note between Belgian VAT-registered businesses has to be a structured e-invoice '
            . 'through Peppol. This PDF is not the legal invoice',
            $warnings('Klant BV', 'BE0987654312')
        );
        $this->assertStringNotContainsString('Peppol', $warnings('', ''), 'not for a consumer');
        $this->assertStringNotContainsString('Peppol', $warnings('Klant BV', ''), 'not for a business without a VAT number');
        $this->assertStringNotContainsString('Peppol', $warnings('Klant BV', 'NL123456789B01'), 'not with a VAT number of another country');

        // Not before the date, and only where the profile says so.
        DBDatetime::set_mock_now('2025-12-15 12:00:00');
        $this->assertStringNotContainsString('Peppol', $warnings('Klant BV', 'BE0987654312'));
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
        $this->countryShop('NL', ['InvoiceAutoOnCapture' => false]);
        $this->assertStringNotContainsString('e-invoice', $warnings('Klant BV', 'NL123456789B01'));
    }

    /**
     * Germany, §14(4) Nr 2 UStG: the Steuernummer or the USt-IdNr. A Steuernummer alone is enough, except for an intra-Community
     * supply or reverse charge. Elsewhere the VAT number stays required.
     */
    public function testGermanTaxNumberInsteadOfVatNumber(): void
    {
        $withTaxNumber = ['InvoiceVatNumber' => '', 'VatNumber' => '', 'InvoiceTaxNumber' => '12/345/67890', 'TaxNumber' => '12/345/67890'];
        $this->countryShop('DE', $withTaxNumber);
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'DE', 'Kunde GmbH'));
        $this->assertTrue($invoice->isIssued(), (string) $invoice->IssueProblem);
        $page = $this->page($invoice);
        $this->assertStringContainsString('<p class="brand__meta">Tax number (Steuernummer) 12/345/67890</p>', $page);
        $this->assertStringNotContainsString('<p class="brand__meta">VAT ', $page);

        $this->inLanguage('de_DE');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'DE', 'Kunde GmbH'));
        $this->assertStringContainsString('<p class="brand__meta">Steuernummer 12/345/67890</p>', $this->page($invoice));
        $this->inLanguage('en_US');

        // Neither: the message names both.
        $this->countryShop('DE', ['InvoiceTaxNumber' => '', 'TaxNumber' => ''] + $withTaxNumber);
        $held = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'DE'));
        $this->assertFalse($held->isIssued());
        $this->assertStringContainsString('the VAT number or the tax number of the shop', (string) $held->IssueProblem);

        // The Netherlands: a tax number doesn't replace the btw-id.
        $this->countryShop('NL', $withTaxNumber);
        $held = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL'));
        $this->assertFalse($held->isIssued());
        $this->assertStringContainsString('Fill in the VAT number of the shop first', (string) $held->IssueProblem);

        // A Kleinunternehmer with only a Steuernummer (§34a UStDV).
        $this->countryShop('DE', ['InvoiceSmallBusiness' => true] + $withTaxNumber);
        $small = InvoiceService::invoiceForOrder($this->withAddress($this->sale(['Mug' => [10, 2]]), 'DE'));
        $this->assertTrue($small->isIssued(), (string) $small->IssueProblem);
        $this->assertStringContainsString('Tax number (Steuernummer) 12/345/67890', $this->page($small));
        $this->assertSame(['texts' => ['VAT exemption for small businesses under section 19 UStG (Germany)' => '20.00']], $this->rowsOf($small));

        // Both: both are printed.
        $this->countryShop('DE', ['InvoiceVatNumber' => 'DE123456789', 'VatNumber' => 'DE123456789'] + $withTaxNumber);
        $page = $this->page(InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'DE')));
        $this->assertStringContainsString('<p class="brand__meta">VAT DE123456789</p>', $page);
        $this->assertStringContainsString('<p class="brand__meta">Tax number (Steuernummer) 12/345/67890</p>', $page);
    }

    /**
     * An intra-Community supply needs both VAT numbers (article 226(3) and (4)): a Steuernummer is not enough for it.
     */
    public function testIntraCommunitySupplyNeedsTheVatNumber(): void
    {
        $this->requireModule('silvershop-suite/vat-compliance');
        $this->countryShop('DE', ['InvoiceVatNumber' => '', 'VatNumber' => '', 'InvoiceTaxNumber' => '12/345/67890', 'TaxNumber' => '12/345/67890']);
        $invoice = InvoiceService::invoiceForOrder($this->euSale(['Lamp' => [119, 1, 0.19]], [], 'BE', 'BE0987654312'));

        $this->assertFalse($invoice->isIssued());
        $this->assertStringContainsString('a tax number is not enough', (string) $invoice->IssueProblem);
    }

    /**
     * Austria, §11(1) Z 3 lit b UStG: an invoice to a business above 10,000 euro with VAT needs the customer's UID. A warning: a
     * customer without one can't give it.
     */
    public function testAustrianCustomerVatNumberAboveTenThousand(): void
    {
        $this->countryShop('AT', ['InvoiceAutoOnCapture' => false]);
        $warnings = function (float $price, string $company): string {
            $order = $this->withAddress($this->sale(['Machine' => [$price, 1, 0.20]]), 'AT', $company);
            $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Machine')->ID => 1]);

            return implode(' ', $draft->CheckSummary()->warnings);
        };

        $this->assertStringContainsString("so the rules of AT ask for the customer's VAT number", $warnings(12000, 'Kunde GmbH'));
        $this->assertStringNotContainsString('VAT number', $warnings(10000, 'Kunde GmbH'), 'not above 10,000');
        $this->assertStringNotContainsString('VAT number', $warnings(12000, ''), 'not for a consumer');
        $this->countryShop('DE', ['InvoiceAutoOnCapture' => false]);
        $this->assertStringNotContainsString('VAT number', $warnings(12000, 'Kunde GmbH'), 'only in Austria');
    }

    /**
     * Belgium and France always need the registration number (enterprise number, SIREN); Germany, Luxembourg and Austria only
     * for a registered business, so not required. Belgium recommends the bank account (WER art. III.25).
     */
    public function testRequiredAndRecommendedDetails(): void
    {
        foreach (['BE' => 'Enterprise number', 'FR' => 'SIREN', 'DE' => '', 'LU' => '', 'AT' => ''] as $country => $label) {
            $this->countryShop($country, ['InvoiceRegistrationNumber' => '', 'RegistrationNumber' => '']);
            $order = $this->withAddress($this->mugs(), $country);
            $invoice = InvoiceService::invoiceForOrder($order);
            if ($label === '') {
                $this->assertTrue($invoice->isIssued(), $country . ': ' . $invoice->IssueProblem);
                continue;
            }
            $this->assertFalse($invoice->isIssued(), $country);
            $this->assertStringContainsString('the registration number of the shop (' . $label . ')', (string) $invoice->IssueProblem);
        }

        $this->countryShop('BE', ['InvoiceAutoOnCapture' => false]);
        $order = $this->withAddress($this->mugs(), 'BE');
        $draft = InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 5]);
        $warnings = implode(' ', $draft->CheckSummary()->warnings);
        if (!SiteConfig::singleton()->hasField('BankAccount')) {
            // Without silvershop-suite/store-profile 1.3 there is no field for it.
            $this->assertStringNotContainsString('bank account', $warnings);

            return;
        }
        $this->assertStringContainsString('The rules of BE ask for the bank account on documents.', $warnings);
        $this->shop(['BankAccount' => 'BE68 5390 0754 7034']);
        $this->assertStringNotContainsString('bank account', implode(' ', $draft->CheckSummary()->warnings));
    }

    /**
     * Each country's text for the small business scheme, in the language of the document.
     */
    public function testSmallBusinessTexts(): void
    {
        $texts = [
            'BE' => ['nl_NL', 'Bijzondere vrijstellingsregeling van belasting'],
            'DE' => ['de_DE', 'Steuerbefreiung für Kleinunternehmer gemäß § 19 UStG'],
            'FR' => ['fr_FR', 'TVA non applicable, article 293 B du CGI'],
            'LU' => ['fr_FR', 'TVA non applicable – Article 57bis de la loi modifiée du 12 février 1979'],
            'AT' => ['de_DE', 'Umsatzsteuerfrei aufgrund der Kleinunternehmerregelung gemäß § 6 Abs. 1 Z 27 UStG'],
        ];
        foreach ($texts as $country => [$locale, $text]) {
            $this->inLanguage($locale);
            $this->assertSame($text, VatCategory::smallBusinessText(CountryProfile::forCountry($country)), $country);
        }
        $this->inLanguage('fr_FR');
        $this->assertSame('Régime particulier de la franchise de taxe', VatCategory::smallBusinessText(CountryProfile::forCountry('BE')));

        // On a German document: no VAT at all, the text with the amount.
        $this->inLanguage('en_US');
        $this->countryShop('DE', ['InvoiceSmallBusiness' => true, 'InvoiceVatNumber' => '', 'VatNumber' => '']);
        $order = $this->withAddress($this->sale(['Mug' => [10, 2]], ['Shipping' => 4.90]), 'DE');
        $invoice = InvoiceService::invoiceForOrder($order);
        $this->assertTrue($invoice->isIssued(), (string) $invoice->IssueProblem);
        $this->assertSame(['texts' => ['VAT exemption for small businesses under section 19 UStG (Germany)' => '24.90']], $this->rowsOf($invoice));
    }

    /**
     * The margin scheme in the words of the German and Austrian law (§14a(6), §24(7) UStG), and the French intra-Community text
     * (BOI-TVA-DECLA-30-20-20-30).
     */
    public function testCategoryTextsOfACountry(): void
    {
        $this->inLanguage('de_DE');
        $this->assertSame('Gebrauchtgegenstände/Sonderregelung', VatCategory::text(VatCategory::MARGIN, CountryProfile::forCountry('DE')));
        $this->assertSame('Gebrauchtgegenstände/Sonderregelung', VatCategory::text(VatCategory::MARGIN, CountryProfile::forCountry('AT')));
        $this->assertSame('Differenzbesteuerung: Gebrauchtgegenstände', VatCategory::text(VatCategory::MARGIN, CountryProfile::forCountry('NL')));
        $this->inLanguage('fr_FR');
        $france = CountryProfile::forCountry('FR');
        $this->assertSame('Exonération de TVA, article 262 ter I du CGI', VatCategory::text(VatCategory::INTRA_COMMUNITY, $france));
        $this->assertSame('Autoliquidation', VatCategory::text(VatCategory::REVERSE_CHARGE, CountryProfile::forCountry('BE')));
        $this->inLanguage('nl_NL');
        $this->assertSame('Btw verlegd', VatCategory::text(VatCategory::REVERSE_CHARGE, CountryProfile::forCountry('BE')));
    }

    /**
     * "Keep until" in the CMS: 31 December of the year of issue plus the years of the country.
     */
    public function testKeepUntil(): void
    {
        $years = ['BE' => 'Dec 31, 2036 (10', 'DE' => 'Dec 31, 2034 (8', 'FR' => 'Dec 31, 2036 (10', 'LU' => 'Dec 31, 2036 (10',
            'AT' => 'Dec 31, 2033 (7', 'NL' => 'Dec 31, 2033 (7', 'US' => ''];
        foreach ($years as $country => $until) {
            $this->countryShop($country);
            $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), $country === 'US' ? 'NL' : $country));
            $this->assertTrue($invoice->isIssued(), $country . ': ' . $invoice->IssueProblem);
            if ($until === '') {
                $this->assertSame('', $invoice->KeepUntil(), $country);
                $this->assertNull($invoice->getCMSFields()->dataFieldByName('SummaryKeepUntil'));
                continue;
            }
            $this->assertStringStartsWith($until . ' years from the end of the year of issue)', $invoice->KeepUntil(), $country);
            $this->assertNotNull($invoice->getCMSFields()->dataFieldByName('SummaryKeepUntil'), $country);
        }
        // A draft is kept as long as it is there.
        $this->countryShop('BE', ['InvoiceAutoOnCapture' => false]);
        $order = $this->withAddress($this->mugs(), 'BE');
        $this->assertSame('', InvoiceService::invoiceForItems($order, [$this->item($order, 'Mug')->ID => 1])->KeepUntil());
    }

    /**
     * The company details of the store profile (silvershop-suite/store-profile 1.3) in the foot of a document, with the labels of
     * the country. Nothing when none is filled in, as before.
     */
    public function testCompanyDetailsInTheFoot(): void
    {
        $this->countryShop('NL');
        $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), 'NL'));
        $this->assertStringNotContainsString('class="foot__company"', $this->page($invoice));
        if (!SiteConfig::singleton()->hasField('LegalForm')) {
            $this->markTestSkipped('silvershop-suite/store-profile 1.3 is not installed');
        }

        $details = [
            'DE' => [['LegalForm' => 'GmbH', 'RegisteredOffice' => 'Berlin', 'RegisterCourt' => 'Amtsgericht Berlin-Charlottenburg',
                'Directors' => 'Erika Muster, Max Muster'], 'en_US', 'Registered office: Berlin · Register court: Amtsgericht '
                . 'Berlin-Charlottenburg · Managing directors: Erika Muster, Max Muster'],
            'AT' => [['LegalForm' => 'Gesellschaft mit beschränkter Haftung', 'RegisteredOffice' => 'Wien',
                'RegisterCourt' => 'Handelsgericht Wien'], 'de_DE', 'Gesellschaft mit beschränkter Haftung · Sitz: Wien · '
                . 'Firmenbuchgericht: Handelsgericht Wien'],
            'FR' => [['LegalForm' => 'SAS', 'RegisterCourt' => 'Lyon', 'ShareCapital' => '10 000 €'], 'fr_FR',
                'RCS Lyon · Capital social : 10 000 €'],
            'BE' => [['LegalForm' => 'BV', 'RegisteredOffice' => 'Antwerpen', 'RegisterCourt' => 'Antwerpen, afdeling Antwerpen',
                'BankAccount' => 'BE68 5390 0754 7034'], 'nl_NL', 'Zetel: Antwerpen · RPR Antwerpen, afdeling Antwerpen · '
                . 'Bankrekening: BE68 5390 0754 7034'],
            'LU' => [['LegalForm' => 'société à responsabilité limitée', 'RegisteredOffice' => 'Luxembourg'], 'fr_FR',
                'société à responsabilité limitée · Siège social : Luxembourg'],
        ];
        foreach ($details as $country => [$fields, $locale, $line]) {
            $this->inLanguage($locale);
            $this->countryShop($country, $fields + ['LegalForm' => '', 'RegisteredOffice' => '', 'RegisterCourt' => '',
                'Directors' => '', 'ShareCapital' => '', 'BankAccount' => '']);
            $this->assertSame($line, SiteConfig::current_site_config()->InvoiceCompanyDetails(), $country);
            $invoice = InvoiceService::invoiceForOrder($this->withAddress($this->mugs(), $country));
            $cell = '<td colspan="2" class="foot__company">' . htmlspecialchars($line, ENT_QUOTES) . '</td>';
            $this->assertStringContainsString($cell, $this->page($invoice), $country);
        }
    }

    /**
     * A credit memo at the zero rate has no VAT, so no Belgian note.
     */
    public function testATaxClassOfZeroHasNoBelgianNote(): void
    {
        $this->countryShop('BE');
        $class = TaxClass::create(['Title' => 'Books 0', 'Rate' => 0]);
        $class->VatCategory = 'zero';
        $class->write();
        $order = $this->withAddress($this->sale(['Newspaper' => [2.50, 4]]), 'BE');
        $product = $this->item($order, 'Newspaper')->Buyable();
        $product->TaxClassID = $class->ID;
        $product->write();
        $product->publishRecursive();
        $invoice = InvoiceService::invoiceForOrder($this->reload($order));
        $memo = $this->creditOne($invoice, 'Newspaper');

        $this->assertFalse($memo->showsVat());
        $this->assertSame(0, $memo->CountryNotes()->count());
    }
}
