<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use Closure;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Str;
use LogicException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\MockObject\MockObject;
use RuntimeException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Tests\Consumer\ConsumerData;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;

require_once dirname(__DIR__, 4).'/tests/Consumer/QuotaSandbox.php';
require_once dirname(__DIR__, 4).'/tests/Consumer/QuotaFixture.php';

final class UsageTransitionGuardPostgresTest extends TestCase
{
    private QuotaSandbox $sandbox;

    private QuotaFixture $fixture;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class, SponsorshipServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->sandbox = new QuotaSandbox;
        $this->sandbox->open();
        $this->fixture = new QuotaFixture($this->app, $this->sandbox);
    }

    protected function tearDown(): void
    {
        try {
            $this->sandbox->close();
        } finally {
            parent::tearDown();
        }
    }

    public function test_default_registration_without_guard_leaves_contract_unbound_and_runs_standalone(): void
    {
        self::assertFalse($this->app->bound(UsageTransitionGuard::class));
        $store = $this->app->make(UsageStore::class);
        self::assertInstanceOf(UsageStore::class, $store);

        $record = $this->gaugeCommand();
        self::assertTrue($record());
        self::assertSame('open', $this->fixture->db->table('trf_stream_windows')->value('status'));

        $hold = $this->hold();
        $release = $this->fixture->release('B', 'work', $hold);
        self::assertSame(ReservationState::Released, $release->state);
        self::assertSame(2, $release->stateVersion);
        self::assertSame(2, $release->fence);
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_gauge_and_release_use_their_own_transactions_with_or_without_a_guard(bool $guarded): void
    {
        $f = $this->fixture;
        if ($guarded) {
            $guard = $this->guard();
            $guard->expects(self::once())->method('reopenWindows')->willReturnCallback(function (PostgresConnection $db, Closure $update): void {
                self::assertSame($this->sandbox->connection(direct: true), $db);
                self::assertSame(1, $db->transactionLevel());
                self::assertSame('sealed', $db->table('trf_stream_windows')->value('status'));
                $update();
                self::assertSame('open', $db->table('trf_stream_windows')->value('status'));
            });
            $guard->expects(self::once())->method('casReservation')->willReturnCallback(static function (PostgresConnection $db, Closure $update) use ($f): void {
                self::assertSame($f->db, $db);
                self::assertTrue($db->getPdo()->inTransaction());
                self::assertSame('held', $db->table('trf_reservations')->value('state'));
                $update();
                self::assertSame('released', $db->table('trf_reservations')->value('state'));
            });
        }
        $record = $this->gaugeCommand();
        self::assertTrue($record());
        self::assertFalse($record());
        self::assertSame('open', $f->db->table('trf_stream_windows')->value('status'));

        $hold = $this->hold();
        $release = $f->release('B', 'work', $hold);
        self::assertSame(ReservationState::Released, $release->state);
        self::assertSame(2, $release->stateVersion);
        self::assertSame(2, $release->fence);
        self::assertTrue($f->release('B', 'work', $hold)->command->replayed);
    }

    public function test_reopening_an_open_window_accepts_zero_rows_and_leaves_other_windows_sealed(): void
    {
        $retained = null;
        $this->guard()->expects(self::once())->method('reopenWindows')->willReturnCallback(
            static function (PostgresConnection $db, Closure $update) use (&$retained): void {
                $retained = $update;
                $update();
            },
        );
        $f = $this->fixture;
        $end = $f->start->modify('+1 month');
        $open = $f->window('open', $f->start, $end);
        $sealed = $f->window('sealed', $end, $end->modify('+1 month'));
        $f->db->table('trf_stream_windows')->where('id', $sealed)->update(['status' => 'sealed']);
        $window = $f->db->table('trf_stream_windows')->where('id', $open);
        $before = $window->value('xmin');
        $store = $this->app->make(UsageStore::class);
        $f->db->transaction(function () use ($store, $f, $window, &$retained): void {
            $store->reopenWindows($f->db, $f->space, [$window->sole()]);
            self::assertRevoked($retained);
        });
        self::assertSame($before, $window->value('xmin'));
        self::assertSame('sealed', $f->db->table('trf_stream_windows')->where('id', $sealed)->value('status'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_gauge_still_requires_both_connections_outside_a_transaction_on_entry(bool $direct): void
    {
        $this->guard()->expects(self::never())->method('reopenWindows');
        $record = $this->gaugeCommand();
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('Usage commands require an independent commit.');
        $this->sandbox->connection($direct)->transaction($record);
    }

    public function test_store_rejects_a_guarded_update_outside_a_transaction_before_admission(): void
    {
        $this->guard()->expects(self::never())->method('reopenWindows');
        $this->expectException(LogicException::class);
        $this->expectExceptionMessage('A guarded usage transition requires an active PostgreSQL transaction.');
        $this->app->make(UsageStore::class)->reopenWindows($this->fixture->db, $this->fixture->space, []);
    }

    public function test_guard_replacing_the_transaction_on_the_same_pdo_is_rejected(): void
    {
        $this->guard()->expects(self::once())->method('reopenWindows')->willReturnCallback(
            static function (PostgresConnection $db, Closure $update): void {
                $pdo = $db->getPdo();
                $pdo->rollBack();
                $pdo->beginTransaction();
                $update();
            },
        );
        $f = $this->fixture;
        $windowId = $f->window('w-replace', $f->start, $f->start->modify('+1 month'));
        $f->db->table('trf_stream_windows')->where('id', $windowId)->update(['status' => 'sealed']);
        $window = $f->db->table('trf_stream_windows')->where('id', $windowId)->sole();
        $store = $this->app->make(UsageStore::class);

        try {
            $f->db->transaction(fn () => $store->reopenWindows($f->db, $f->space, [$window]));
            self::fail('A replaced transaction on the same PDO passed guardedUpdate.');
        } catch (LogicException $exception) {
            self::assertSame('The usage transaction changed before the update.', $exception->getMessage());
        }
        self::assertSame('sealed', $f->db->table('trf_stream_windows')->where('id', $windowId)->value('status'));
    }

    public function test_declining_without_an_update_rolls_back_gauge_inputs_and_revokes_the_callback(): void
    {
        $retained = null;
        $this->guard()->expects(self::once())->method('reopenWindows')->willReturnCallback(
            static function (PostgresConnection $db, Closure $update) use (&$retained): void {
                $retained = $update;
            },
        );
        $record = $this->gaugeCommand();
        try {
            $record();
            self::fail('A declined update committed.');
        } catch (LogicException $exception) {
            self::assertSame('The guard did not execute the usage update.', $exception->getMessage());
        }
        $db = $this->sandbox->connection(direct: true);
        $db->transaction(fn () => self::assertRevoked($retained));
        self::assertSame('sealed', $db->table('trf_stream_windows')->value('status'));
        self::assertSame(0, $db->table('trf_gauge_samples')->count());
        self::assertSame(0, $db->table('trf_source_inputs')->count());
    }

    #[TestWith(['deny'])]
    #[TestWith(['repeat'])]
    #[TestWith(['fail'])]
    public function test_guard_failure_rolls_back_the_release_and_its_journal_entry(string $failure): void
    {
        $retained = null;
        $error = new RuntimeException($failure);
        $this->guard()->expects(self::once())->method('casReservation')->willReturnCallback(
            static function (PostgresConnection $db, Closure $update) use ($failure, $error, &$retained): void {
                $retained = $update;
                if ($failure === 'deny') {
                    throw $error;
                }
                $update();
                self::assertSame('released', $db->table('trf_reservations')->value('state'));
                if ($failure === 'repeat') {
                    $update();
                }
                throw $error;
            },
        );
        $hold = $this->hold();
        $db = $this->fixture->db;
        $movements = $db->table('trf_movements')->count();
        try {
            $this->fixture->release('B', 'work', $hold);
            self::fail('A failed guard committed.');
        } catch (LogicException $exception) {
            self::assertSame('repeat', $failure);
            self::assertSame('The usage update is no longer available.', $exception->getMessage());
        } catch (RuntimeException $exception) {
            self::assertNotSame('repeat', $failure);
            self::assertSame($error, $exception);
        }
        $db->transaction(fn () => self::assertRevoked($retained));
        self::assertSame('held', $db->table('trf_reservations')->value('state'));
        self::assertSame('10', $db->table('trf_pool_balances')->value('held'));
        self::assertSame($movements, $db->table('trf_movements')->count());
        self::assertFalse($db->table('trf_commands')->where('operation_key', 'release-work')->exists());
    }

    #[TestWith(['state', 'released'])]
    #[TestWith(['state_version', 2])]
    #[TestWith(['fence', 2])]
    public function test_guard_cannot_turn_a_mismatched_cas_into_success(string $column, string|int $stale): void
    {
        $db = $this->sandbox->connection(direct: true);
        $this->guard()->expects(self::once())->method('casReservation')->with(self::identicalTo($db))
            ->willReturnCallback(static fn (PostgresConnection $db, Closure $update) => $update());
        $hold = $this->hold();
        $store = $this->app->make(UsageStore::class);
        $row = $store->reservation($db, $this->fixture->space, $hold->reservationId);
        $row->$column = $stale;
        $before = clone $row;
        try {
            $db->transaction(fn () => $store->cas($db, $row, ReservationState::Released));
            self::fail('A stale reservation passed CAS.');
        } catch (LogicException $exception) {
            self::assertSame('The locked reservation changed before CAS.', $exception->getMessage());
        }
        self::assertEquals($before, $row);
        self::assertSame('held', $db->table('trf_reservations')->value('state'));
    }

    #[TestWith([false])]
    #[TestWith([true])]
    public function test_retry_gets_a_new_guard_scope_and_update_after_postgres_rolls_back(bool $reservation): void
    {
        $previous = null;
        $scope = "SELECT coalesce(current_setting('tariffler_fixture.guard', true), '')";
        $this->guard()->expects(self::exactly(2))->method($reservation ? 'casReservation' : 'reopenWindows')
            ->willReturnCallback(static function (PostgresConnection $db, Closure $update) use (&$previous, $scope): void {
                self::assertSame('', $db->scalar($scope));
                $db->selectOne("SELECT set_config('tariffler_fixture.guard', 'active', true)");
                if ($previous !== null) {
                    self::assertRevoked($previous);
                    $update();

                    return;
                }
                $previous = $update;
                $update();
                $db->unprepared("DO $$ BEGIN RAISE EXCEPTION 'retry' USING ERRCODE = '55P03'; END $$");
            });
        if ($reservation) {
            $hold = $this->hold();
            self::assertSame(ReservationState::Released, $this->fixture->release('B', 'work', $hold)->state);
            self::assertSame(2, $this->fixture->db->table('trf_reservations')->value('fence'));
        } else {
            $record = $this->gaugeCommand();
            self::assertTrue($record());
            self::assertSame(1, $this->fixture->db->table('trf_gauge_samples')->count());
        }
        self::assertSame('', $this->sandbox->connection(direct: ! $reservation)->scalar($scope));
    }

    public function test_x3_reopen_single_sealed_window_interrupt_rollback_replay_and_conflict(): void
    {
        $f = $this->fixture;
        $db = $f->db;
        $w1 = '';
        $guardCalls = 0;
        $failAfterReopen = true;
        $this->guard()->expects(self::exactly(2))->method('reopenWindows')->willReturnCallback(
            static function (PostgresConnection $conn, Closure $update) use (&$guardCalls, &$failAfterReopen, &$w1): void {
                $guardCalls++;
                $update();
                self::assertSame('open', $conn->table('trf_stream_windows')->where('id', $w1)->value('status'));
                if ($failAfterReopen) {
                    $failAfterReopen = false;
                    throw new RuntimeException('simulated_crash_between_reopen_and_outbox_insert');
                }
            },
        );

        $end1 = $f->start->modify('+1 month');
        $end2 = $end1->modify('+1 month');
        $end3 = $end2->modify('+1 month');
        $basis = ConsumerData::ref('basis', 'x3');

        $w1 = $f->window('x3-w1', $f->start, $end1, $basis);
        $w2 = $f->window('x3-w2', $end1, $end2, $basis);
        $w3 = $f->window('x3-w3', $end2, $end3, $basis);

        $spaceB = (string) Str::uuid();
        $db->table('trf_spaces')->insert([
            'id' => $spaceB,
            'seller_namespace' => 'consumer',
            'seller_type' => 'seller',
            'seller_external_id' => 'space-b',
            'environment' => 'test',
            'namespace' => 'consumer',
            'space_key' => 'space-b',
        ]);
        $wb1 = (string) Str::uuid();
        $db->table('trf_stream_windows')->insert([
            'space_id' => $spaceB,
            'id' => $wb1,
            'export_partition' => 'x3-b',
            'period_ref' => 'x3-b',
            'starts_at' => $f->start->format('c'),
            'ends_at' => $end1->format('c'),
            'status' => 'sealed',
            'basis_refs' => '[]',
            'required_inputs' => '{}',
        ]);

        $db->table('trf_stream_windows')->whereIn('id', [$w1, $w3])->update(['status' => 'sealed']);
        $w2XminBefore = $db->table('trf_stream_windows')->where('id', $w2)->value('xmin');

        $spaceRef = ConsumerData::ref('space', $f->space);
        $source = ConsumerData::ref('source', 'x3');
        $evidence = ConsumerData::ref('evidence', 'x3');
        $meter = $f->meter('x3-meter', 'unit', MeterAggregation::Additive);
        $fact = new UsageFact($source, 'x3-fact', 'attempt-1', $meter, 'unit', '2', $f->start, $end1, $evidence, workRef: 'x3-work');
        $snapshot = (object) [
            'commercial_mapping' => (object) ['mappingRef' => 'x3-map', 'componentRef' => 'usage'],
            'original_basis_ref' => $basis->key(),
            'commercial_window_id' => $w1,
        ];
        $priorRev = (string) Str::uuid();
        $newRev = (string) Str::uuid();
        $store = $this->app->make(UsageStore::class);
        $snapshotId = $store->storeSnapshot($db, $f->space, $f->start, 0, $basis, 'x3-w1', [
            'allocator_version' => '1',
            'included_max' => '0',
            'billable_max' => '10',
        ]);
        $revisionRow = static fn (string $id, int $rev, string $qty, ?string $predecessorId = null, ?string $predecessorDigest = null, ?string $reasonRef = null): array => [
            'space_id' => $f->space,
            'id' => $id,
            'source_ref' => $source->key(),
            'fact_id' => 'x3-fact',
            'revision' => $rev,
            'predecessor_id' => $predecessorId,
            'predecessor_digest' => $predecessorDigest,
            'snapshot_id' => $snapshotId,
            'work_ref' => 'x3-work',
            'meter_id' => $meter,
            'unit' => 'unit',
            'quantity' => $qty,
            'physical_breakdown' => '{}',
            'started_at' => $f->start->format('c'),
            'ended_at' => $end1->format('c'),
            'evidence_ref' => $evidence->key(),
            'reason_ref' => $reasonRef,
            'digest' => hash('sha256', "x3-rev-$rev"),
            'result_body' => '{}',
        ];
        $priorRevDigest = hash('sha256', 'x3-rev-1');
        $db->table('trf_usage_revisions')->insert($revisionRow($priorRev, 1, '0'));
        $lineKey = CanonicalJson::commandDigest([
            'space' => UsageStore::uuid($f->space),
            'source' => $source,
            'operation' => 'x3-work',
            'meter' => $meter,
            'category' => 'usage',
            'commercial_basis' => $basis,
        ]);
        $priorPayload = CanonicalJson::encodeCommandResult([
            'usage_fact_id' => 'x3-fact',
            'from' => $f->start->format('Y-m-d\TH:i:s.uP'),
            'until' => $end1->format('Y-m-d\TH:i:s.uP'),
            'receipt' => 'prior-receipt-1',
        ]);
        $db->table('trf_outbox_sequences')->insert([
            'space_id' => $f->space,
            'window_id' => $w1,
            'out_through' => '1',
        ]);
        $db->table('trf_outbox')->insert(QuotaStore::row($f->space, [
            'window_id' => $w1,
            'out_seq' => '1',
            'line_key' => $lineKey,
            'source_ref' => $source->key(),
            'fact_id' => $lineKey,
            'export_revision' => '1',
            'usage_revision_id' => $priorRev,
            'mapping_ref' => 'x3-map',
            'quantity' => '1',
            'payload' => $priorPayload,
            'digest' => hash('sha256', 'prior-digest'),
        ]));

        $streams = $this->app->make(StreamStore::class);
        $journal = $this->app->make(CommandJournal::class);
        $identity = CommandIdentity::fromPayload($spaceRef, $source, 'x3.publish_revision', 'x3-key-1', ['window' => $w1, 'rev' => 2]);

        $callbackRuns = 0;
        $reason = ConsumerData::ref('reason', 'x3-correction')->key();
        $publish = static function (PostgresConnection $tx) use ($streams, $f, $w1, $fact, $snapshot, $newRev, $priorRev, $priorRevDigest, $reason, $revisionRow, &$callbackRuns): CommandEffect {
            $callbackRuns++;
            $tx->table('trf_usage_revisions')->insert($revisionRow($newRev, 2, '0', $priorRev, $priorRevDigest, $reason));
            $windowRow = $tx->table('trf_stream_windows')->where('space_id', $f->space)->where('id', $w1)->sole();
            $effect = new CommandEffect(CommandResultCode::Succeeded, $newRev, ['billable' => '2']);
            $streams->publishRevision($tx, $f->space, [$windowRow], $fact, $snapshot, $effect);

            return $effect;
        };

        // 1. Interrupt between reopening W1 and writing the outbox line: whole transaction rolls back.
        try {
            $journal->run($identity, $publish);
            self::fail('Expected simulated crash to roll back.');
        } catch (RuntimeException $exception) {
            self::assertSame('simulated_crash_between_reopen_and_outbox_insert', $exception->getMessage());
        }

        self::assertSame('sealed', $db->table('trf_stream_windows')->where('id', $w1)->value('status'));
        self::assertSame('open', $db->table('trf_stream_windows')->where('id', $w2)->value('status'));
        self::assertSame('sealed', $db->table('trf_stream_windows')->where('id', $w3)->value('status'));
        self::assertSame('sealed', $db->table('trf_stream_windows')->where('id', $wb1)->value('status'));
        self::assertSame(1, $db->table('trf_outbox')->where('window_id', $w1)->count());
        self::assertNull($journal->lookup($identity));

        // 2. Retry command and commit: only W1 opens, W2 untouched, W3 & B stay sealed, 1 new row, prior receipt intact.
        $committed = $journal->run($identity, $publish);
        self::assertSame(CommandResultCode::Succeeded, $committed->resultCode);
        self::assertFalse($committed->replayed);
        self::assertSame(2, $callbackRuns);
        self::assertSame('open', $db->table('trf_stream_windows')->where('id', $w1)->value('status'));
        self::assertSame('open', $db->table('trf_stream_windows')->where('id', $w2)->value('status'));
        self::assertSame($w2XminBefore, $db->table('trf_stream_windows')->where('id', $w2)->value('xmin'));
        self::assertSame('sealed', $db->table('trf_stream_windows')->where('id', $w3)->value('status'));
        self::assertSame('sealed', $db->table('trf_stream_windows')->where('id', $wb1)->value('status'));
        self::assertSame(2, $db->table('trf_outbox')->where('window_id', $w1)->count());
        self::assertSame('2', $db->table('trf_outbox_sequences')->where('window_id', $w1)->value('out_through'));
        self::assertStringContainsString(
            'prior-receipt-1',
            (string) $db->table('trf_outbox')->where('window_id', $w1)->where('out_seq', '1')->value('payload'),
        );

        // 3. Lost response after commit: reread + replay with same key & body is idempotent.
        $reread = $journal->lookup($identity);
        self::assertNotNull($reread);
        self::assertSame(CommandResultCode::Succeeded, $reread->resultCode);
        self::assertSame($newRev, $reread->resultRef);

        $replayed = $journal->run($identity, $publish);
        self::assertTrue($replayed->replayed);
        self::assertSame(2, $callbackRuns);
        self::assertSame(2, $guardCalls);
        self::assertSame(2, $db->table('trf_outbox')->where('window_id', $w1)->count());

        // 4. Same key with different body produces idempotency_conflict without side effects.
        $conflicting = CommandIdentity::fromPayload($spaceRef, $source, 'x3.publish_revision', 'x3-key-1', ['window' => $w1, 'rev' => 999]);
        $conflict = $journal->run($conflicting, $publish);
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflict->resultCode);
        self::assertSame(2, $callbackRuns);
        self::assertSame(2, $db->table('trf_outbox')->where('window_id', $w1)->count());
    }

    public function test_x4_concurrent_cas_release_and_exception_after_callback_before_commit(): void
    {
        $f = $this->fixture;
        $db1 = $f->db;
        $db2 = $this->sandbox->connection(direct: true);
        self::assertNotSame(
            $db1->scalar('SELECT pg_catalog.pg_backend_pid()'),
            $db2->scalar('SELECT pg_catalog.pg_backend_pid()'),
        );

        $guardActive = false;
        $this->guard()->expects(self::exactly(3))->method('casReservation')->willReturnCallback(
            static function (PostgresConnection $conn, Closure $update) use (&$guardActive): void {
                $guardActive = true;
                try {
                    $update();
                } finally {
                    $guardActive = false;
                }
            },
        );

        $hold = $this->hold();
        $db1->table('trf_reservations')->where('id', $hold->reservationId)->update([
            'state' => 'held',
            'state_version' => 7,
            'fence' => 11,
        ]);

        $store = $this->app->make(UsageStore::class);
        $reader1Row = $store->reservation($db1, $f->space, $hold->reservationId);
        $reader2Row = $store->reservation($db2, $f->space, $hold->reservationId);
        self::assertSame(7, $reader1Row->state_version);
        self::assertSame(11, $reader1Row->fence);
        self::assertSame(7, $reader2Row->state_version);
        self::assertSame(11, $reader2Row->fence);

        // 1. Reader 1 transitions 7/11 -> 8/12 and returns held balance once.
        $movementsBefore = $db1->table('trf_movements')->count();
        $actor = ConsumerData::ref('actor', 'x4');
        $db1->transaction(static function () use ($store, $db1, $reader1Row, $actor): void {
            $store->cas($db1, $reader1Row, ReservationState::Released);
            $store->returnHold($db1, $reader1Row, $actor, 'x4-release-1');
        });
        self::assertFalse($guardActive);
        self::assertSame('released', $db1->table('trf_reservations')->where('id', $hold->reservationId)->value('state'));
        self::assertSame(8, $db1->table('trf_reservations')->where('id', $hold->reservationId)->value('state_version'));
        self::assertSame(12, $db1->table('trf_reservations')->where('id', $hold->reservationId)->value('fence'));
        self::assertSame('0', $db1->table('trf_pool_balances')->value('held'));
        self::assertSame($movementsBefore + 1, $db1->table('trf_movements')->count());

        // 2. Reader 2 CAS with stale 7/11 affects 0 rows, throws, no second return, reread shows released/8/12.
        $secondReturnReached = false;
        try {
            $db2->transaction(static function () use ($store, $db2, $reader2Row, $actor, &$secondReturnReached): void {
                $store->cas($db2, $reader2Row, ReservationState::Released);
                $secondReturnReached = true;
                $store->returnHold($db2, $reader2Row, $actor, 'x4-release-2');
            });
            self::fail('Second CAS on stale 7/11 should fail.');
        } catch (LogicException $exception) {
            self::assertSame('The locked reservation changed before CAS.', $exception->getMessage());
        }
        self::assertFalse($secondReturnReached);
        self::assertFalse($guardActive);
        self::assertSame($movementsBefore + 1, $db2->table('trf_movements')->count());
        $reread = $store->reservation($db2, $f->space, $hold->reservationId);
        self::assertSame('released', $reread->state);
        self::assertSame(8, $reread->state_version);
        self::assertSame(12, $reread->fence);

        // 3. Fresh Q2 with exception after callback before commit rolls back to held/7/11; next request inherits no guard.
        $hold2 = $f->reserve('B', 'work-2', '10');
        $db1->table('trf_reservations')->where('id', $hold2->reservationId)->update([
            'state' => 'held',
            'state_version' => 7,
            'fence' => 11,
        ]);
        $q2Row = $store->reservation($db1, $f->space, $hold2->reservationId);
        $movementsBeforeQ2 = $db1->table('trf_movements')->count();
        try {
            $db1->transaction(static function () use ($store, $db1, $q2Row, $actor): void {
                $store->cas($db1, $q2Row, ReservationState::Released);
                $store->returnHold($db1, $q2Row, $actor, 'x4-q2-fail');
                throw new RuntimeException('simulated_exception_after_cas_callback_before_commit');
            });
            self::fail('Expected exception after CAS callback before commit.');
        } catch (RuntimeException $exception) {
            self::assertSame('simulated_exception_after_cas_callback_before_commit', $exception->getMessage());
        }
        self::assertFalse($guardActive);
        $q2After = $store->reservation($db1, $f->space, $hold2->reservationId);
        self::assertSame('held', $q2After->state);
        self::assertSame(7, $q2After->state_version);
        self::assertSame(11, $q2After->fence);
        self::assertSame('10', $db1->table('trf_pool_balances')->value('held'));
        self::assertSame($movementsBeforeQ2, $db1->table('trf_movements')->count());
    }

    private function guard(): UsageTransitionGuard&MockObject
    {
        $guard = $this->createMock(UsageTransitionGuard::class);
        $this->app->instance(UsageTransitionGuard::class, $guard);

        return $guard;
    }

    private static function assertRevoked(Closure $update): void
    {
        try {
            $update();
            self::fail('A retained update ran again.');
        } catch (LogicException $exception) {
            self::assertSame('The usage update is no longer available.', $exception->getMessage());
        }
    }

    private function gaugeCommand(): Closure
    {
        $f = $this->fixture;
        $window = (string) Str::uuid();
        $source = ConsumerData::ref('source', 'worker');
        $basis = ConsumerData::ref('basis', 'storage');
        $series = ConsumerData::ref('series', 'storage');
        $meter = $f->meter('storage', 'byte', MeterAggregation::StorageGauge);
        $this->app->make(RecordSourceInput::class)->registerWindow(
            $f->space, $window, 'storage', 'period', $f->start, $f->start->modify('+1 day'),
            [$basis], ['input' => $source], gaugeSeries: [new GaugeSeries($series, $meter, $source, $basis)],
        );
        $f->db->table('trf_stream_windows')->where('id', $window)->update(['status' => 'sealed']);
        $sample = new GaugeSample($series, 'first', 1, $f->start, GaugeSampleState::Active, '10', $window, 'input', '1');
        $gauge = $this->app->make(StorageGauge::class);

        return static fn (): bool => $gauge->recordGauge($f->space, $source, $sample);
    }

    private function hold(): ReservationReceipt
    {
        $f = $this->fixture;
        $school = $f->query('B')->beneficiary;
        $basis = ConsumerData::ref('basis', 'B');
        $assignment = $f->assign('self-pay', $school, basis: $basis, payer: $school);
        $pool = $f->pool('local');
        $f->bind('B', $assignment, $basis, 'direct', $pool, '100');
        $end = $f->start->modify('+1 month');
        QuotaFixture::result($f->grant($pool, 'grant-local', ['initial', $school, 'v1', '100', $f->start, $end, ConsumerData::ref('evidence', 'issue')]));
        $f->window('monthly', $f->start, $end, $basis);
        $hold = $f->reserve('B', 'work', '10');
        self::assertSame(ReservationState::Held, $hold->state);

        return $hold;
    }
}
