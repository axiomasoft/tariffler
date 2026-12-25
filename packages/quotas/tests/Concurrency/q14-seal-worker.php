<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[, $schema, $windowId, $recipientId, $sellerKey, $environment, $billiumSourceKey] = $argv;

$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
ReservationHarness::configure($app, $schema);
$database = CentralConnection::database();

$seller = Ref::fromKey($sellerKey);
$billiumSource = Ref::fromKey($billiumSourceKey);
if ($seller === null || $billiumSource === null) {
    fwrite(STDERR, "Invalid seller or billium source ref.\n");
    exit(2);
}

$scope = new FeedScope(ReservationHarness::SPACE, $recipientId, $seller, $environment, $billiumSource);
$app->instance(DeliveryEvidence::class, new DatabaseDeliveryEvidence($app->make(StreamStore::class), $scope));

echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
Barrier::awaitSignal(STDIN, 'run', 30);

$result = $app->make(SealWindow::class)->seal(ReservationHarness::SPACE, $windowId);

echo json_encode([
    'reason' => $result->reason,
    'partition' => $result->partition,
    'generation' => $result->manifest?->generation,
    'prior_digest' => $result->manifest?->priorDigest,
    'out_through' => $result->manifest?->outThrough,
    'bills_count' => $result->manifest?->billsCount,
    'zero_billable' => $result->manifest?->zeroBillable,
    'digest' => $result->manifest?->digest,
], JSON_THROW_ON_ERROR).PHP_EOL;
