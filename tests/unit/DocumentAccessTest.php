<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Extension\OrderManipulationExtension;
use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\FrozenDocument;
use SilverShop\Invoicing\InvoiceService;
use SilverShop\Model\Order;
use SilverStripe\Assets\Dev\TestAssetStore;
use SilverStripe\Control\HTTPResponse;
use SilverStripe\Dev\FunctionalTest;
use SilverStripe\ORM\DB;
use SilverStripe\Security\Member;

/**
 * Who can open a document, and that the kept file has no other way in.
 */
class DocumentAccessTest extends FunctionalTest
{
    use DocumentTestHelpers;

    protected $usesDatabase = true;

    protected $autoFollowRedirection = false;

    protected static $required_extensions = [
        Order::class => [TestGuestTokenExtension::class],
    ];

    private Order $order;

    /** @var string[] */
    private array $urls;

    protected function setUp(): void
    {
        parent::setUp();
        TestAssetStore::activate('DocumentAccessTest');
        $this->setUpShop();
        $this->order = $this->order();
        $this->urls = [
            'invoicing/invoice/' . InvoiceService::invoiceForOrder($this->order)->ID,
            'invoicing/creditmemo/' . CreditMemoService::creditMemoForOrder($this->order)->ID,
        ];
        $this->logOut();
    }

    protected function tearDown(): void
    {
        TestAssetStore::reset();
        parent::tearDown();
    }

    public function testStaff(): void
    {
        $this->logInWithPermission('CMS_ACCESS_CMSMain');
        $this->assertAccess(200);
    }

    public function testMemberWithoutPermission(): void
    {
        $this->logInWithPermission('SOMETHING_ELSE');
        $this->assertAccess(404);
    }

    public function testCustomer(): void
    {
        $owner = Member::create(['Email' => 'anna@example.com']);
        $owner->write();
        $this->setOrder('MemberID', $owner->ID);
        $this->logInAs($owner);
        $this->assertAccess(200);

        $other = Member::create(['Email' => 'other@example.com']);
        $other->write();
        $this->logInAs($other);
        $this->assertAccess(404);
    }

    public function testGuest(): void
    {
        $this->assertAccess(302);
        // The same for a document that doesn't exist.
        $this->assertSame(302, $this->get('invoicing/invoice/999999/pdf')->getStatusCode());
    }

    public function testGuestWithTheOrderOfThisVisit(): void
    {
        $session = OrderManipulationExtension::config()->get('sessname');
        $this->session()->set($session, [999999 => 999999]);
        $this->assertAccess(302);

        $this->session()->set($session, [$this->order->ID => $this->order->ID]);
        $this->assertAccess(200);
    }

    public function testGuestWithAKey(): void
    {
        // An order without a key isn't open to everybody who leaves it empty.
        $this->assertAccess(302, '?t=');

        $this->setOrder('GuestToken', 'abcdef0123456789');
        $this->assertAccess(200, '?t=abcdef0123456789');
        foreach (['', '?t=', '?t=abcdef', '?t[]=abcdef0123456789', '?t=ABCDEF0123456789'] as $wrong) {
            $this->assertAccess(302, $wrong);
        }

        $link = InvoiceService::invoiceForOrder($this->reload($this->order))->PdfLink();
        $this->assertStringEndsWith('/pdf?t=abcdef0123456789', $link);
        $this->assertSame(200, $this->get($link)->getStatusCode());
    }

    public function testDraftIsForStaff(): void
    {
        $owner = Member::create(['Email' => 'anna@example.com']);
        $owner->write();
        $this->setOrder('MemberID', $owner->ID);
        $this->setOrder('GuestToken', 'abcdef0123456789');
        $this->order = $this->order(['MemberID' => $owner->ID, 'GuestToken' => 'abcdef0123456789']);
        $draft = InvoiceService::invoiceForItems($this->order, [$this->order->Items()->first()->ID => 1]);
        $url = 'invoicing/invoice/' . $draft->ID . '/pdf';

        $this->assertSame(302, $this->get($url . '?t=abcdef0123456789')->getStatusCode());
        $this->logInAs($owner);
        $this->assertSame(404, $this->get($url)->getStatusCode());
        $this->logInWithPermission('CMS_ACCESS');
        $this->assertSame(200, $this->get($url)->getStatusCode());
    }

    /**
     * The address that the asset store would give the file.
     */
    public function testKeptFileHasNoAddressOfItsOwn(): void
    {
        $this->logInWithPermission('ADMIN');
        $this->assertAccess(200);
        $frozen = FrozenDocument::get()->first();
        $this->assertNotEmpty($frozen->FileHash);
        $this->assertMatchesRegularExpression('~^invoicing/\d{4}/[0-9a-f]{32}/INV-\d{4}-\d{5}\.pdf$~', $frozen->FileName);

        $path = dirname($frozen->FileName) . '/' . substr($frozen->FileHash, 0, 10) . '/' . basename($frozen->FileName);
        $this->assertFileExists(TestAssetStore::base_path() . '/.protected/' . $path);
        $this->assertFileDoesNotExist(TestAssetStore::base_path() . '/' . $path);
        $this->assertFileDoesNotExist(TestAssetStore::base_path() . '/' . $frozen->FileName);
        foreach ([$path, $frozen->FileName, '.protected/' . $path] as $address) {
            $this->assertGreaterThanOrEqual(400, $this->get('assets/' . $address)->getStatusCode(), $address);
        }
    }

    private function assertAccess(int $code, string $query = ''): void
    {
        foreach ($this->urls as $url) {
            foreach (['', '/pdf'] as $format) {
                $response = $this->get($url . $format . $query);
                $this->assertSame($code, $response->getStatusCode(), $url . $format . $query);
                $this->assertSame($code === 200, $this->isDocument($response));
            }
        }
    }

    private function isDocument(HTTPResponse $response): bool
    {
        $body = (string) $response->getBody();

        return str_starts_with($body, '%PDF') || str_contains($body, 'Customer Street 1');
    }

    private function setOrder(string $field, string|int $value): void
    {
        DB::prepared_query('UPDATE "SilverShop_Order" SET "' . $field . '" = ? WHERE "ID" = ?', [$value, $this->order->ID]);
        $this->order = $this->reload($this->order);
    }
}
