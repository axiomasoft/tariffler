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
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\QuotasServiceProvider;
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
