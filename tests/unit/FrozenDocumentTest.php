<?php

namespace SilverShop\Invoicing\Tests;

use Dompdf\Dompdf;
use RuntimeException;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\DocumentEmailService;
use SilverShop\Invoicing\DocumentNumberSequence;
use SilverShop\Invoicing\FrozenDocument;
use SilverShop\Invoicing\FrozenDocumentImage;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\PdfRenderer;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Model\Address;
use SilverShop\Model\Order;
use SilverStripe\Admin\LeftAndMain;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Assets\Storage\AssetStore;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Core\Validation\ValidationException;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\Dev\TestOnly;
use SilverStripe\i18n\Messages\MessageProvider;
use SilverStripe\Omnipay\Helper\ErrorHandling;
use SilverStripe\Omnipay\Service\ServiceResponse;
use SilverStripe\ORM\DataObject;
use SilverStripe\ORM\DB;
use SilverStripe\View\SSViewer;

/**
 * An issued invoice or credit memo stays what it was, whatever the shop changes and whatever fails.
 */
class FrozenDocumentTest extends FunctionalTest
{
    use DocumentTestHelpers;

    private const THEME = 'silvershop-suite/invoicing:/tests/changed-theme';

    protected $usesDatabase = true;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('FrozenDocumentTest');
        $this->setUpShop();
        $this->logInWithPermission('CMS_ACCESS');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testPageStaysTheSame(): void
    {
        $order = $this->order();
        $urls = [
            'invoicing/invoice/' . InvoiceService::invoiceForOrder($order)->ID,
            'invoicing/creditmemo/' . CreditMemoService::creditMemoForOrder($order)->ID,
        ];
        $before = array_map(fn (string $url): string => $this->get($url)->getBody(), $urls);
        $this->assertStringContainsString('Old Street 1', $before[0]);
        $this->assertStringContainsString('Customer Street 1', $before[1]);
        $this->assertStringContainsString('src="data:image/png;base64,', $before[0]);

        $this->changeEverything($order);
        $this->assertSame($before, array_map(fn (string $url): string => $this->get($url)->getBody(), $urls));
    }

    public function testPdfStaysTheSameByteForByte(): void
    {
        $order = $this->order();
        $urls = [
            'invoicing/invoice/' . InvoiceService::invoiceForOrder($order)->ID . '/pdf',
            'invoicing/creditmemo/' . CreditMemoService::creditMemoForOrder($order)->ID . '/pdf',
        ];
        $before = array_map(fn (string $url): string => $this->get($url)->getBody(), $urls);
        $this->assertStringStartsWith('%PDF', $before[0]);

        $this->changeEverything($order);
        $this->assertSame(
            array_map('sha1', $before),
            array_map(fn (string $url): string => sha1($this->get($url)->getBody()), $urls)
        );
    }

    public function testNobodyOpenedItBeforeTheShopChanged(): void
    {
        $order = $this->order();
        $opened = InvoiceService::invoiceForOrder($order);
        $page = FrozenDocument::of($opened)->html();
        $this->changeEverything($order);

        $this->assertSame($page, $this->get('invoicing/invoice/' . $opened->ID)->getBody());
        $pdf = $this->get('invoicing/invoice/' . $opened->ID . '/pdf')->getBody();
        $this->assertSame(sha1(PdfRenderer::pdf($page)), sha1($pdf));
    }

    public function testEverybodyGetsTheSameFile(): void
    {
        $this->shop(['InvoiceEmailOnIssue' => true]);
        $order = $this->order();
        $invoice = InvoiceService::invoiceForOrder($order);
        $sent = $this->findEmail('anna@example.com')['AttachedFiles'][0];
        $this->assertSame($invoice->Number . '.pdf', $sent['filename']);

        $this->changeEverything($order);
        $opened = $this->get('invoicing/invoice/' . $invoice->ID . '/pdf')->getBody();
        $this->assertSame(sha1($sent['contents']), sha1($opened));

        $this->clearEmails();
        $this->assertTrue(DocumentEmailService::send($this->reload($invoice)));
        $sentAgain = $this->findEmail('changed@example.com')['AttachedFiles'][0];
        $this->assertSame(sha1($sent['contents']), sha1($sentAgain['contents']));

        // And the file that is kept.
        $frozen = FrozenDocument::of($invoice);
        $kept = Injector::inst()->get(AssetStore::class)->getAsString($frozen->FileName, $frozen->FileHash);
        $this->assertSame(sha1($sent['contents']), sha1((string) $kept));
        $this->assertSame(hash('sha256', $sent['contents']), $frozen->Checksum);

        // Code that still makes it from the page (order-notifications).
        $this->assertSame(sha1($sent['contents']), sha1(PdfRenderer::pdf($this->reload($invoice)->forTemplate())));
    }

    public function testCustomerAndOrderAreDeleted(): void
    {
        $order = $this->order();
        $invoice = InvoiceService::invoiceForOrder($order);
        $before = $this->get('invoicing/invoice/' . $invoice->ID)->getBody();
        Address::get()->removeAll();
        $order->delete();

        $this->assertSame($before, $this->get('invoicing/invoice/' . $invoice->ID)->getBody());
    }

    public function testDraftFollowsTheShopUntilItIsIssued(): void
    {
        $order = $this->order();
        $draft = InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 5]);
        $this->assertNull($draft->freeze());
        $this->assertStringContainsString('Old Street 1', $this->get('invoicing/invoice/' . $draft->ID)->getBody());
        $this->assertStringStartsWith('%PDF', $this->get('invoicing/invoice/' . $draft->ID . '/pdf')->getBody());
        $this->assertNull(FrozenDocument::of($draft));

        $this->shop(['InvoiceSellerAddress' => 'Second Street 2']);
        $this->assertStringContainsString('Second Street 2', $this->get('invoicing/invoice/' . $draft->ID)->getBody());
        $this->reload($draft)->issue();
        $this->shop(['InvoiceSellerAddress' => 'Third Street 3']);
        $page = $this->get('invoicing/invoice/' . $draft->ID)->getBody();
        $this->assertStringContainsString('Second Street 2', $page);
        $this->assertStringNotContainsString('Third Street 3', $page);
        $this->assertTrue((bool) FrozenDocument::of($draft)->WhenIssued);
    }

    public function testRecordCantBeChanged(): void
    {
        $frozen = FrozenDocument::of(InvoiceService::invoiceForOrder($this->order()));
        $frozen->pdf();
        foreach (['Page' => 'x', 'Checksum' => 'x', 'WhenIssued' => false] as $field => $value) {
            $copy = $this->reload($frozen);
            $copy->$field = $value;
            try {
                $copy->write();
                $this->fail($field . ' could be changed');
            } catch (ValidationException $e) {
                $this->assertNotSame($value, $this->reload($frozen)->$field);
            }
        }
    }

    public function testLogoIsSavedOnce(): void
    {
        InvoiceService::invoiceForOrder($this->order());
        InvoiceService::invoiceForOrder($this->order());

        $this->assertCount(2, FrozenDocument::get());
        $this->assertCount(1, FrozenDocumentImage::get());
        $this->assertStringNotContainsString('base64', FrozenDocument::get()->first()->Page);
        $this->assertStringContainsString('src="data:image/png;base64,', FrozenDocument::get()->first()->html());
    }

    /**
     * Staff issue it in the CMS, where other templates are active than on the website.
     */
    public function testTemplateOfTheThemeIsUsedInTheCMS(): void
    {
        Config::modify()->set(SSViewer::class, 'themes', [self::THEME, '$default']);
        $admin = LeftAndMain::config()->uninherited('admin_themes');
        SSViewer::set_themes($admin);
        $invoice = InvoiceService::invoiceForOrder($this->order());

        $this->assertSame($admin, SSViewer::get_themes());
        $this->assertStringContainsString('Template of the theme, ' . $invoice->Number, $invoice->forTemplate());
    }

    public function testLostFileIsMadeAgain(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $url = 'invoicing/invoice/' . $invoice->ID . '/pdf';
        $before = $this->get($url)->getBody();

        unlink($this->keptFile($invoice));
        $this->assertStringContainsString('not in the protected files', $invoice->FrozenSummary());
        $this->assertSame(sha1($before), sha1($this->get($url)->getBody()));
        $this->assertFileExists($this->keptFile($invoice));
        $this->assertStringContainsString('The PDF is kept', $invoice->FrozenSummary());
    }

    public function testDamagedFileIsNotGiven(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $url = 'invoicing/invoice/' . $invoice->ID . '/pdf';
        $before = $this->get($url)->getBody();

        chmod($this->keptFile($invoice), 0600);
        file_put_contents($this->keptFile($invoice), '%PDF changed by somebody');
        $this->assertSame(sha1($before), sha1($this->get($url)->getBody()));
        $this->assertSame(sha1($before), sha1_file($this->keptFile($invoice)));
    }

    /**
     * A newer dompdf can make another file of the same page. The first one is the real one and may be in a backup.
     */
    public function testLostFileThatCantBeMadeTheSame(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $url = 'invoicing/invoice/' . $invoice->ID . '/pdf';
        $before = $this->get($url)->getBody();
        $file = $this->keptFile($invoice);
        rename($file, $file . '.backup');

        $this->replaceDompdf(OtherDompdf::class);
        $other = $this->get($url)->getBody();
        $this->assertStringStartsWith('%PDF', $other);
        $this->assertNotSame(sha1($before), sha1($other));
        $this->assertStringContainsString(hash('sha256', $before), $invoice->FrozenSummary());
        $this->assertStringContainsString('not in the protected files', $invoice->FrozenSummary());

        rename($file . '.backup', $file);
        $this->assertSame(sha1($before), sha1($this->get($url)->getBody()));
    }

    public function testFullDisk(): void
    {
        $this->shop(['InvoiceEmailOnIssue' => true]);
        foreach ([FullDiskStore::class, HalfAFileStore::class] as $class) {
            $this->clearEmails();
            $store = $this->useStore($class);
            $invoice = InvoiceService::invoiceForOrder($this->order());
            $sent = $this->findEmail('anna@example.com')['AttachedFiles'][0]['contents'];
            $this->assertStringStartsWith('%PDF', $sent);
            $this->assertEmpty(FrozenDocument::of($invoice)->FileHash);

            // There is room again.
            Injector::inst()->registerService($store, AssetStore::class);
            $this->shop(['InvoiceSellerAddress' => $class]);
            $this->assertSame(sha1($sent), sha1($this->get('invoicing/invoice/' . $invoice->ID . '/pdf')->getBody()));
            $this->assertSame(sha1($sent), sha1_file($this->keptFile($invoice)));
        }
    }

    /**
     * Core places the order after the payment is saved, and the invoice is made while it is saved.
     */
    public function testFailingPdfDoesntStopAPayment(): void
    {
        $this->shop(['InvoiceEmailOnIssue' => true]);
        $this->replaceDompdf(BrokenDompdf::class);
        $first = $this->checkout();

        $this->assertNull($this->findEmail('anna@example.com', null, '/invoice/i'));
        $this->assertEmpty($first->EmailSent);

        $this->replaceDompdf(Dompdf::class);
        $this->clearEmails();
        $second = $this->checkout();
        $this->assertNotNull($this->findEmail('anna@example.com', null, '/invoice/i'));
        $this->assertSame([1, 2], [(int) substr($first->Number, -5), (int) substr($second->Number, -5)]);
        $this->assertSame(3, (int) DocumentNumberSequence::get()->filter('SeriesKey:StartsWith', 'INV')->first()->NextNumber);

        $this->assertStringStartsWith('%PDF', $this->get('invoicing/invoice/' . $first->ID . '/pdf')->getBody());
    }

    public function testFailingTemplateDoesntStopAPayment(): void
    {
        $provider = Injector::inst()->get(MessageProvider::class);
        Injector::inst()->registerService($this->texts(static fn () => throw new RuntimeException('No texts')), MessageProvider::class);
        $payment = $this->pay($this->order(), 50);
        Injector::inst()->registerService($provider, MessageProvider::class);

        $this->assertSame('Captured', $this->reload($payment)->Status);
        $invoice = ShopInvoice::get()->filter('PaymentID', $payment->ID)->first();
        $this->assertNotEmpty($invoice->Number);
        $this->assertNull(FrozenDocument::of($invoice));

        // Recorded when it is opened, and the CMS says so.
        $this->assertStringContainsString('Old Street 1', $this->get('invoicing/invoice/' . $invoice->ID)->getBody());
        $this->assertFalse((bool) FrozenDocument::of($invoice)->WhenIssued);
    }

    public function testInvoiceOfAnOrderThatIsPlacedAfterThePayment(): void
    {
        $this->shop(['InvoiceEmailOnIssue' => true]);
        Config::modify()->set(Order::class, 'order_numbering_enabled', true);
        $invoice = $this->checkout();
        $order = $this->reload($invoice->Order());

        $this->assertMatchesRegularExpression('/^ORD-\d{4}-00001$/', $order->Reference);
        $page = $this->get('invoicing/invoice/' . $invoice->ID)->getBody();
        $this->assertStringContainsString('Order ' . $order->Reference, $page);
        $this->assertStringContainsString('<span class="badge">Paid</span>', $page);
        $this->assertMatchesRegularExpression('/^ORD-\d{4}-00002$/', $this->checkout()->Order()->Reference);
    }

    public function testRolledBackTransactionLeavesNothing(): void
    {
        if (!DB::get_conn()->supportsTransactions() || !DB::get_conn()->supportsSavepoints()) {
            $this->markTestSkipped('needs nested transactions');
        }
        $order = $this->order();
        try {
            DB::get_conn()->withTransaction(function () use ($order): void {
                InvoiceService::invoiceForOrder($order);
                throw new RuntimeException('Something else went wrong');
            });
        } catch (RuntimeException $e) {
            DataObject::flush_and_destroy_cache();
        }

        $this->assertCount(0, ShopInvoice::get());
        $this->assertCount(0, FrozenDocument::get());
        $this->assertStringEndsWith('-00001', InvoiceService::invoiceForOrder($order)->Number);
    }

    public function testDraftCanBeThrownAway(): void
    {
        $order = $this->order();
        $draft = InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 5]);
        InvoiceService::invoiceForOrder($order);
        $this->reload($draft)->delete();

        $this->assertCount(1, ShopInvoice::get());
        $this->assertCount(1, FrozenDocument::get());
    }

    public function testAllDocumentsInOneFile(): void
    {
        $order = $this->order();
        $documents = [InvoiceService::invoiceForOrder($order), CreditMemoService::creditMemoForOrder($order)];

        $this->assertStringStartsWith('%PDF', PdfRenderer::combined($documents));
    }

    public function testDeletingADocumentDeletesItsFile(): void
    {
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $invoice->PdfData();
        $file = $this->keptFile($invoice);
        $this->reload($invoice)->delete();

        $this->assertCount(0, FrozenDocument::get());
        $this->assertFileDoesNotExist($file);
    }

    /**
     * Everything on the page that comes from somewhere else.
     */
    private function changeEverything(Order $order): void
    {
        $this->shop([
            'Title' => 'New title',
            'InvoiceSellerName' => 'New Shop Ltd',
            'InvoiceSellerAddress' => 'New Street 2',
            'InvoiceVatNumber' => 'NL999999999B99',
            'InvoiceRegistrationNumber' => '99999999',
            'InvoiceFooterText' => 'New footer',
            'InvoicePaperSize' => 'Letter',
            'InvoiceLogoID' => $this->image('new.png', [0, 0, 200])->ID,
        ]);
        foreach (Address::get() as $address) {
            $address->update(['Surname' => 'New', 'Address' => 'Moved Street 9', 'City' => 'Newtown', 'PostalCode' => 'CT2 2BB']);
            $address->write();
        }
        $order = $this->reload($order);
        $order->update(['Surname' => 'New', 'Email' => 'changed@example.com', 'Reference' => 'CHANGED']);
        $order->write();
        $this->pay($order, 50, 'Refunded');
        foreach (['Invoice', 'CreditMemo'] as $table) {
            DB::query('UPDATE "SilverShop_' . $table . '" SET "CustomerNote" = \'New note\'');
        }

        Injector::inst()->registerService($this->texts(static fn (): string => 'New text'), MessageProvider::class);
        Config::modify()->set(SSViewer::class, 'themes', [self::THEME, '$default']);
        DataObject::flush_and_destroy_cache();
    }

    private function texts(callable $text): MessageProvider
    {
        return new class ($text) implements MessageProvider {
            public function __construct(private $text)
            {
            }

            public function translate($entity, $default, $injection)
            {
                return str_contains($entity, 'Invoicing') ? ($this->text)() : $default;
            }

            public function pluralise($entity, $default, $injection, $count)
            {
                return $this->translate($entity, $default, $injection);
            }
        };
    }

    /**
     * Pays a cart the way omnipay does it: the payment is saved, then core places the order.
     */
    private function checkout(): ShopInvoice
    {
        $order = $this->order(['Status' => 'Cart']);
        $this->assertTrue($order->IsCart());
        $payment = $this->pay($order, 50);
        $response = new ServiceResponse($payment);
        ErrorHandling::safeExtend($payment, 'onCaptured', $response);

        $this->assertSame('Captured', $this->reload($payment)->Status);
        $this->assertSame('Paid', $this->reload($order)->Status);

        return ShopInvoice::get()->filter('PaymentID', $payment->ID)->first();
    }

    private function keptFile(ShopInvoice $invoice): string
    {
        $frozen = FrozenDocument::of($invoice);
        $this->assertNotEmpty($frozen->FileHash);

        return sprintf(
            '%s/.protected/%s/%s/%s',
            TestAssetStore::base_path(),
            dirname($frozen->FileName),
            substr($frozen->FileHash, 0, 10),
            basename($frozen->FileName)
        );
    }

    private function replaceDompdf(string $class): void
    {
        Injector::inst()->load([Dompdf::class => ['class' => $class]]);
    }

    private function useStore(string $class): AssetStore
    {
        $good = Injector::inst()->get(AssetStore::class);
        $bad = new $class();
        $bad->setPublicFilesystem($good->getPublicFilesystem());
        $bad->setProtectedFilesystem($good->getProtectedFilesystem());
        $bad->setPublicResolutionStrategy($good->getPublicResolutionStrategy());
        $bad->setProtectedResolutionStrategy($good->getProtectedResolutionStrategy());
        Injector::inst()->registerService($bad, AssetStore::class);

        return $good;
    }
}

class BrokenDompdf extends Dompdf implements TestOnly
{
    public function render()
    {
        throw new RuntimeException('No PDF today');
    }
}

class OtherDompdf extends Dompdf implements TestOnly
{
    public function output($options = [])
    {
        return parent::output($options) . "\n% another version";
    }
}

class FullDiskStore extends TestAssetStore implements TestOnly
{
    public function setFromString($data, $filename, $hash = null, $variant = null, $config = [])
    {
        throw new RuntimeException('No space left on device');
    }
}

class HalfAFileStore extends TestAssetStore implements TestOnly
{
    public function setFromString($data, $filename, $hash = null, $variant = null, $config = [])
    {
        return parent::setFromString(substr($data, 0, 1000), $filename, sha1($data), $variant, $config);
    }
}
