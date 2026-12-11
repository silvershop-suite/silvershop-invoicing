<?php

/**
 * One of the processes of ConcurrentPaymentsTest: php worker.php <time to start> <jobs as JSON>
 *
 * Each job is [what to do, ID]. Job n starts n × 0.25 seconds after the start, at the same moment as in the other process.
 */

use SilverShop\Invoicing\CreditMemoService;
use SilverShop\Invoicing\ShopInvoice;
use SilverStripe\Control\Controller;
use SilverStripe\Control\HTTPRequest;
use SilverStripe\Control\Session;
use SilverStripe\Core\Config\Config;
use SilverStripe\Core\CoreKernel;
use SilverStripe\Core\Injector\Injector;
use SilverStripe\Omnipay\Model\Payment;
use SilverStripe\Omnipay\Service\ServiceFactory;

require getcwd() . '/vendor/autoload.php';
require getcwd() . '/vendor/silverstripe/cms/tests/bootstrap.php';

$kernel = new CoreKernel(BASE_PATH);
$kernel->boot(false);
Config::modify()->set(Payment::class, 'allowed_gateways', ['Dummy']);

// Core places an order in a request.
$request = new HTTPRequest('GET', '/');
$request->setSession(new Session([]));
Injector::inst()->registerService($request, HTTPRequest::class);
$controller = Controller::create();
$controller->setRequest($request);
$controller->pushCurrent();

foreach (json_decode($argv[2], true) as $number => [$job, $id]) {
    try {
        $record = $job === 'issue' || $job === 'cancel' ? ShopInvoice::get()->byID($id) : Payment::get()->byID($id);
        $service = $job === 'confirm' ? ServiceFactory::create()->getService($record, ServiceFactory::INTENT_PURCHASE) : null;
        usleep((int) max(0, ((float) $argv[1] + $number * 0.25 - microtime(true)) * 1000000));
        match ($job) {
            'confirm' => $service->complete(['transactionReference' => $record->TransactionReference], true)->isError()
                && throw new RuntimeException((string) $record->Messages()->last()?->Message),
            'refunded' => (function () use ($record): void {
                $record->Status = 'Refunded';
                $record->write();
            })(),
            'issue' => $record->issue(),
            'cancel' => CreditMemoService::creditMemoForInvoice($record),
        };
        echo "ok\n";
    } catch (Throwable $e) {
        echo $job . ': ' . $e::class . ': ' . strtok($e->getMessage(), "\n") . "\n";
    }
}
