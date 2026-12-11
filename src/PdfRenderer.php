<?php

namespace SilverShop\Invoicing;

use Dompdf\Adapter\CPDF;
use Dompdf\Canvas;
use Dompdf\Dompdf;
use Dompdf\FontMetrics;
use Dompdf\Options;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Core\Environment;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\SiteConfig\SiteConfig;

/**
 * Renders a document's HTML (from its overridable template) to a PDF via dompdf. External resources
 * are disabled — the templates are self-contained (embedded CSS, no remote images).
 */
class PdfRenderer
{
    /**
     * The same page always gives the same file, byte for byte, when it says when it was made (which a recorded page does, see
     * {@link FrozenDocument}). A page can have these tags in its head:
     *
     *   <meta name="dcterms.created" content="2026-12-10T19:00:00+01:00">
     *   <meta name="silvershop-paper" content="A4">
     *   <meta name="silvershop-page-label" content="Invoice INV-2026-00001">  printed with the page number, when there are more
     */
    public static function pdf(string $html, ?string $paper = null): string
    {
        // Running out of memory can't be caught, and this may be in the middle of a payment.
        Environment::increaseMemoryLimitTo('256M');

        $options = new Options();
        $options->set('isRemoteEnabled', false);
        $options->set('defaultFont', 'Helvetica');
        // Render print styles (ignore any @media screen chrome) and parse HTML5.
        $options->set('defaultMediaType', 'print');
        $options->set('isHtml5ParserEnabled', true);

        // During a payment a warning is turned into an exception. One of dompdf is no reason to have no PDF.
        set_error_handler(static fn (): bool => true, E_WARNING | E_NOTICE | E_DEPRECATED | E_USER_WARNING | E_USER_NOTICE);
        try {
            $dompdf = Injector::inst()->create(Dompdf::class, $options);
            $dompdf->setPaper($paper ?: self::meta($html, 'silvershop-paper') ?: self::paperSize());
            $dompdf->loadHtml($html);
            $dompdf->render();
            self::addPageNumbers($dompdf, self::meta($html, 'silvershop-page-label'));
            self::setCreated($dompdf, $html);

            return (string) $dompdf->output();
        } finally {
            restore_error_handler();
        }
    }

    private static function meta(string $html, string $name): string
    {
        return preg_match('/<meta name="' . preg_quote($name, '/') . '" content="([^"]*)"/', $html, $match)
            ? html_entity_decode($match[1], ENT_QUOTES | ENT_HTML5, 'UTF-8')
            : '';
    }

    /**
     * In the bottom margin, and ending where the lines end: both as in DocumentStyle.ss.
     */
    private static function addPageNumbers(Dompdf $dompdf, string $label): void
    {
        $canvas = $dompdf->getCanvas();
        if ($label === '' || $canvas->get_page_count() < 2) {
            return;
        }

        $canvas->page_script(
            static function (int $number, int $count, Canvas $canvas, FontMetrics $metrics) use ($label): void {
                $text = $label . ', ' . $number . ' / ' . $count;
                $font = $metrics->getFont(preg_match('/[^\x{20}-\x{FF}]/u', $text) ? 'DejaVu Sans' : 'Helvetica');
                $x = $canvas->get_width() - 81 - $metrics->getTextWidth($text, $font, 8);
                $canvas->text($x, $canvas->get_height() - 34, $text, $font, 8, [0.42, 0.45, 0.5]);
            }
        );
    }

    /**
     * The time and the random ID are what makes two files of the same page different.
     */
    private static function setCreated(Dompdf $dompdf, string $html): void
    {
        $created = date_create_immutable(self::meta($html, 'dcterms.created') ?: 'invalid');
        $canvas = $dompdf->getCanvas();
        if (!$created || !$canvas instanceof CPDF) {
            return;
        }

        $date = 'D:' . substr_replace($created->format('YmdHisO'), "'", -2, 0) . "'";
        $canvas->add_info('CreationDate', $date);
        $canvas->add_info('ModDate', $date);
        $canvas->get_cpdf()->fileIdentifier = md5($html);
    }

    /**
     * Render several documents into one PDF, each on its own page. Shares the first document's inline
     * <style> and stitches each document's <body> with a page break between them.
     *
     * @param iterable<object> $documents objects with forTemplate() (ShopInvoice / ShopCreditMemo)
     */
    public static function combined(iterable $documents): string
    {
        $style = '';
        $bodies = [];

        foreach ($documents as $document) {
            $html = method_exists($document, 'DocumentPage') ? $document->DocumentPage() : (string) $document->forTemplate();
            if ($style === '' && preg_match('/<style\b.*?<\/style>/is', $html, $styleMatch)) {
                $style = $styleMatch[0];
            }
            if (preg_match('/<body\b[^>]*>(.*?)<\/body>/is', $html, $bodyMatch)) {
                $bodies[] = $bodyMatch[1];
            }
        }

        if (!$bodies) {
            return self::pdf('<!DOCTYPE html><html><body></body></html>');
        }

        $last = count($bodies) - 1;
        $inner = '';
        foreach ($bodies as $i => $body) {
            $break = $i < $last ? ' style="page-break-after:always"' : '';
            $inner .= '<div' . $break . '>' . $body . '</div>';
        }

        $html = '<!DOCTYPE html><html><head><meta charset="utf-8">' . $style . '</head><body>' . $inner . '</body></html>';

        return self::pdf($html);
    }

    /**
     * Configured paper size (SiteConfig → Invoicing), defaulting to A4.
     */
    protected static function paperSize(): string
    {
        $config = SiteConfig::current_site_config();
        $size = $config && $config->hasMethod('InvoicePaperSizeOrDefault')
            ? $config->InvoicePaperSizeOrDefault()
            : 'A4';

        return in_array($size, ['A4', 'Letter'], true) ? $size : 'A4';
    }

    public static function download(string $html, string $filename): HTTPResponse
    {
        $response = HTTPResponse::create(self::pdf($html));
        $response->addHeader('Content-Type', 'application/pdf');
        $response->addHeader('Content-Disposition', 'inline; filename="' . $filename . '"');

        return $response;
    }
}
