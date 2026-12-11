<?php

namespace SilverShop\Invoicing;

use SilverStripe\ORM\DataObject;

/**
 * One line of {@link OpenLines}: what is left of it, and the line for the new document (not saved).
 */
final class OpenLine
{
    /** A product. */
    public const PRODUCT = 'product';

    /** Costs that aren't for one product, such as shipping. */
    public const COSTS = 'costs';

    /** A discount on the products: each document has its share. */
    public const DISCOUNT = 'discount';

    /** VAT that is added to the prices or, for a reverse charge, taken out of them: follows from the rest of the document. */
    public const VAT = 'vat';

    public function __construct(
        public readonly string $role,
        public readonly ShopInvoiceLine|ShopCreditMemoLine $line,
        public readonly float $quantity,
        public readonly float $amount,
        public readonly ?DataObject $source = null,
        public readonly ?float $rate = null
    ) {
    }
}
