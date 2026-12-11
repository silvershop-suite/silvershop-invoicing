<?php

namespace SilverShop\Invoicing;

use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Config\Configurable;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * The rules for documents that differ per country, as data: what VAT shipping costs get, which unit price an invoice shows,
 * when an invoice is made, which details of the shop it needs, the texts, the boxes of the VAT return.
 *
 * The country is the shop's: Store profile → Country (silvershop-suite/store-profile), else Settings → Shop → Invoicing →
 * Country, else `CountryProfile.country` in YAML. Its profile builds on the EU default for a member state and on the generic
 * one for any other country. The generic profile is how the module worked before version 1.4.
 *
 * The profiles are in `_config/profiles.yml`. A shop changes a setting, or adds a country, in its own YAML:
 *
 * ```yaml
 * SilverShop\Invoicing\CountryProfile:
 *   profiles:
 *     NL:
 *       unit_price_display: net
 *     BE:
 *       extends: eu
 *       registration_label: 'KBO'
 * ```
 *
 * Lists are maps of `name: true`, so a shop can turn one off with `name: false`.
 */
final class CountryProfile
{
    use Configurable;

    /**
     * The shop's country (ISO 3166-1 alpha-2) when the store profile and the settings don't say it.
     */
    private static ?string $country = null;

    /**
     * Member states of the EU, as ISO country codes (Greece is GR here; its VAT numbers start with EL).
     */
    private static array $eu_countries = [
        'AT', 'BE', 'BG', 'HR', 'CY', 'CZ', 'DK', 'EE', 'FI', 'FR', 'DE', 'GR', 'HU', 'IE', 'IT', 'LV', 'LT', 'LU', 'MT', 'NL',
        'PL', 'PT', 'RO', 'SK', 'SI', 'ES', 'SE',
    ];

    /**
     * @var array<string, array<string, mixed>> name => settings, see _config/profiles.yml
     */
    private static array $profiles = [];

    /**
     * @param array<string, mixed> $settings
     */
    private function __construct(
        private readonly ?string $countryCode,
        private readonly string $name,
        private readonly array $settings
    ) {
    }

    /**
     * The profile of the shop.
     */
    public static function current(): self
    {
        return self::forCountry(self::sellerCountry());
    }

    public static function forCountry(?string $country): self
    {
        $country = $country ? strtoupper(trim($country)) : null;
        $profiles = (array) self::config()->get('profiles');
        $name = match (true) {
            $country !== null && isset($profiles[$country]) => $country,
            self::isEuCountry($country) => 'eu',
            default => 'generic',
        };

        return new self($country, $name, self::resolve($name, $profiles));
    }

    /**
     * The shop's country, as an ISO code, or null.
     */
    public static function sellerCountry(): ?string
    {
        $config = SiteConfig::current_site_config();
        foreach (['StoreCountryCode', 'InvoiceSellerCountry'] as $field) {
            $code = $config->hasField($field) ? strtoupper(trim((string) $config->getField($field))) : '';
            if ($code !== '') {
                return $code;
            }
        }
        $code = strtoupper(trim((string) self::config()->get('country')));
        if ($code === '') {
            // The VAT prefix that silvershop-suite/vat-compliance can be given instead.
            $prefix = (string) Config::inst()->get('SilverShop\\VatCompliance\\Extension\\OrderVatExtension', 'seller_country');
            $code = strtoupper(trim($prefix)) === 'EL' ? 'GR' : strtoupper(trim($prefix));
        }

        return $code !== '' ? $code : null;
    }

    public static function isEuCountry(?string $country): bool
    {
        $country = strtoupper(trim((string) $country));

        return in_array($country === 'EL' ? 'GR' : $country, (array) self::config()->get('eu_countries'), true);
    }

    public function country(): ?string
    {
        return $this->countryCode;
    }

    /**
     * Which profile it is: the country code, "eu" or "generic".
     */
    public function name(): string
    {
        return $this->name;
    }

    public function isEu(): bool
    {
        return self::isEuCountry($this->countryCode);
    }

    public function get(string $key, mixed $default = null): mixed
    {
        return $this->settings[$key] ?? $default;
    }

    /**
     * The names of a map of `name: true`.
     *
     * @return list<string>
     */
    public function enabled(string $key): array
    {
        return array_values(array_map('strval', array_keys(array_filter((array) $this->get($key, [])))));
    }

    /**
     * Whether the shop uses the small business scheme (KOR in the Netherlands): its documents show no VAT.
     */
    public function isSmallBusiness(): bool
    {
        $config = SiteConfig::current_site_config();

        return (bool) $this->get('small_business') || ($config->hasField('InvoiceSmallBusiness') && $config->InvoiceSmallBusiness);
    }

    /**
     * How a document shows unit prices: net_for_business, net, gross or both.
     */
    public function unitPriceDisplay(): string
    {
        $display = (string) $this->get('unit_price_display', 'gross');

        return in_array($display, ['net_for_business', 'net', 'gross', 'both'], true) ? $display : 'gross';
    }

    /**
     * When an invoice is made by itself: payment, dispatch or manual.
     */
    public function issueOn(): string
    {
        // The setting under Settings → Shop → Invoicing wins.
        $config = SiteConfig::current_site_config();
        $moment = $config->hasField('InvoiceIssueOn') ? trim((string) $config->getField('InvoiceIssueOn')) : '';

        return in_array($moment, ['payment', 'dispatch'], true) ? $moment : $this->profileIssueOn();
    }

    /**
     * When the profile itself makes an invoice by itself (`issue_on`): payment, dispatch or manual.
     */
    public function profileIssueOn(): string
    {
        $moment = (string) $this->get('issue_on', 'payment');

        return in_array($moment, ['payment', 'dispatch', 'manual'], true) ? $moment : 'payment';
    }

    /**
     * The last day for the invoice of a supply on that date, or null when the profile has no deadline.
     *
     * - `next_month_15`: the 15th of the month after the supply (Netherlands, article 34g Wet OB; article 222 of the Directive
     *   for intra-Community supplies).
     * - `days_<n>`: n days after the supply.
     */
    public function invoiceDeadline(string $supplied): ?string
    {
        $rule = (string) $this->get('invoice_deadline', '');
        $time = strtotime($supplied);
        if ($rule === '' || $time === false) {
            return null;
        }
        if ($rule === 'next_month_15') {
            return date('Y-m-15', strtotime('first day of next month', $time));
        }
        if (preg_match('/^days_(\d+)$/', $rule, $match)) {
            return date('Y-m-d', strtotime('+' . (int) $match[1] . ' days', $time));
        }

        return null;
    }

    /**
     * @param array<string, array<string, mixed>> $profiles
     * @param list<string> $seen
     * @return array<string, mixed>
     */
    private static function resolve(string $name, array $profiles, array $seen = []): array
    {
        $own = (array) ($profiles[$name] ?? []);
        $parent = match (true) {
            $name === 'generic' => '',
            isset($own['extends']) => (string) $own['extends'],
            self::isEuCountry($name) => 'eu',
            default => 'generic',
        };
        unset($own['extends']);
        if ($parent === '' || in_array($parent, $seen, true) || $parent === $name) {
            return $own;
        }

        return array_replace_recursive(self::resolve($parent, $profiles, [...$seen, $name]), $own);
    }
}
