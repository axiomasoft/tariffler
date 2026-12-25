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
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[, $schema, $school, $key, $reservationId, $version, $attempt, $pause] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
$fixture = ReservationHarness::configure($app, $schema);
$database = CentralConnection::database();
$query = ReservationHarness::query($school);
$locks = [];
DB::listen(static function (QueryExecuted $event) use ($database, &$locks): void {
    if ($event->connection !== $database) {
        return;
    }
    if (str_contains($event->sql, 'for share') || str_contains($event->sql, 'for no key update')) {
        $locks[] = $event->sql;
    }
});

echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
Barrier::awaitSignal(STDIN, 'run', 30);

$casVersion = (int) $version;
$identity = $fixture->identity(
    $query,
    DispatchReservation::AUTHORIZE,
    $key,
    DispatchReservation::input($query, $reservationId, $casVersion, $casVersion, $attempt),
);
$receipt = $app->make(DispatchReservation::class)->authorizeDispatch($identity, $query, $reservationId, $casVersion, $casVersion, $attempt);

if ($pause === 'crash') {
    echo "committed\n";
    Barrier::awaitSignal(STDIN, 'continue', 15);
    exit(1);
}

echo json_encode([
    'code' => $receipt->command->resultCode->value,
    'replayed' => $receipt->command->replayed,
    'send' => $receipt->dispatchAuthorized,
    'id' => $receipt->reservationId,
    'attempt' => $receipt->attempt,
    'state' => $receipt->state?->value,
    'state_version' => $receipt->stateVersion,
    'fence' => $receipt->fence,
    'reason' => $receipt->reason,
    'locks' => $locks,
], JSON_THROW_ON_ERROR).PHP_EOL;
