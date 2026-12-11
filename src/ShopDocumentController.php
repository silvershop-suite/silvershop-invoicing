<?php

namespace SilverShop\Invoicing;

use SilverShop\Extension\OrderManipulationExtension;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Control\Middleware\HTTPCacheControlMiddleware;
use SilverStripe\ORM\DataObject;
use SilverStripe\Security\Security;

/**
 * Serves an invoice / credit memo as a printable HTML page or a downloadable PDF, to:
 *
 * - staff (any CMS access), also a draft
 * - the customer who is logged in, for an issued document of an order of their own
 * - a guest: for an order from this visit, which core keeps in the session, or with the key of the order in "?t="
 *   (silvershop-suite/order-confirmation has that key)
 *
 * Routes (see _config/routes.yml, rooted at "invoicing"):
 *   invoicing/invoice/<id>[/pdf]
 *   invoicing/creditmemo/<id>[/pdf]
 */
class ShopDocumentController extends Controller
{
    private static array $url_handlers = [
        'invoice/$ID/$Format' => 'invoice',
        'creditmemo/$ID/$Format' => 'creditmemo',
    ];

    private static array $allowed_actions = [
        'invoice',
        'creditmemo',
    ];

    public function invoice(HTTPRequest $request): HTTPResponse
    {
        return $this->output(ShopInvoice::get()->byID((int) $request->param('ID')), $request->param('Format'));
    }

    public function creditmemo(HTTPRequest $request): HTTPResponse
    {
        return $this->output(ShopCreditMemo::get()->byID((int) $request->param('ID')), $request->param('Format'));
    }

    /**
     * @param ShopInvoice|ShopCreditMemo|null $document
     */
    protected function output(?DataObject $document, ?string $format): HTTPResponse
    {
        if (!$document || !$this->canOpen($document)) {
            // A guest gets the login form for every number, so it doesn't tell which documents exist.
            return Security::getCurrentUser() ? $this->httpError(404) : Security::permissionFailure($this);
        }

        // Personal data: not in the cache of a proxy or a shared computer.
        HTTPCacheControlMiddleware::singleton()->disableCache(true);

        if (strtolower((string) $format) === 'pdf') {
            return HTTPResponse::create($document->PdfData())
                ->addHeader('Content-Type', 'application/pdf')
                ->addHeader('Content-Disposition', 'inline; filename="' . $document->PdfFileName() . '"');
        }

        $response = HTTPResponse::create($document->DocumentPage());
        $response->addHeader('Content-Type', 'text/html; charset=utf-8');

        return $response;
    }

    /**
     * @param ShopInvoice|ShopCreditMemo $document
     */
    protected function canOpen(DataObject $document): bool
    {
        if ($document->canView()) {
            return true;
        }

        $order = $document->Order();
        if (!$document->isIssued() || !$order->exists()) {
            return false;
        }

        $key = (string) $order->getField('GuestToken');
        $given = $this->getRequest()->getVar('t');
        if ($key !== '' && is_string($given) && hash_equals($key, $given)) {
            return true;
        }

        return in_array((int) $order->ID, array_map('intval', OrderManipulationExtension::get_session_order_ids() ?? []), true);
    }
}
