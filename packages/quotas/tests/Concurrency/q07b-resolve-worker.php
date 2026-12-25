<?php

declare(strict_types=1);

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Testkit\Barrier;

require dirname(__DIR__, 4).'/vendor/autoload.php';
require __DIR__.'/ReservationHarness.php';

[
    ,
    $schema,
    $school,
    $key,
    $allocationId,
    $expectedDigest,
    $evidenceName,
    $evidenceDigest,
    $reasonName,
    $pause,
] = $argv;

$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
$fixture = ReservationHarness::configure($app, $schema);
$database = CentralConnection::database();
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

$evidence = new ResolutionEvidence(
    ReservationHarness::query($school),
    ReservationHarness::ref('evidence', $evidenceName),
    $evidenceDigest,
    ReservationHarness::ref('reason', $reasonName),
);
$disposition = ResolutionDisposition::PlatformAbsorbed;
$identity = $fixture->identity(
    $evidence->controller,
    ResolveAllocation::ACTION,
    $key,
    ResolveAllocation::input($allocationId, $expectedDigest, $disposition, $evidence),
);

$receipt = $app->make(ResolveAllocation::class)->resolveAllocation(
    $identity,
    $allocationId,
    $expectedDigest,
    $disposition,
    $evidence,
);

if ($pause === 'crash') {
    echo "committed\n";
    Barrier::awaitSignal(STDIN, 'continue', 15);
    exit(1);
}

echo json_encode([
    'code' => $receipt->command->resultCode->value,
    'replayed' => $receipt->replayed,
    'resolution_id' => $receipt->resolutionId,
    'quantity' => $receipt->quantity,
    'disposition' => $receipt->disposition?->value,
    'reason' => $receipt->reason,
    'locks' => $locks,
], JSON_THROW_ON_ERROR).PHP_EOL;
