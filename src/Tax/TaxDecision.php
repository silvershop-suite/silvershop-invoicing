<?php

namespace SilverShop\Invoicing\Tax;

use SilverStripe\ORM\DataObject;

/**
 * The VAT of one line: what a {@link TaxDecider} decides, and what the line records when the document is made.
 */
final class TaxDecision
{
    /**
     * @param ?float $rate the VAT rate that is in the price (or that a tax modifier adds to it), as with the product's tax class.
     *     Null when the product has none of its own. For a category without VAT (Z, E, K, AE, G, O, F) it is the rate the price
     *     was made with: a shop with prices with VAT takes that VAT out for reverse charge.
     * @param ?string $category see {@link VatCategory}; null is read as before (taxed with a rate, no VAT without one)
     * @param ?string $exemptionCode a code of the VATEX list, or null
     * @param ?string $exemptionText the reason, as printed
     * @param ?string $taxCountry the country whose VAT this is (ISO 3166-1 alpha-2), when known
     * @param bool $isService whether it is a service (a download, a course). Shipping costs follow the goods only.
     */
    public function __construct(
        public readonly ?float $rate,
        public readonly ?string $category = null,
        public readonly ?string $exemptionCode = null,
        public readonly ?string $exemptionText = null,
        public readonly ?string $taxCountry = null,
        public readonly bool $isService = false,
    ) {
    }

    /**
     * A copy with other values.
     *
     * @param array<string, mixed> $changes named like the constructor's parameters
     */
    public function with(array $changes): self
    {
        $values = get_object_vars($this);
        foreach ($changes as $name => $value) {
            if (!array_key_exists($name, $values)) {
                throw new \InvalidArgumentException('TaxDecision has no ' . $name);
            }
            $values[$name] = $value;
        }

        return new self(...$values);
    }

    /**
     * Whether VAT is charged on it.
     */
    public function isCharged(): bool
    {
        return VatCategory::isCharged($this->category, (float) $this->rate);
    }

    /**
     * Records it on a document line.
     */
    public function applyTo(DataObject $line): void
    {
        $line->TaxRate = (float) $this->rate;
        $line->TaxCategory = $this->category;
        $line->ExemptionCode = $this->exemptionCode;
        $line->ExemptionText = $this->exemptionText;
        $line->TaxCountry = $this->taxCountry;
        $line->IsService = $this->isService;
    }
}
