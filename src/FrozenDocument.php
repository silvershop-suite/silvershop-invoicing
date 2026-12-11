<?php

namespace SilverShop\Invoicing;

use Psr\Log\LoggerInterface;
use RuntimeException;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\ORM\DataObject;
use SilverStripe\SiteConfig\SiteConfig;
use Throwable;

/**
 * What an issued invoice or credit memo looks like, so that it never changes again:
 *
 * - the page, with everything that is printed on it: the details of the shop and the customer, the logo, the texts and the
 *   style. It is in the database, so it is saved or undone together with the document itself.
 * - the PDF of that page. It is made when it is needed for the first time and then kept as a protected file, because that can
 *   take a while or fail, and a document is often issued during a payment. Everybody gets this file.
 *
 * A file that is gone or damaged is made again from the page. The checksum tells whether that gives the same file.
 *
 * @property ?string $Page
 * @property bool    $WhenIssued
 * @property ?string $Checksum
 * @property ?string $FileName
 * @property ?string $FileHash
 * @property int     $DocumentID
 * @property string  $DocumentClass
 * @method   DataObject Document()
 */
class FrozenDocument extends DataObject
{
    private static string $table_name = 'SilverShop_FrozenDocument';

    private static array $db = [
        'Page' => 'Text', // HTML, its images are in FrozenDocumentImage
        'WhenIssued' => 'Boolean', // false: recorded later, such as for a document from before 1.3
        'Checksum' => 'Varchar(64)', // SHA-256 of the PDF as it was made the first time
        'FileName' => 'Varchar(255)',
        'FileHash' => 'Varchar(64)', // of the asset store; empty when the file couldn't be saved
    ];

    private static array $has_one = [
        'Document' => DataObject::class, // polymorphic: a ShopInvoice or ShopCreditMemo
    ];

    private static array $indexes = [
        'Document' => ['type' => 'unique', 'columns' => ['DocumentID', 'DocumentClass']],
    ];

    public static function of(DataObject $document): ?self
    {
        return self::get()->filter(['DocumentID' => $document->ID, 'DocumentClass' => $document->ClassName])->first();
    }

    /**
     * @param ShopInvoice|ShopCreditMemo $document
     * @param string $html the whole page
     */
    public static function record(DataObject $document, string $html, bool $whenIssued): self
    {
        $meta = sprintf(
            '<meta name="dcterms.created" content="%s" /><meta name="silvershop-paper" content="%s" />',
            date('c'),
            SiteConfig::current_site_config()->InvoicePaperSizeOrDefault()
        );
        $head = stripos($html, '</head>');

        $frozen = self::create();
        $frozen->DocumentID = $document->ID;
        $frozen->DocumentClass = $document->ClassName;
        $frozen->WhenIssued = $whenIssued;
        $frozen->Page = substr_replace($html, $meta, $head ?: 0, 0);
        // Nobody can guess the folder, for a server that is set up wrong and gives protected files to everybody.
        $frozen->FileName = sprintf('invoicing/%s/%s/%s', date('Y'), bin2hex(random_bytes(16)), $document->PdfFileName());

        try {
            $frozen->Page = FrozenDocumentImage::takeFrom($frozen->Page);
            $frozen->write();
        } catch (Throwable $e) {
            // Somebody else opened it at the same moment?
            $other = self::of($document);
            if ($other) {
                return $other;
            }
            self::log('The page could not be recorded', $document, $e);
        }

        return $frozen;
    }

    public function html(): string
    {
        return FrozenDocumentImage::putBack((string) $this->Page);
    }

    public function pdf(): string
    {
        $kept = $this->keptFile();
        if ($kept !== null) {
            return $kept;
        }

        $pdf = PdfRenderer::pdf($this->html());
        if (!$this->isInDB()) {
            return $pdf;
        }

        $checksum = hash('sha256', $pdf);
        if ($this->Checksum && $this->Checksum !== $checksum) {
            // The same page in a file that isn't the one that was sent, for example by a newer dompdf. Not saved: the real one
            // may still come back from a backup.
            self::log('The PDF is gone or damaged. Put it back from a backup: ' . $this->FileName, $this);

            return $pdf;
        }

        $this->Checksum = $checksum;
        try {
            $this->keep($pdf);
        } catch (Throwable $e) {
            self::log('The PDF could not be saved', $this, $e);
        }
        try {
            $this->write();
        } catch (Throwable $e) {
            self::log('The checksum of the PDF could not be saved', $this, $e);
        }

        return $pdf;
    }

    /**
     * Whether the file as it was made the first time is there.
     */
    public function hasFile(): bool
    {
        return $this->keptFile() !== null;
    }

    private function keptFile(): ?string
    {
        if (!$this->Checksum || !$this->FileHash) {
            return null;
        }

        try {
            $pdf = (string) Injector::inst()->get(AssetStore::class)->getAsString($this->FileName, $this->FileHash);
        } catch (Throwable $e) {
            self::log('The PDF could not be read', $this, $e);

            return null;
        }

        return hash_equals($this->Checksum, hash('sha256', $pdf)) ? $pdf : null;
    }

    private function keep(string $pdf): void
    {
        $store = Injector::inst()->get(AssetStore::class);
        // A damaged file has to go first: the store remembers which file it has there, and doesn't look again.
        if ($this->FileHash) {
            $store->delete($this->FileName, $this->FileHash);
        }
        $file = $store->setFromString($pdf, $this->FileName, null, null, [
            'visibility' => AssetStore::VISIBILITY_PROTECTED,
            'conflict' => AssetStore::CONFLICT_OVERWRITE,
        ]);
        // A full disk can leave half a file without an error.
        if ((string) $store->getAsString($file['Filename'], $file['Hash']) !== $pdf) {
            $store->delete($file['Filename'], $file['Hash']);
            throw new RuntimeException('The saved file is not the same.');
        }

        $this->FileName = $file['Filename'];
        $this->FileHash = $file['Hash'];
    }

    private static function log(string $problem, DataObject $document, ?Throwable $e = null): void
    {
        $document = $document instanceof self ? $document->Document() : $document;
        Injector::inst()->get(LoggerInterface::class)->error(
            sprintf('Invoicing, %s: %s', $document->Number, $problem),
            $e ? ['exception' => $e] : []
        );
    }

    protected function onBeforeWrite(): void
    {
        parent::onBeforeWrite();

        if (!$this->isInDB()) {
            return;
        }
        $changed = $this->getChangedFields(true, DataObject::CHANGE_VALUE);
        unset($changed['FileName'], $changed['FileHash'], $changed['LastEdited']);
        if (isset($changed['Checksum']) && !$changed['Checksum']['before']) {
            unset($changed['Checksum']);
        }
        if ($changed) {
            throw ValidationException::create('A recorded document can\'t be changed.');
        }
    }

    protected function onAfterDelete(): void
    {
        parent::onAfterDelete();

        if ($this->FileHash) {
            Injector::inst()->get(AssetStore::class)->delete($this->FileName, $this->FileHash);
        }
    }

    public function canView($member = null): bool
    {
        return (bool) $this->Document()?->canView($member);
    }

    public function canEdit($member = null): bool
    {
        return false;
    }

    public function canDelete($member = null): bool
    {
        return false;
    }

    public function canCreate($member = null, $context = []): bool
    {
        return false;
    }
}
