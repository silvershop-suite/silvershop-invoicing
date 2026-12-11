<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use SilverShop\Checkout\ShopEmailSender;
use SilverStripe\Control\Email\Email;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\Security\Member;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Emails a document (invoice / credit memo) to the order's customer with its kept PDF attached, then records
 * the send time ({@link ShopInvoice::$EmailSent}) and logs a history comment. Never throws — a mail
 * failure returns false so it can't break invoice issuance.
 */
class DocumentEmailService
{
    use ShopEmailSender;

    public static function send($document, ?Member $actor = null): bool
    {
        $order = $document->Order();
        $recipient = ($order && $order->exists()) ? (string) $order->LatestEmail : '';
        if (!$recipient) {
            return false;
        }

        try {
            $pdf = $document->PdfData();

            $sender = new self();

            $email = Email::create();
            $email->setFrom($sender->senderEmail(), $sender->senderName());
            $email->setTo($recipient);
            $email->setSubject(self::subjectFor($document));
            $email->setHTMLTemplate('SilverShop/Invoicing/Email/DocumentEmail');
            $email->setPlainTemplate('SilverShop/Invoicing/Email/DocumentEmailPlain');
            $email->setData([
                'Document' => $document,
                'Order' => $order,
                'Label' => self::labelFor($document),
                // As it is now: the PDF has what it was when the document was issued.
                'Payment' => $document->CurrentPayment(),
            ]);
            $email->addAttachmentFromData($pdf, $document->PdfFileName(), 'application/pdf');
            $email->send();
        } catch (\Throwable $e) {
            Injector::inst()->get(LoggerInterface::class)->error(
                sprintf('Invoicing, %s: The email could not be sent', $document->Number),
                ['exception' => $e]
            );

            return false;
        }

        $document->EmailSent = DBDatetime::now()->getValue();
        $document->write();
        $document->addComment(
            _t(
                'SilverShop\\Invoicing\\Document.EMAILED_COMMENT',
                'Emailed {label} to {recipient}',
                ['label' => self::labelFor($document), 'recipient' => $recipient]
            ),
            true,
            false,
            $actor
        );

        return true;
    }

    protected static function labelFor($document): string
    {
        return $document instanceof ShopCreditMemo
            ? _t('SilverShop\\Invoicing\\Document.LABEL_CREDITMEMO', 'credit memo')
            : _t('SilverShop\\Invoicing\\Document.LABEL_INVOICE', 'invoice');
    }

    protected static function subjectFor($document): string
    {
        $config = SiteConfig::current_site_config();
        $seller = $config && $config->hasMethod('InvoiceSellerNameOrDefault')
            ? $config->InvoiceSellerNameOrDefault()
            : (string) ($config ? $config->Title : '');

        return trim(_t(
            'SilverShop\\Invoicing\\Document.EMAIL_SUBJECT',
            '{seller} {label} {number}',
            ['seller' => $seller, 'label' => ucfirst(self::labelFor($document)), 'number' => $document->Number]
        ));
    }
}
