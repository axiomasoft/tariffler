<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness;
use Tariffler\Quotas\Usage\CapacityOccupancy;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[, $schema, $school, $key, $action, $target, $value, $pause] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
$fixture = ReservationHarness::configure($app, $schema);
$database = CentralConnection::database();
$query = ReservationHarness::query($school);
$locks = [];
$pauseTable = $value === '800' ? 'pool_balances' : 'consent_windows';
DB::listen(static function (QueryExecuted $event) use ($database, $pause, $pauseTable, &$locks): void {
    if ($event->connection !== $database) {
        return;
    }
    if (str_contains($event->sql, 'for share') || str_contains($event->sql, 'for no key update')) {
        $locks[] = $event->sql;
    }
    if ($pause === 'pause' && str_starts_with($event->sql, 'update "'.$database->getTablePrefix().'trf_'.$pauseTable.'" set "held"')) {
        echo "holding\n";
        Barrier::awaitSignal(STDIN, 'commit');
    }
});
echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
Barrier::awaitSignal(STDIN, 'run', $action === CapacityOccupancy::RESERVE ? 60 : 10);

if ($action === CapacityOccupancy::RESERVE) {
    $identity = $fixture->identity($query, $action, $key, CapacityOccupancy::reserveInput($target, $query->actor, $value));
    $hold = $app->make(CapacityOccupancy::class)->reserveCapacity($identity, $target, $query->actor, $value);
    echo json_encode(['code' => $hold->command->resultCode->value, 'id' => $hold->holdId, 'body' => $hold->command->resultBody], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}
if ($action === ReserveUsage::ACTION) {
    $identity = $fixture->identity($query, $action, $key, ReserveUsage::input($query, $target, $value));
    $receipt = $app->make(ReserveUsage::class)->reserve($identity, $query, $target, $value);
} else {
    $version = (int) $value;
    $attempt = $action === DispatchReservation::AUTHORIZE ? 'attempt-1' : null;
    $noEffect = $action === DispatchReservation::NO_EFFECT ? ReservationHarness::ref('receipt', 'confirmed-zero') : null;
    if ($noEffect !== null) {
        $fixture->noEffect = true;
        $attempt = 'attempt-1';
    }
    $identity = $fixture->identity($query, $action, $key, DispatchReservation::input($query, $target, $version, $version, $attempt, noEffect: $noEffect));
    $dispatch = $app->make(DispatchReservation::class);
    $receipt = $action === DispatchReservation::AUTHORIZE
        ? $dispatch->authorizeDispatch($identity, $query, $target, $version, $version, $attempt)
        : $dispatch->release($identity, $query, $target, $version, $version, $attempt, $noEffect);
}
if ($pause === 'crash') {
    // The parent kills this sender after the commit and before it returns a response.
    echo "committed\n";
    Barrier::awaitSignal(STDIN, 'continue');
    exit(1);
}
echo json_encode([
    'code' => $receipt->command->resultCode->value, 'body' => $receipt->command->resultBody,
    'id' => $receipt->reservationId, 'send' => $receipt->dispatchAuthorized, 'locks' => $locks,
], JSON_THROW_ON_ERROR).PHP_EOL;
