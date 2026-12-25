<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[
    ,
    $schema,
    $school,
    $key,
    $snapshotId,
    $meter,
    $workRef,
    $attempt,
    $factId,
    $revision,
    $predecessorDigest,
    $quantity,
    $fromIso,
    $untilIso,
    $pause,
] = $argv;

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
    if (str_contains($event->sql, 'for share') || str_contains($event->sql, 'for no key update') || str_contains($event->sql, 'pg_advisory_xact_lock')) {
        $locks[] = $event->sql;
    }
});

echo $database->scalar('SELECT pg_backend_pid()', [], false).PHP_EOL;
Barrier::awaitSignal(STDIN, 'run', 30);

$fact = new UsageFact(
    ReservationHarness::ref('source', 'worker'),
    $factId,
    $attempt,
    $meter,
    'token',
    $quantity,
    new DateTimeImmutable($fromIso),
    new DateTimeImmutable($untilIso),
    ReservationHarness::ref('evidence', 'provider-replacement'),
    ['tokens' => $quantity],
    $workRef,
    (int) $revision,
    $predecessorDigest,
    $snapshotId,
    true,
);

$reason = ReservationHarness::ref('reason', 'supplier-replacement');
$identity = $fixture->identity(
    $query,
    CorrectUsage::ACTION,
    $key,
    CorrectUsage::input($query, $fact, $reason),
);

$receipt = $app->make(CorrectUsage::class)->correct($identity, $query, $fact, $reason);

if ($pause === 'crash') {
    echo "committed\n";
    Barrier::awaitSignal(STDIN, 'continue', 15);
    exit(1);
}

echo json_encode([
    'code' => $receipt->command->resultCode->value,
    'replayed' => $receipt->replayed,
    'revision_id' => $receipt->revisionId,
    'fact_id' => $receipt->factId,
    'period_ref' => $receipt->periodRef,
    'included' => $receipt->included,
    'billable' => $receipt->billable,
    'unresolved' => $receipt->unresolved,
    'billable_delta' => $receipt->billable_delta,
    'export_quantity' => $receipt->export_quantity,
    'new_billable_lines' => $receipt->new_billable_lines,
    'payer' => $receipt->payer?->externalId,
    'reason' => $receipt->reason,
    'locks' => $locks,
], JSON_THROW_ON_ERROR).PHP_EOL;
