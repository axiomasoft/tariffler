<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Symfony\Component\Process\Process;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Contracts\FeatureEvaluator;
use Tariffler\Core\Storage\HandlerRegistry;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;
use UnexpectedValueException;

require_once __DIR__.'/E72Support.php';
require_once __DIR__.'/E72RemoteReceipts.php';

final class QuotaRecoveryPostgresTest extends TestCase
{
    private array $postgres;

    private array $databases = [];

    private ?E72RemoteReceipts $remote = null;

    private string $directory;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->postgres = Config::array('database.connections.pgsql');
        Config::set('database.connections.e72_control', $this->postgres);
        $this->directory = sys_get_temp_dir().'/tariffler-recovery-'.bin2hex(random_bytes(8));
        self::assertTrue(mkdir($this->directory, 0700));
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->postgres)) {
                $this->disconnectLocal();
                try {
                    foreach ($this->databases as $name) {
                        DB::connection('e72_control')->statement("DROP DATABASE $name");
                    }
                } finally {
                    $this->remote?->close();
                    DB::disconnect('e72_control');
                }
            }
        } finally {
            if (isset($this->directory) && is_dir($this->directory)) {
                foreach (glob($this->directory.'/*.dump') as $archive) {
                    unlink($archive);
                }
                rmdir($this->directory);
            }
            parent::tearDown();
        }
    }

    public function test_restored_writer_waits_for_the_remote_frontier_and_replays_without_money_or_ledger_duplicates(): void
    {
        $primary = $this->database('primary');
        $restored = $this->database('restored');
        $remote = $this->remote = new E72RemoteReceipts(DB::connection('e72_control'), 'e72_receipts_'.bin2hex(random_bytes(8)));
        $originalSandbox = $this->connect($primary);
        $originalSandbox->open();
        $f = new QuotaFixture($this->app, $originalSandbox);
        $postgres = E72Support::postgres($f->db);

        $pool = $f->pool('central');
        $end = $f->start->modify('+1 month');
        $owner = Fixture::ref('owner', 'central');
        $issue = Fixture::ref('evidence', 'issue');
        $grant = QuotaFixture::result($f->grant($pool, 'november', ['november', $owner, 'v1', '100', $f->start, $end, $issue]));
        $next = QuotaFixture::result($f->grant($pool, 'december', ['december', $owner, 'v2', '9007199254741093', $end, $end->modify('+1 month'), $issue]));
        $bases = [];
        foreach (['A' => '70', 'B' => '20'] as $school => $limit) {
            $payer = $f->query($school)->beneficiary;
            $basis = $bases[$school] = Fixture::ref('basis', $school);
            $assignment = $f->assign("school-$school", $payer, basis: $basis, payer: $payer);
            $f->bind($school, $assignment, $basis, 'direct', $pool, $limit);
        }
        $f->consent($bases['A'], $f->query('A')->beneficiary, '1000');
        $f->consent($bases['B'], $f->query('B')->beneficiary, '1000');
        $window = $f->window('recovery', $f->start, $end, ...array_values($bases));
        $position = static fn (int $seq): SourcePosition => new SourcePosition($window, 'worker/recovery', (string) $seq, hash('sha256', "source-$seq"));

        $pending = $this->send($f, 'A', 'unknown', '60');
        $included = $this->send($f, 'A', 'included', '10');
        $fact = $f->fact($included, 'included', '10', $position(1));
        $settled = $f->settle('A', $included, $fact);
        self::assertSame('10', $settled->included);
        $replacement = $f->fact($included, 'included', '8', $position(2), $settled);
        $corrected = $f->correct('A', $replacement, 'included-r2');
        self::assertSame('8', $corrected->included);
        for ($index = 1; $index <= 10; $index++) {
            $quantity = $index === 1 ? '26' : '5';
            $hold = $this->send($f, 'B', "paid-$index", $quantity);
            $paid = $f->settle('B', $hold, $f->fact($hold, "paid-$index", $quantity, $position($index + 2)));
            self::assertSame($index === 1 ? ['20', '6'] : ['0', '5'], [$paid->included, $paid->billable]);
        }
        $seatPool = $this->seedSeats($f);
        $f->advance('+2 minutes');
        $sweep = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            $f->space, $pending->reservationId, $pending->stateVersion, $pending->fence, ReservationState::Dispatching,
        );
        self::assertSame(ReservationState::PendingReconciliation, $sweep->state);
        $held = $f->reserve('A', 'partial-hold', '4');
        self::assertSame(['2', '2', ReservationState::Held], [$held->includedMax, $held->billableMax, $held->state]);
        $afterBackup = $this->send($f, 'B', 'after-backup', '12');
        $paidFact = $f->fact($afterBackup, 'after-backup', '12', $position(13));

        [$backupWindow, $backupLines] = $this->outbox($f);
        self::assertSame('10', $backupWindow->outThrough);
        foreach ($backupLines as $line) {
            self::assertTrue($remote->accept($line));
        }
        $backupAudit = $this->audit($f, $pool, $seatPool, $grant, $next, $corrected->revisionId, $held->snapshotId);
        self::assertSame('12', $backupAudit['input_through']);
        self::assertSame('dispatching', $backupAudit['reservation_states']['after-backup']);
        $base = $this->dump($primary, 'base');

        $posted = $f->settle('B', $afterBackup, $paidFact);
        self::assertSame('12', $posted->billable);
        [$primaryWindow, $primaryLines] = $this->outbox($f);
        self::assertSame('11', $primaryWindow->outThrough);
        $forwardAudit = $this->audit($f, $pool, $seatPool, $grant, $next, $corrected->revisionId, $held->snapshotId);
        self::assertSame('13', $forwardAudit['input_through']);
        self::assertSame('settled', $forwardAudit['reservation_states']['after-backup']);
        // Archive the committed local IDs and outbox bytes before delivering them across the boundary.
        $forward = $this->dump($primary, 'forward');
        self::assertTrue($remote->accept($primaryLines[10]));
        $receipts = $remote->receipts($window);
        self::assertCount(11, $receipts);

        $this->connect($restored);
        self::assertFalse(DB::connection('pgsql')->getSchemaBuilder()->hasTable('trf_movements'));
        $this->restore($restored, $base);
        $r = $this->restoreSession($restored, $f);
        self::assertSame($restored, $r->db->scalar('SELECT current_database()'));
        self::assertSame($backupAudit, $this->audit($r, $pool, $seatPool, $grant, $next, $corrected->revisionId, $held->snapshotId));
        [$localWindow, $localLines] = $this->outbox($r);
        self::assertSame('10', $localWindow->outThrough);
        $this->refuseRecovery('remote_ahead', $r, $localLines, $receipts, $localWindow->outThrough);

        // The recovery operator imports the retained forward archive while the application writer is closed.
        $this->disconnectLocal();
        $this->restore($restored, $forward, replace: true);
        $r = $this->restoreSession($restored, $f);
        self::assertSame($forwardAudit, $this->audit($r, $pool, $seatPool, $grant, $next, $corrected->revisionId, $held->snapshotId));
        [$localWindow, $localLines] = $this->outbox($r);
        $gap = $receipts;
        array_splice($gap, 9, 1);
        $this->refuseRecovery('remote_position_gap', $r, $localLines, $gap, $localWindow->outThrough);
        $wrongDigest = $receipts;
        $wrongDigest[10]['digest'] = str_repeat('0', 64);
        $this->refuseRecovery('remote_receipt_mismatch', $r, $localLines, $wrongDigest, $localWindow->outThrough);
        $wrongKey = $receipts;
        $wrongKey[10]['line_key'] = 'different-line';
        $this->refuseRecovery('remote_receipt_mismatch', $r, $localLines, $wrongKey, $localWindow->outThrough);

        $common = E72RemoteReceipts::reconcile($localLines, $remote->receipts($window), $localWindow->outThrough);
        self::assertSame('11', $common);
        foreach ($localLines as $line) {
            self::assertFalse($remote->accept($line));
        }
        self::assertSame($receipts, $remote->receipts($window));
        self::assertSame('on', $r->db->scalar('SHOW transaction_read_only'));
        $r->db->statement('SET default_transaction_read_only = off');
        self::assertSame('off', $r->db->scalar('SHOW transaction_read_only'));
        $replayed = $r->settle('B', $afterBackup, $paidFact);
        self::assertSame([true, $posted->revisionId, $posted->digest], [$replayed->replayed, $replayed->revisionId, $replayed->digest]);
        foreach ($localLines as $line) {
            self::assertFalse($remote->accept($line));
        }
        self::assertEquals($primaryLines, $this->outbox($r)[1]);
        self::assertSame($receipts, $remote->receipts($window));
        self::assertSame($forwardAudit, $this->audit($r, $pool, $seatPool, $grant, $next, $corrected->revisionId, $held->snapshotId));
        $history = $this->app->make(ReadUsage::class);
        self::assertSame(['10', false], array_values(array_intersect_key($history->explain($fact, 1, $r->query('A')), array_flip(['quantity', 'current']))));
        self::assertSame(['8', true], array_values(array_intersect_key($history->explain($replacement, 2, $r->query('A')), array_flip(['quantity', 'current']))));

        E72Support::report('TARIFFLER_E72_RECOVERY_REPORT', [
            'scenario' => 'remote-ahead / archived forward recovery', 'postgres' => $postgres, 'php' => PHP_VERSION,
            'pg_dump' => trim($this->pgClientVersion('pg_dump')),
            'pg_restore' => trim($this->pgClientVersion('pg_restore')),
            'backup_position' => ['out_through' => '10', 'input_through' => '12', 'archive_sha256' => hash_file('sha256', $base)],
            'frontier' => ['common_through' => $common, 'input_through' => '13', 'archive_sha256' => hash_file('sha256', $forward)],
            'pre_writer_refusals' => ['remote_ahead', 'remote_position_gap', 'digest_mismatch', 'key_mismatch'],
            'before_backup_and_after_restore' => $backupAudit, 'primary_and_restored_after_replay' => $forwardAudit,
            'original_money_row' => $receipts[10], 'remote_effects_before_and_after_replay' => [count($receipts), count($remote->receipts($window))],
            'delivery_replays' => ['writer_closed' => count($localLines), 'writer_open' => count($localLines)],
            'remote_new_effects' => 0, 'duplicate_money_rows' => 0,
        ]);
    }

    private function connect(string $database, ?string $schema = null): QuotaSandbox
    {
        $this->disconnectLocal();
        Config::set('database.connections.pgsql', array_replace($this->postgres, ['database' => $database]));

        return new QuotaSandbox($schema);
    }

    private function disconnectLocal(): void
    {
        foreach (['pgsql::direct', 'pgsql'] as $connection) {
            DB::disconnect($connection);
            DB::purge($connection);
        }
    }

    private function database(string $purpose): string
    {
        $name = "e72_{$purpose}_".bin2hex(random_bytes(8));
        DB::connection('e72_control')->statement("CREATE DATABASE $name TEMPLATE template0");
        $this->databases[] = $name;

        return $name;
    }

    private function pgContainer(): ?string
    {
        $c = getenv('TARIFFLER_PG_CONTAINER');
        if (! is_string($c) || $c === '') {
            return null;
        }
        $p = new Process(['pg_dump', '--version']);

        return $p->run() === 0 && preg_match('/\b(\d+)\./', $p->getOutput(), $m) === 1 && (int) $m[1] >= 19 ? null : $c;
    }

    private function pgClientVersion(string $bin): string
    {
        $c = $this->pgContainer();

        return (new Process($c !== null ? ['docker', 'exec', $c, $bin, '--version'] : [$bin, '--version']))->mustRun()->getOutput();
    }

    private function tool(array $command, ?string $input = null): string
    {
        if (($c = $this->pgContainer()) !== null) {
            $exec = ['docker', 'exec', ...($input !== null ? ['-i'] : []), '-e', 'PGHOST=127.0.0.1', '-e', 'PGPORT=5432',
                '-e', 'PGUSER='.$this->postgres['username'], '-e', 'PGPASSWORD='.$this->postgres['password'], $c, ...$command];

            return (new Process($exec, input: $input, timeout: 120))->mustRun()->getOutput();
        }
        $env = ['PGHOST' => (string) $this->postgres['host'], 'PGPORT' => (string) $this->postgres['port'],
            'PGUSER' => (string) $this->postgres['username'], 'PGPASSWORD' => (string) $this->postgres['password']];

        return (new Process($command, env: $env, input: $input, timeout: 120))->mustRun()->getOutput();
    }

    private function dump(string $database, string $name): string
    {
        $archive = "$this->directory/$name.dump";
        $args = ['pg_dump', '--no-password', '--format=custom', '--dbname', $database];
        $this->pgContainer() !== null ? file_put_contents($archive, $this->tool($args)) : $this->tool([...$args, '--file', $archive]);

        return $archive;
    }

    private function restore(string $database, string $archive, bool $replace = false): void
    {
        $args = ['pg_restore', '--no-password', '--exit-on-error', '--single-transaction', '--dbname', $database, ...($replace ? ['--clean', '--if-exists'] : [])];
        $this->pgContainer() !== null ? $this->tool($args, (string) file_get_contents($archive)) : $this->tool([...$args, $archive]);
    }

    private function restoreSession(string $database, QuotaFixture $original): QuotaFixture
    {
        $sandbox = $this->connect($database, $original->sandbox->schema());
        $sandbox->attach();
        foreach ([$sandbox->connection(), $sandbox->connection(direct: true)] as $connection) {
            $connection->statement('SET default_transaction_read_only = on');
        }
        $fixture = new QuotaFixture($this->app, $sandbox, $original->clock->now(), $original->references());
        foreach (['A', 'B'] as $school) {
            $fixture->allowSchool($school);
        }

        return $fixture;
    }

    private function refuseRecovery(string $reason, QuotaFixture $f, array $lines, array $receipts, string $through): void
    {
        try {
            E72RemoteReceipts::reconcile($lines, $receipts, $through);
            self::fail("Expected recovery refusal $reason");
        } catch (UnexpectedValueException $error) {
            self::assertSame($reason, $error->getMessage());
            self::assertSame('on', $f->db->scalar('SHOW transaction_read_only'));
        }
    }

    private function outbox(QuotaFixture $f): array
    {
        $feed = $f->app->make(BillableFeed::class);
        [$window] = $feed->listWindows($f->space);

        return [$window, $feed->readAfter($window)];
    }

    private function send(QuotaFixture $f, string $school, string $work, string $quantity): ReservationReceipt
    {
        $hold = $f->reserve($school, $work, $quantity);
        QuotaFixture::result($hold->command);
        $sent = $f->dispatch($school, $work, $hold);
        self::assertTrue($sent->dispatchAuthorized);

        return $sent;
    }

    private function seedSeats(QuotaFixture $f): string
    {
        $definition = new class implements MeterDefinition
        {
            public function id(): string
            {
                return 'recovery.seats';
            }

            public function version(): string
            {
                return 'v1';
            }

            public function describe(): array
            {
                return ['unit' => 'seat', 'scale' => 0, 'aggregation' => MeterAggregation::SeatOccupancy, 'dimension_schema' => []];
            }

            public function validate(array $fact): void {}

            public function estimate(array $upperBounds, array $params): string
            {
                return '1';
            }

            public function measure(array $confirmedBreakdown, array $params): string
            {
                return '1';
            }
        };
        $funding = $this->app->make(ConfigureFunding::class);
        $meter = QuotaFixture::result($funding->registerMeter($f->proof(
            ConfigureFunding::REGISTER_METER, 'seats', 'seats', ConfigureFunding::meterInput('v1', $definition),
        ), 'v1', $definition));
        $args = [Fixture::ref('owner', 'seats'), $meter, PoolMode::Seats, $f->calendar, '2'];
        $pool = QuotaFixture::result($funding->registerPool(
            $f->proof(ConfigureFunding::REGISTER_POOL, 'seats', 'seats', ConfigureFunding::poolInput(...$args)), ...$args,
        ));
        $service = $this->app->make(SeatOccupancy::class);
        foreach (['A', 'B'] as $school) {
            $query = $f->query($school);
            $seat = QuotaFixture::result($service->acquireSeat($f->identity(
                $query, SeatOccupancy::ACQUIRE, "seat-$school", SeatOccupancy::input($query, $pool),
            ), $query, $pool));
        }
        QuotaFixture::result($service->releaseSeat($f->identity(
            $query, SeatOccupancy::RELEASE, 'release-B', SeatOccupancy::input($query, $pool, $seat),
        ), $query, $pool, $seat));

        return $pool;
    }

    private function audit(QuotaFixture $f, string $pool, string $seatPool, string $grant, string $next, string $latest, string $snapshot): array
    {
        $table = fn (string $name) => $f->db->table('trf_'.$name)->where('space_id', $f->space);
        $projections = E72Support::projections($f);
        $movements = $table('movements')->orderBy('effect_key')->get()->map(static fn (object $row): array => (array) $row)->all();
        foreach ([$grant, $next] as $lot) {
            self::assertSame(1, $table('movements')->where('grant_id', $lot)->where('kind', 'grant_issue')->count());
        }
        $seats = $table('seat_allocations')->orderBy('id')->get()->map(static fn (object $row): array => (array) $row)->all();
        self::assertCount(2, $seats);
        foreach ($seats as $seat) {
            $used = '0';
            foreach ($table('movements')->where('seat_id', $seat['id'])->orderBy('effective_at')->cursor() as $move) {
                $used = bcadd($used, $move->delta_used, 0);
            }
            self::assertSame($seat['released_at'] === null ? '1' : '0', $used);
        }
        self::assertSame('1', $table('pool_balances')->where('pool_id', $seatPool)->value('used'));

        $at = $f->clock->now();
        $boundary = $f->start->modify('+1 month');
        $ledger = $this->app->make(GrantLedger::class);
        $available = [$ledger->remaining($f->space, $pool, $at)['available'], $ledger->remaining($f->space, $pool, $boundary)['available']];
        self::assertSame(['10', '9007199254741093'], $available);
        $active = [];
        foreach ([$at, $boundary] as $instant) {
            $active[] = $table('grants')->where('pool_id', $pool)->where('starts_at', '<=', $instant)
                ->where('expires_at', '>', $instant)->pluck('id')->all();
        }
        self::assertSame([[$grant], [$next]], $active);

        $revisions = $table('usage_revisions')->orderBy('revision')->where('fact_id', 'fact-included')->pluck('id')->all();
        self::assertCount(2, $revisions);
        self::assertSame($latest, $revisions[1]);
        $allocations = $table('usage_allocations')->where('usage_revision_id', $latest)->orderBy('slice_key')
            ->get(['slice_key', 'kind', 'quantity'])->map(static fn (object $row): array => (array) $row)->all();
        self::assertSame(['8'], array_column($allocations, 'quantity'));
        self::assertSame(['included'], array_column($allocations, 'kind'));
        self::assertSame('token', $table('usage_revisions')->where('id', $latest)->value('unit'));

        $body = json_decode($table('decision_snapshots')->where('id', $snapshot)->value('body'), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame(['token', 'v1'], [$body['meter']['unit'], $body['meter']['handler_version']]);
        $reservations = $table('reservations')->whereIn('work_ref', ['included', 'unknown', 'partial-hold', 'after-backup'])
            ->orderBy('work_ref')->pluck('state', 'work_ref')->all();
        self::assertSame(['included' => 'settled', 'partial-hold' => 'held', 'unknown' => 'pending_reconciliation'],
            array_intersect_key($reservations, array_flip(['included', 'partial-hold', 'unknown'])));
        $feature = $table('features')->where('id', $f->references()['feature'])->sole(['handler_id', 'handler_version']);
        self::assertSame('1', $feature->handler_version);
        $handler = $this->app->make(HandlerRegistry::class)->resolve(FeatureEvaluator::class, $feature->handler_id, $feature->handler_version);
        self::assertInstanceOf(BuiltinFeatureEvaluator::class, $handler);
        $inputs = $table('source_inputs')->orderBy('source_seq')->get(['source_seq', 'input_digest']);
        $inputThrough = '0';
        foreach ($inputs as $input) {
            $inputThrough = bcadd($inputThrough, '1', 0);
            self::assertSame($inputThrough, $input->source_seq);
            self::assertSame(hash('sha256', "source-$inputThrough"), $input->input_digest);
        }

        return [
            'projections' => $projections, 'projection_differences' => [], 'movements' => count($movements),
            'movement_digest' => hash('sha256', json_encode($movements, JSON_THROW_ON_ERROR)), 'outbox_rows' => $table('outbox')->count(),
            'reservation_states' => $reservations, 'seats' => $seats,
            'available_by_date' => [$at->format(DATE_ATOM) => $available[0], $boundary->format(DATE_ATOM) => $available[1]],
            'active_grants' => $active, 'last_full_allocation' => ['revision_id' => $latest, 'unit' => 'token', 'parts' => $allocations],
            'handler_versions' => ['meter' => $body['meter']['handler_version'], 'feature_evaluator' => $handler->version()], 'input_through' => $inputThrough,
        ];
    }
}
