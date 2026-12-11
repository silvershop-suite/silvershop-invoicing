<?php

namespace SilverShop\Invoicing\Tests;

use SilverShop\Invoicing\InvoiceService;
use SilverShop\Invoicing\ShopCreditMemo;
use SilverShop\Invoicing\ShopInvoice;
use SilverShop\Model\Order;
use SilverStripe\Dev\SapphireTest;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;
use SilverStripe\ORM\Connect\MySQLDatabase;
use SilverStripe\ORM\DB;

/**
 * Two processes at the same moment, on a real MySQL server. SQLite has one writer at a time, so there it is skipped.
 */
class ConcurrentPaymentsTest extends SapphireTest
{
    use AmountTestHelpers {
        setUp as private setUpAmounts;
    }

    private const ROUNDS = 8;

    protected $usesDatabase = true;

    /**
     * The other processes have to see the orders.
     */
    protected $usesTransactions = false;

    protected static $extra_dataobjects = [ExclusiveTaxTestModifier::class, NamedTestModifier::class, TestDetailedOrderItem::class];

    protected function setUp(): void
    {
        $this->setUpAmounts();
        if (!DB::get_conn() instanceof MySQLDatabase) {
            $this->markTestSkipped('needs MySQL');
        }
    }

    public function testTwoPaymentsOfOneOrder(): void
    {
        $this->assertEachOrderIsInvoicedOnce(fn (Order $order): array => [
            ['confirm', $this->pending($order, 20)],
            ['confirm', $this->pending($order, 30)],
        ]);
    }

    public function testOnePaymentConfirmedTwice(): void
    {
        $this->assertEachOrderIsInvoicedOnce(function (Order $order): array {
            $payment = $this->pending($order, 50);

            return [['confirm', $payment], ['confirm', $payment]];
        });
    }

    /**
     * Staff press "Issue" when the customer pays. One of them is first, and the other one can't do it again.
     */
    public function testDraftIsIssuedDuringThePayment(): void
    {
        $this->assertEachOrderIsInvoicedOnce(fn (Order $order): array => [
            ['confirm', $this->pending($order, 50)],
            ['issue', InvoiceService::invoiceForItems($order, [$order->Items()->first()->ID => 5])->ID],
        ], '/^issue: .*(already issued|not invoiced yet)/');
    }

    /**
     * Staff press "Cancel invoice" when the provider confirms the refund.
     */
    public function testInvoiceIsCancelledDuringTheRefund(): void
    {
        $orders = [];
        $jobs = [[], []];
        for ($i = 0; $i < self::ROUNDS; $i++) {
            $orders[] = $order = $this->mugs();
            $payment = $this->purchase($order, 50);
            $jobs[0][] = ['refunded', (int) $payment->ID];
            $jobs[1][] = ['cancel', (int) $this->invoices($order)[0]->ID];
        }
        $this->runTogether($jobs);

        foreach ($orders as $order) {
            $this->assertInvoiced($order, 0);
            $this->assertCount(1, $this->memos($order));
        }
        $this->assertNumbers(ShopCreditMemo::get()->filter('Status', 'Issued')->column('Number'), self::ROUNDS);
    }

    /**
     * @param callable(Order): array{array{string, int}, array{string, int}} $jobs for each process
     */
    private function assertEachOrderIsInvoicedOnce(callable $jobs, string $allowed = '/^$/'): void
    {
        $orders = [];
        $perProcess = [[], []];
        for ($i = 0; $i < self::ROUNDS; $i++) {
            $orders[] = $order = $this->mugs();
            // As in a checkout: the order is placed after the payment.
            DB::prepared_query(
                'UPDATE "SilverShop_Order" SET "Status" = ?, "Reference" = NULL WHERE "ID" = ?',
                ['Cart', $order->ID]
            );
            foreach ($jobs($this->reload($order)) as $process => $job) {
                $perProcess[$process][] = $job;
            }
        }
        $this->runTogether($perProcess, $allowed);

        $references = [];
        foreach ($orders as $order) {
            $this->assertCount(1, $this->invoices($order));
            $this->assertInvoiced($order, 50);
            $this->assertSame('Paid', $this->reload($order)->Status);
            $references[] = $this->reload($order)->Reference;
            $this->assertStringContainsString('Order ' . end($references), $this->invoices($order)[0]->forTemplate());
        }
        $this->assertCount(self::ROUNDS, array_unique($references));
        $this->assertNumbers(ShopInvoice::get()->filter('Status', 'Issued')->column('Number'), self::ROUNDS);
    }

    /**
     * Without a gap and without a double.
     */
    private function assertNumbers(array $numbers, int $count): void
    {
        $last = array_map(static fn (string $number): int => (int) substr($number, -5), $numbers);
        sort($last);
        $this->assertSame(range(1, $count), $last);
    }

    private function pending(Order $order, float $amount): int
    {
        $payment = Payment::create()->init('Dummy', $amount, 'EUR');
        $payment->OrderID = $order->ID;
        $payment->TransactionReference = uniqid();
        $payment->write();
        // Skips the test when the other process can't confirm it.
        $this->service($payment, ServiceFactory::INTENT_PURCHASE);
        $payment->Status = 'PendingPurchase';

        return (int) $payment->write();
    }

    /**
     * @param array<int, list<array{string, int}>> $perProcess
     */
    private function runTogether(array $perProcess, string $allowed = '/^$/'): void
    {
        $start = microtime(true) + 4;
        $environment = ['SS_DATABASE_NAME' => DB::get_conn()->getSelectedDatabase()] + getenv();
        $processes = [];
        foreach ($perProcess as $jobs) {
            $process = proc_open(
                [PHP_BINARY, dirname(__DIR__) . '/concurrency/worker.php', (string) $start, json_encode($jobs)],
                [1 => ['pipe', 'w'], 2 => ['redirect', 1]],
                $pipes,
                BASE_PATH,
                $environment
            );
            $processes[] = [$process, $pipes[1], count($jobs)];
        }
        foreach ($processes as [$process, $pipe, $count]) {
            $output = array_filter(explode("\n", (string) stream_get_contents($pipe)));
            proc_close($process);
            $this->assertCount($count, $output, implode("\n", $output));
            foreach ($output as $line) {
                $this->assertTrue($line === 'ok' || preg_match($allowed, $line) === 1, $line);
            }
        }
    }
}
