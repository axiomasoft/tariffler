<?php

declare(strict_types=1);

use Illuminate\Database\Connection;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Orchestra\Testbench\Foundation\Application;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Testkit\Barrier;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;

require dirname(__DIR__, 2).'/vendor/autoload.php';
require_once dirname(__DIR__).'/Consumer/QuotaSandbox.php';
require_once dirname(__DIR__).'/Consumer/QuotaFixture.php';

final class MeasuredPostgresConnection extends PostgresConnection
{
    public int $attempts = 0;

    public int $timeouts = 0;

    public int $deadlocks = 0;

    protected function runQueryCallback($query, $bindings, Closure $callback)
    {
        $this->attempts += (int) ($query === 'SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
        try {
            return parent::runQueryCallback($query, $bindings, $callback);
        } catch (QueryException $error) {
            $this->timeouts += (int) CommandJournal::hasSqlState($error, '55P03');
            $this->deadlocks += (int) CommandJournal::hasSqlState($error, '40P01');

            throw $error;
        }
    }
}

// Laravel installs a console exception handler. Propagate worker failures to the parent.
register_shutdown_function(static function (): void {
    if (! defined('E72_WORKER_FINISHED')) {
        exit(1);
    }
});

$input = json_decode($argv[1], true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
Connection::resolverFor('pgsql', static fn ($pdo, $database, $prefix, $config) => new MeasuredPostgresConnection($pdo, $database, $prefix, $config));
$app = Application::create(options: ['extra' => [
    'providers' => [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class],
]]);
$sandbox = new QuotaSandbox($input['schema']);
$sandbox->attach();
$fixture = new QuotaFixture($app, $sandbox, existing: $input['fixture']);
$school = $input['school'];
$fixture->allowSchool($school);
$fixture->allowRoute(Fixture::ref('basis', $school), $fixture->query($school)->beneficiary);
$db = $fixture->db;
$position = static fn (int $sequence): SourcePosition => new SourcePosition(
    $input['window'], "worker/$school", (string) $sequence, hash('sha256', "$school:$sequence"),
);

// Each worker uses the same seeded operation mix in both topologies. Prepare dependencies
// before the warmup so a reserve timeout cannot change later operations into skipped requests.
$mix = ['reserve', 'reserve', 'reserve', 'reserve', 'reserve', 'settle', 'settle', 'settle', 'correct', 'correct'];
$warmup = [];
$sample = [];
$sequence = 0;
foreach (['warmup' => $input['warmup'], 'sample' => $input['iterations']] as $phase => $count) {
    for ($offset = 0; $offset < $count; $offset += count($mix)) {
        $order = [];
        foreach ($mix as $slot => $action) {
            $order[hash('sha256', "$input[seed]:$school:$phase:$offset:$slot")] = $action;
        }
        ksort($order, SORT_STRING);
        $planned = array_slice(array_values($order), 0, $count - $offset);
        foreach ($planned as $number => $action) {
            $work = "$school-$phase-".($offset + $number);
            if ($action === 'reserve') {
                $operationKey = $work;
                $quantity = hexdec(substr(hash('sha256', "$input[seed]:$work"), 0, 2)) % 10 === 0 ? '1000000' : '2';
                $request = static fn () => $fixture->reserve($school, $work, $quantity)->command;
            } else {
                $hold = $fixture->reserve($school, $work, '2');
                QuotaFixture::result($hold->command);
                $sent = $fixture->dispatch($school, $work, $hold);
                QuotaFixture::same(true, $sent->dispatchAuthorized, "$work dispatch");
                $fact = $fixture->fact($sent, $work, '2', $position(++$sequence));
                if ($action === 'settle') {
                    $operationKey = 'settle-'.$fact->factId;
                    $request = static fn () => $fixture->settle($school, $sent, $fact)->command;
                } else {
                    $settled = $fixture->settle($school, $sent, $fact);
                    QuotaFixture::result($settled->command);
                    $replacement = $fixture->fact($sent, $work, '1', $position(++$sequence), $settled);
                    $operationKey = "correct-$work";
                    $request = static fn () => $fixture->correct($school, $replacement, $operationKey)->command;
                }
            }
            if ($phase === 'warmup') {
                $warmup[] = $request;
            } else {
                $sample[] = [$action, $operationKey, $request];
            }
        }
    }
}

Config::set('tariffler.lock_timeout_ms', $input['lock_timeout_ms']);
Config::set('tariffler.retry', ['max_attempts' => $input['max_attempts'], 'backoff_ms' => $input['backoff_ms']]);
$execute = static function (Closure $request): array {
    try {
        $receipt = $request();

        return [$receipt->resultCode->value, $receipt->resultBody['reason'] ?? null, $receipt->operationKey];
    } catch (QueryException $error) {
        if (! CommandJournal::hasSqlState($error, '57014')) {
            throw $error;
        }

        return ['canceled', '57014', null];
    }
};
echo "prepared\n";
Barrier::awaitSignal(STDIN, 'warmup', 120);
foreach ($warmup as $run) {
    $execute($run);
}
echo json_encode(['backend_pid' => $db->scalar('SELECT pg_backend_pid()'), 'os_pid' => getmypid()], JSON_THROW_ON_ERROR)."\n";
Barrier::awaitSignal(STDIN, 'measure', 120);

$results = [];
$sampleStarted = hrtime(true);
foreach ($sample as [$action, $operationKey, $run]) {
    $before = [$db->timeouts, $db->deadlocks, $db->attempts];
    $started = hrtime(true);
    [$code, $reason, $recordedKey] = $execute($run);
    $latency = (hrtime(true) - $started) / 1e6;
    QuotaFixture::same($operationKey, $recordedKey ?? $operationKey, 'Measured command key');
    $results[] = [
        'operation' => $action, 'code' => $code, 'reason' => $reason,
        'operation_key' => $operationKey, 'latency_ms' => $latency, 'attempts' => $db->attempts - $before[2],
        'timeouts' => $db->timeouts - $before[0], 'deadlocks' => $db->deadlocks - $before[1],
    ];
}
echo json_encode(['requests' => $results, 'start_ns' => $sampleStarted, 'end_ns' => hrtime(true)], JSON_THROW_ON_ERROR)."\n";
define('E72_WORKER_FINISHED', true);
