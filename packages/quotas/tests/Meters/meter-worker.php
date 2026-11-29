<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/../Concurrency/ReservationHarness.php';

[, $schema, $operation, $target] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
$fixture = Fixture::configure($app, $schema);
Config::set('tariffler.connection', 'pgsql::direct');
$db = CentralConnection::database(direct: true);
echo $db->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
if (trim((string) fgets(STDIN)) !== 'run') {
    throw new RuntimeException('Start barrier was not released.');
}

switch ($operation) {
    case 'acquire':
        $holder = $argv[4];
        $query = Fixture::query($holder);
        $identity = $fixture->identity($query, SeatOccupancy::ACQUIRE, 'race-'.$holder, SeatOccupancy::input($query, $target));
        $receipt = $app->make(SeatOccupancy::class)->acquireSeat($identity, $query, $target);
        $result = ['code' => $receipt->resultCode->value, 'body' => $receipt->resultBody, 'id' => $receipt->resultRef, 'holder' => $holder];
        break;
    case 'sample':
        $db->listen(static function (QueryExecuted $event): void {
            if (str_starts_with($event->sql, 'insert into "'.Fixture::PREFIX.'trf_source_inputs"')) {
                echo "written\n";
                if (trim((string) fgets(STDIN)) !== 'commit') {
                    throw new RuntimeException('Sample barrier was not released.');
                }
            }
        });
        $sample = new GaugeSample(Fixture::ref('series', 'storage'), 'racing-level', 1, new DateTimeImmutable($argv[4]),
            GaugeSampleState::Active, '5', $target, 'input-0', '2');
        $result = ['recorded' => $app->make(StorageGauge::class)->recordGauge(Fixture::SPACE, Fixture::ref('source', 'worker'), $sample)];
        break;
    case 'seal':
        $result = ['reason' => $app->make(SealWindow::class)->seal(Fixture::SPACE, $target)->reason];
        break;
    default:
        throw new RuntimeException('Unknown meter test operation.');
}

echo json_encode($result, JSON_THROW_ON_ERROR).PHP_EOL;
