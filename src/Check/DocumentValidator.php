<?php

namespace SilverShop\Invoicing\Check;

use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;

/**
 * Checks a document before it is issued. Resolved through Injector, so a shop or a module can replace or extend it:
 *
 * ```yaml
 * SilverStripe\Core\Injector\Injector:
 *   SilverShop\Invoicing\Check\DocumentValidator:
 *     class: App\MyDocumentValidator
 * ```
 *
 * Issued by hand, an error stops it with a message. Issued by itself at a payment or a refund, the document stays a draft, the
 * error is logged and the document is in Reports → Invoices to check: a check never stops a payment.
 */
interface DocumentValidator
{
    public function check(ShopInvoice|ShopCreditMemo $document): DocumentCheck;
}
