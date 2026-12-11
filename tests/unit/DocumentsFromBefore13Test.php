<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\FreezeDocumentsTask;
use SilverShop\Invoicing\FrozenDocument;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\ORM\DB;
use SilverStripe\ORM\FieldType\DBDatetime;
use SilverStripe\PolyExecution\PolyOutput;
use Symfony\Component\Console\Input\ArrayInput;
use Symfony\Component\Console\Input\InputDefinition;
use Symfony\Component\Console\Output\BufferedOutput;

/**
 * Documents that were issued by version 1.2 have no recorded page, and always said "Paid" or "Refunded".
 */
class DocumentsFromBefore13Test extends SapphireTest
{
    use DocumentTestHelpers;

    protected $usesDatabase = true;

    private ShopInvoice $invoice;

    private ShopCreditMemo $memo;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('DocumentsFromBefore13Test');
        $this->setUpShop();
        DBDatetime::set_mock_now('2026-03-01 12:00:00');
        $invoice = InvoiceService::invoiceForOrder($this->order());
        $memo = CreditMemoService::creditMemoForInvoice($invoice);
        foreach (['Invoice', 'CreditMemo'] as $table) {
            DB::query('UPDATE "SilverShop_' . $table . '" SET "PaymentStatus" = NULL');
            DB::query('UPDATE "SilverShop_' . $table . 'Line" SET "Details" = NULL, "QuantityText" = NULL');
        }
        FrozenDocument::get()->removeAll();
        $this->invoice = $this->reload($invoice);
        $this->memo = $this->reload($memo);
        DBDatetime::set_mock_now('2026-12-10 12:00:00');
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        DBDatetime::clear_mock_now();
        parent::tearDown();
    }

    public function testKeepsWhatItSaid(): void
    {
        $html = $this->invoice->forTemplate();
        $this->assertStringContainsString('<span class="badge">Paid</span>', $html);
        $this->assertStringContainsString('<div class="doc">', $html);
        $this->assertStringContainsString('<table class="lines">', $html);
        $this->assertStringNotContainsString('To pay', $html);
        $this->assertStringNotContainsString('silvershop-page-label', $html);
        // What is true is next to it.
        $this->assertSame('Credited', $this->invoice->PaymentNow());

        $html = $this->memo->forTemplate();
        $this->assertStringContainsString('<span class="badge badge--refund">Refunded</span>', $html);
        $this->assertStringContainsString('<tr class="grand"><td>Refunded</td>', $html);
    }

    public function testOpeningItRecordsIt(): void
    {
        $this->assertStringContainsString('Not yet', $this->invoice->FrozenSummary());
        $before = $this->invoice->PdfData();
        $this->shop(['InvoiceSellerAddress' => 'New Street 2']);

        $this->assertSame(sha1($before), sha1($this->reload($this->invoice)->PdfData()));
        $this->assertStringStartsWith('Since Dec 10, 2026', $this->invoice->FrozenSummary());
        // The memo wasn't opened before the shop moved. That can't be undone, so the CMS asks to run the task.
        $this->assertStringContainsString('New Street 2', $this->memo->forTemplate());
    }

    public function testTaskRecordsAll(): void
    {
        $new = InvoiceService::invoiceForOrder($this->order());
        $rows = fn (): array => array_map(
            static fn (string $table): array => iterator_to_array(DB::query('SELECT * FROM "SilverShop_' . $table . '" ORDER BY "ID"')),
            ['Invoice', 'InvoiceLine', 'CreditMemo', 'CreditMemoLine', 'DocumentNumberSequence']
        );
        $before = $rows();
        $this->logInWithPermission('ADMIN');
        $this->assertSame([(int) $this->invoice->ID], array_map('intval', FreezeDocumentsTask::todo(ShopInvoice::class)->column('ID')));
        $this->assertStringContainsString('not recorded yet: 1.', FreezeDocumentsTask::notice(ShopInvoice::class)->getContent());

        $output = $this->runTask();
        $this->assertStringContainsString("Invoices: 1 recorded\nCredit memos: 1 recorded", $output);
        $this->assertSame($before, $rows(), 'not a single column of the documents themselves');
        $this->assertNull(FreezeDocumentsTask::notice(ShopInvoice::class));
        $this->assertNull(FreezeDocumentsTask::notice(ShopCreditMemo::class));
        $this->assertFalse((bool) FrozenDocument::of($this->invoice)->WhenIssued);
        $this->assertTrue((bool) FrozenDocument::of($new)->WhenIssued);
        $this->assertEmpty(FrozenDocument::of($this->invoice)->Checksum);

        $this->shop(['InvoiceSellerAddress' => 'New Street 2']);
        $this->assertStringContainsString('Old Street 1', $this->reload($this->memo)->forTemplate());

        $output = $this->runTask(['--pdf' => true]);
        $this->assertStringContainsString("Invoices: 0 recorded\nCredit memos: 0 recorded\n3 PDFs made", $output);
        foreach (FrozenDocument::get() as $frozen) {
            $this->assertTrue($frozen->hasFile());
        }
        $this->assertStringContainsString('0 PDFs made', $this->runTask(['--pdf' => true]));
    }

    private function runTask(array $options = []): string
    {
        $task = new FreezeDocumentsTask();
        $buffer = new BufferedOutput();
        $input = new ArrayInput($options, new InputDefinition($task->getOptions()));
        $task->run($input, new PolyOutput(PolyOutput::FORMAT_ANSI, wrappedOutput: $buffer));

        return $buffer->fetch();
    }
}
