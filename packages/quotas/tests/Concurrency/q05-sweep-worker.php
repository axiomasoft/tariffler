<?php

declare(strict_types=1);

use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[, $schema, $mode, $arg1, $arg2, $arg3, $pause] = $argv;
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
ReservationHarness::configure($app, $schema);
$database = CentralConnection::database();

echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
Barrier::awaitSignal(STDIN, 'run', 30);

if ($mode === 'escalate') {
    $version = (int) $arg2;
    $expected = ReservationState::from($arg3);
    $receipt = $app->make(DispatchReservation::class)->escalateExpiredDispatch(
        ReservationHarness::SPACE,
        $arg1,
        $version,
        $version,
        $expected,
    );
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
    ], JSON_THROW_ON_ERROR).PHP_EOL;
    exit(0);
}

$limit = (int) $arg1;
$receipts = ($app->make(SweepReservations::class))($limit);
if ($pause === 'crash') {
    echo "committed\n";
    Barrier::awaitSignal(STDIN, 'continue', 15);
    exit(1);
}
echo json_encode(array_map(static fn ($receipt): array => [
    'code' => $receipt->command->resultCode->value,
    'replayed' => $receipt->command->replayed,
    'send' => $receipt->dispatchAuthorized,
    'id' => $receipt->reservationId,
    'attempt' => $receipt->attempt,
    'state' => $receipt->state?->value,
    'state_version' => $receipt->stateVersion,
    'fence' => $receipt->fence,
    'reason' => $receipt->reason,
], $receipts), JSON_THROW_ON_ERROR).PHP_EOL;
