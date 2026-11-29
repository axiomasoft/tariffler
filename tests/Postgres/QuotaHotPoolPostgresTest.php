<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Testkit\Barrier;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;

require_once __DIR__.'/E72Support.php';
require_once __DIR__.'/E72LockSamples.php';

final class QuotaHotPoolPostgresTest extends TestCase
{
    private const int SEED = 7201;

    private const int POLL_US = 1000;

    private const int ATTEMPTS = 3;

    private const int BACKOFF_MS = 5;

    private QuotaSandbox $sandbox;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = new QuotaSandbox;
        $this->sandbox->open();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->sandbox)) {
                $this->sandbox->close();
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_parallel_workers_compare_the_hot_pool_with_independent_pools(): void
    {
        $workers = 8;
        $iterations = 100;
        $warmup = 10;
        $timeoutInput = getenv('TARIFFLER_E72_LOCK_TIMEOUTS_MS');
        self::assertTrue($timeoutInput === false || preg_match('/^[1-9][0-9]{0,3}(?:,[1-9][0-9]{0,3})*$/D', $timeoutInput) === 1);
        $timeouts = $timeoutInput === false ? [5, 50] : array_values(array_unique(array_map(intval(...), explode(',', $timeoutInput))));
        sort($timeouts, SORT_NUMERIC);
        $sla = $this->pilotSla();
        $reports = [];
        foreach ($timeouts as $timeout) {
            foreach (['shared', 'independent'] as $topology) {
                [$fixture, $schools] = $this->seedPools($workers, shared: $topology === 'shared');
                $run = $this->measure($fixture, $schools, $iterations, $warmup, $timeout);
                self::assertSame($workers * $iterations, $run['classified_requests']);
                self::assertSame(['reserve' => 400, 'settle' => 240, 'correct' => 160], array_column($run['operations'], 'requests', 'operation'));
                self::assertGreaterThan(0, $run['outcomes']['succeeded']);
                self::assertGreaterThan(0, $run['latency_ms']['p99']);
                $run['pool_balance_lock_plan'] = $this->poolLockPlan($fixture, $schools[0]['pool']);
                $run['pilot_sla'] = $sla === null ? null : $this->compareToSla($run, $sla);
                $reports[] = ['topology' => $topology, 'pool_count' => $topology === 'shared' ? 1 : $workers, 'lock_timeout_ms' => $timeout] + $run;
            }
        }

        E72Support::report('TARIFFLER_E72_LOAD_REPORT', [
            'scenario' => 'E7.2 reference load', 'postgres' => E72Support::postgres($this->sandbox->connection()),
            'stand' => ['php' => PHP_VERSION, 'architecture' => php_uname('m'), 'os' => PHP_OS_FAMILY, 'table_prefix' => $this->sandbox->connection()->getTablePrefix()],
            'workload' => [
                'schools' => $workers, 'workers' => $workers, 'seed' => self::SEED, 'iterations_per_worker' => $iterations,
                'warmup_per_worker' => $warmup, 'mix' => ['reserve' => 50, 'settle' => 30, 'correct' => 20],
                'included_quantity_minor' => '2', 'correction_quantity_minor' => '1', 'oversized_reserve_minor' => '1000000',
                'sublimit_minor_per_school' => '10000', 'consent_cap_minor_per_school' => '1000',
                'grant_capacity_minor_per_school' => '9007199254740993',
                'unit' => 'token', 'retry_max_attempts' => self::ATTEMPTS, 'retry_backoff_ms' => self::BACKOFF_MS,
                'isolation' => 'One source window and consent bucket per school in both topologies, same total grant capacity.',
            ],
            'measurement' => [
                'latency' => 'Nearest rank in milliseconds, including retries and backoff, for every measured request.',
                'sample' => 'First measured request start through last measured request completion. Excludes preparation, warmup and teardown.',
                'committed_throughput' => 'Succeeded, non-replayed commands per second. Committed rejections are counted separately.',
                'lock_wait' => 'Sampled PostgreSQL pg_locks.waitstart of writer backends. Longest observed age per episode is a lower bound. Short waits can be missed.',
                'poll_sleep_us' => self::POLL_US, 'timeout_sqlstate' => '55P03', 'deadlock_sqlstate' => '40P01', 'canceled_sqlstate' => '57014',
            ],
            'profiles' => $reports,
            'pilot_decision' => $this->decision($reports, $sla),
        ]);
    }

    public function test_sql_observer_and_retry_counters_detect_an_exhausted_pool_lock(): void
    {
        [$fixture, $schools] = $this->seedPools(1, shared: true);
        $run = $this->measure($fixture, $schools, 10, 0, 30, blockPool: $schools[0]['pool']);
        self::assertGreaterThanOrEqual(5, $run['outcomes']['busy']);
        self::assertGreaterThanOrEqual(15, $run['sql']['timeouts']);
        self::assertGreaterThanOrEqual(10, $run['sql']['retries']);
        self::assertGreaterThan(0, $run['lock_wait']['pool_balance_statements']['observed_episodes']);
        self::assertGreaterThan(0, $run['lock_wait']['pool_balance_statements']['lower_bound_ms']['p99']);
        self::assertSame(['p50' => null, 'p95' => null, 'p99' => null], E72LockSamples::percentiles([]));
    }

    private function seedPools(int $workers, bool $shared): array
    {
        $fixture = new QuotaFixture($this->app, $this->sandbox);
        $capacity = '9007199254740993';
        $end = $fixture->start->modify('+1 month');
        $pool = $shared ? $fixture->pool('shared') : null;
        $provision = static function (string $pool, string $key, string $quantity) use ($fixture, $end): void {
            QuotaFixture::result($fixture->grant($pool, "grant-$key", [
                $key, Fixture::ref('owner', $key), 'v1', $quantity, $fixture->start, $end, Fixture::ref('evidence', 'benchmark'),
            ]));
        };
        if ($shared) {
            $provision($pool, 'shared', bcmul($capacity, (string) $workers, 0));
        }
        $schools = [];
        for ($index = 1; $index <= $workers; $index++) {
            $school = "school-$index";
            $schoolPool = $pool ?? $fixture->pool($school);
            if (! $shared) {
                $provision($schoolPool, $school, $capacity);
            }
            $fixture->allowSchool($school, recordHead: true);
            $payer = $fixture->query($school)->beneficiary;
            $basis = Fixture::ref('basis', $school);
            $assignment = $fixture->assign($school, $payer, basis: $basis, payer: $payer);
            $fixture->bind($school, $assignment, $basis, 'direct', $schoolPool, '10000');
            $fixture->consent($basis, $payer, '1000');
            $window = $fixture->window($school, $fixture->start, $end, $basis);
            $schools[] = ['school' => $school, 'pool' => $schoolPool, 'window' => $window];
        }

        return [$fixture, $schools];
    }

    private function measure(QuotaFixture $fixture, array $schools, int $iterations, int $warmup, int $timeout, ?string $blockPool = null): array
    {
        $workers = [];
        $observer = $this->sandbox->connection(direct: true);
        $samples = new E72LockSamples;
        try {
            foreach ($schools as $school) {
                $arguments = $school + [
                    'schema' => $this->sandbox->schema(), 'fixture' => $fixture->references(), 'seed' => self::SEED,
                    'iterations' => $iterations, 'warmup' => $warmup, 'lock_timeout_ms' => $timeout,
                    'max_attempts' => self::ATTEMPTS, 'backoff_ms' => self::BACKOFF_MS,
                ];
                $process = new Process([PHP_BINARY, __DIR__.'/e72-load-worker.php', json_encode($arguments, JSON_THROW_ON_ERROR)], timeout: 180);
                $input = new InputStream;
                $process->setInput($input)->start();
                $workers[] = [$process, $input, new Barrier($process, 120)];
            }
            foreach ($workers as [, , $barrier]) {
                $barrier->awaitLine('/^prepared$/');
            }
            foreach ($workers as [, $input]) {
                $input->write("warmup\n");
            }
            $pids = [];
            foreach ($workers as [, , $barrier]) {
                $pids[] = json_decode($barrier->awaitLine('/^\{"backend_pid"/'), true, flags: JSON_THROW_ON_ERROR);
            }
            $backendPids = array_column($pids, 'backend_pid');
            self::assertCount(count($schools), array_unique($backendPids));
            self::assertCount(count($schools), array_unique(array_column($pids, 'os_pid')));
            if ($blockPool !== null) {
                $fixture->db->beginTransaction();
                $fixture->db->table('trf_pool_balances')->where('space_id', $fixture->space)->where('pool_id', $blockPool)->lock('for no key update')->sole();
            }
            foreach ($workers as [, $input]) {
                $input->write("measure\n");
                $input->close();
            }

            do {
                $running = false;
                foreach ($workers as [$process]) {
                    $process->checkTimeout();
                    $running = $process->isRunning() || $running;
                }
                if ($running) {
                    $samples->observe($observer, $backendPids);
                    usleep(self::POLL_US);
                }
            } while ($running);

            $runs = [];
            foreach ($workers as [$process, , $barrier]) {
                self::assertSame(0, $process->getExitCode(), $process->getErrorOutput().$process->getOutput());
                $run = json_decode($barrier->awaitLine('/^\{"requests"/'), true, flags: JSON_THROW_ON_ERROR);
                self::assertCount($iterations, $run['requests']);
                $runs[] = $run;
            }
        } finally {
            if ($blockPool !== null && $fixture->db->transactionLevel() > 0) {
                $fixture->db->rollBack();
            }
            foreach ($workers as [$process, $input]) {
                $input->close();
                if ($process->isRunning()) {
                    $process->stop(0);
                }
            }
        }

        $requests = array_merge(...array_column($runs, 'requests'));
        $duration = (max(array_column($runs, 'end_ns')) - min(array_column($runs, 'start_ns'))) / 1e9;
        self::assertGreaterThan(0, $duration);
        $counts = $this->verifyRequests($fixture, $requests);
        $projections = E72Support::projections($fixture);
        $revisions = $this->verifyAllocations($fixture);

        return $counts + [
            'worker_os_pids' => array_column($pids, 'os_pid'), 'writer_backend_pids' => $backendPids,
            'sample_seconds' => round($duration, 6), 'committed_throughput_per_second' => round($counts['outcomes']['succeeded'] / $duration, 2),
            'business_refusal_fraction' => round($counts['outcomes']['rejected'] / count($requests), 6),
            'busy_fraction' => round($counts['outcomes']['busy'] / count($requests), 6),
            'technical_failure_fraction' => round(($counts['outcomes']['busy'] + $counts['outcomes']['canceled']) / count($requests), 6),
            'latency_ms' => E72LockSamples::percentiles(array_column($requests, 'latency_ms')),
            'lock_wait' => $samples->report(), 'projection_row_counts' => array_map(count(...), $projections),
            'unexplained_projection_differences' => 0, 'negative_free' => false, 'usage_revisions_reconciled' => $revisions,
        ];
    }

    private function verifyRequests(QuotaFixture $fixture, array $requests): array
    {
        $counts = array_fill_keys(['succeeded', 'rejected', 'busy', 'canceled'], 0);
        $operations = [];
        foreach (['reserve', 'settle', 'correct'] as $name) {
            $operations[$name] = ['operation' => $name, 'requests' => 0] + $counts;
        }
        $reasons = [];
        $sql = ['attempts' => 0, 'retries' => 0, 'timeouts' => 0, 'deadlocks' => 0];
        $keys = array_column($requests, 'operation_key');
        self::assertCount(count($requests), array_unique($keys));
        $journal = $fixture->db->table('trf_commands')->where('space_id', $fixture->space)->whereIn('operation_key', $keys)
            ->pluck('result_code', 'operation_key');
        foreach ($requests as $request) {
            $outcome = $request['code'];
            self::assertArrayHasKey($outcome, $counts, json_encode($request, JSON_THROW_ON_ERROR));
            $committed = $outcome === 'succeeded' || $outcome === 'rejected';
            self::assertSame($committed ? $outcome : null, $journal->get($request['operation_key']));
            self::assertGreaterThanOrEqual($outcome === 'canceled' ? 0 : 1, $request['attempts']);
            self::assertLessThanOrEqual(self::ATTEMPTS, $request['attempts']);
            $retries = max(0, $request['attempts'] - 1);
            self::assertSame($retries + (int) ($outcome === 'busy'), $request['timeouts'] + $request['deadlocks']);
            $counts[$outcome]++;
            $operations[$request['operation']]['requests']++;
            $operations[$request['operation']][$outcome]++;
            $sql['attempts'] += $request['attempts'];
            $sql['retries'] += $retries;
            $sql['timeouts'] += $request['timeouts'];
            $sql['deadlocks'] += $request['deadlocks'];
            if ($outcome === 'rejected') {
                self::assertSame('consent_cap_exceeded', $request['reason']);
                $reasons[$request['reason']] = ($reasons[$request['reason']] ?? 0) + 1;
            }
        }
        self::assertCount($counts['succeeded'] + $counts['rejected'], $journal);

        return ['classified_requests' => array_sum($counts), 'outcomes' => $counts, 'refusals' => $reasons, 'operations' => array_values($operations), 'sql' => $sql];
    }

    private function verifyAllocations(QuotaFixture $fixture): int
    {
        $rows = $fixture->db->table('trf_usage_revisions')->where('space_id', $fixture->space)->get(['id', 'unit', 'quantity']);
        $parts = $fixture->db->table('trf_usage_allocations')->where('space_id', $fixture->space)->get(['usage_revision_id', 'quantity'])
            ->groupBy('usage_revision_id');
        foreach ($rows as $revision) {
            $split = '0';
            foreach ($parts->get($revision->id, []) as $part) {
                $split = bcadd($split, $part->quantity, 0);
            }
            self::assertSame('token', $revision->unit);
            self::assertSame($revision->quantity, $split, $revision->id);
        }

        return $rows->count();
    }

    private function poolLockPlan(QuotaFixture $fixture, string $pool): array
    {
        $query = $fixture->db->table('trf_pool_balances')->where('space_id', $fixture->space)->whereIn('pool_id', [$pool])
            ->orderBy('pool_id')->lock('for no key update');
        $row = (array) $fixture->db->selectOne('EXPLAIN (FORMAT JSON) '.$query->toSql(), $query->getBindings(), false);

        return json_decode($row['QUERY PLAN'], true, flags: JSON_THROW_ON_ERROR)[0]['Plan'];
    }

    private function pilotSla(): ?array
    {
        $input = getenv('TARIFFLER_E72_PILOT_SLA');
        if ($input === false) {
            return null;
        }
        $sla = json_decode($input, true, flags: JSON_THROW_ON_ERROR);
        foreach (['p99_ms', 'min_committed_per_second', 'max_technical_failure_fraction'] as $key) {
            self::assertArrayHasKey($key, $sla);
            self::assertTrue(is_int($sla[$key]) || is_float($sla[$key]));
            self::assertGreaterThanOrEqual(0, $sla[$key]);
        }
        self::assertLessThanOrEqual(1, $sla['max_technical_failure_fraction']);

        return $sla;
    }

    private function compareToSla(array $run, array $sla): array
    {
        $met = [
            'p99' => $run['latency_ms']['p99'] <= $sla['p99_ms'],
            'throughput' => $run['committed_throughput_per_second'] >= $sla['min_committed_per_second'],
            'technical_failure_fraction' => $run['technical_failure_fraction'] <= $sla['max_technical_failure_fraction'],
        ];

        return ['met' => ! in_array(false, $met, true), 'checks' => $met];
    }

    private function decision(array $profiles, ?array $sla): array
    {
        $passing = ['shared' => [], 'independent' => []];
        foreach ($profiles as $profile) {
            if ($profile['pilot_sla']['met'] ?? false) {
                $passing[$profile['topology']][] = $profile['lock_timeout_ms'];
            }
        }
        $criteria = [
            'Keep the shared pool if a measured lock_timeout meets the pilot SLA under the pilot workload.',
            'Measure dedicated tranches if only independent pools meet the SLA and shared pool locks explain the difference.',
            'If both miss, inspect the observed lock targets and query plans. Evaluate partitioning separately when relation or index contention is evidenced.',
        ];

        $assessment = match (true) {
            $sla === null => 'pilot_sla_required',
            $passing['shared'] !== [] => 'shared_pool_meets_sla',
            $passing['independent'] !== [] => 'evaluate_dedicated_tranches',
            default => 'investigate_observed_bottlenecks',
        };

        return ['sla' => $sla, 'assessment' => $assessment, 'passing_lock_timeouts_ms' => $sla === null ? null : $passing, 'criteria' => $criteria];
    }
}
