<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/../../../core/tests/Access/Fixtures/TestAuthorityVerifier.php';
require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class SeatOccupancyS02aPostgresTest extends TestCase
{
    private const string PREFIX = 's02a_';

    private const string SPACE = '502a0000-0000-4000-8000-000000000001';

    private PostgresConnection $database;

    private string $schema;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->database = $this->app->make(CatalogStore::class)->connection();
        $this->schema = 'trf_s02a_'.bin2hex(random_bytes(8));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        $this->database->setTablePrefix(self::PREFIX);
        $this->database->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]), Artisan::output());

        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE,
            'seller_namespace' => 'test',
            'seller_type' => 'seller',
            'seller_external_id' => 'platform',
            'environment' => 'test',
            'namespace' => 'test',
            'space_key' => 'main',
        ]);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->schema)) {
                $this->database->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_read_snapshot_matches_live_seat_rows_without_creating_leases_and_missing_pool_is_unknown(): void
    {
        $meterId = (string) Str::uuid();
        $poolId = (string) Str::uuid();
        $otherPoolId = (string) Str::uuid();
        $missingPoolId = (string) Str::uuid();

        $this->database->table('trf_meters')->insert([
            'space_id' => self::SPACE,
            'id' => $meterId,
            'meter_key' => 'seats.active',
            'version' => '1',
            'unit' => 'seat',
            'scale' => 0,
            'aggregation' => 'seat_occupancy',
            'dimension_schema' => '{}',
            'handler_id' => 'builtin.seat',
            'handler_version' => '1',
            'digest' => hash('sha256', 'seats.active:v1'),
        ]);

        foreach ([$poolId => 'pool:seats:main', $otherPoolId => 'pool:seats:other'] as $id => $key) {
            $this->database->table('trf_pools')->insert([
                'space_id' => self::SPACE,
                'id' => $id,
                'pool_key' => $key,
                'owner_ref' => (new Ref('org', 'account', 'tenant-1'))->key(),
                'meter_id' => $meterId,
                'mode' => 'seats',
                'calendar_ref' => json_encode(['namespace' => 'test', 'type' => 'calendar', 'external_id' => 'utc'], JSON_THROW_ON_ERROR),
                'calendar_version' => '1',
                'calendar_rules' => '{"tz":"UTC"}',
            ]);
            $this->database->table('trf_pool_balances')->insert([
                'space_id' => self::SPACE,
                'pool_id' => $id,
                'meter_id' => $meterId,
                'mode' => 'seats',
                'granted' => '2',
                'held' => '0',
                'used' => $id === $poolId ? '1' : '1',
                'expired' => '0',
                'frozen' => '0',
            ]);
        }

        $activeSeatId = (string) Str::uuid();
        $releasedSeatId = (string) Str::uuid();
        $foreignSeatId = (string) Str::uuid();
        $this->database->table('trf_seat_allocations')->insert([
            [
                'space_id' => self::SPACE,
                'id' => $activeSeatId,
                'pool_id' => $poolId,
                'member_ref' => (new Ref('org', 'user', 'alice'))->key(),
                'acquired_at' => '2026-04-15T10:00:00Z',
                'released_at' => null,
                'acquire_key' => 'acq-alice',
                'release_key' => null,
            ],
            [
                'space_id' => self::SPACE,
                'id' => $releasedSeatId,
                'pool_id' => $poolId,
                'member_ref' => (new Ref('org', 'user', 'bob'))->key(),
                'acquired_at' => '2026-04-15T09:00:00Z',
                'released_at' => '2026-04-15T11:00:00Z',
                'acquire_key' => 'acq-bob',
                'release_key' => 'rel-bob',
            ],
            [
                'space_id' => self::SPACE,
                'id' => $foreignSeatId,
                'pool_id' => $otherPoolId,
                'member_ref' => (new Ref('org', 'user', 'carol'))->key(),
                'acquired_at' => '2026-04-15T10:00:00Z',
                'released_at' => null,
                'acquire_key' => 'acq-carol',
                'release_key' => null,
            ],
        ]);

        $this->app->instance(AuthorityVerifier::class, new TestAuthorityVerifier);
        $service = $this->app->make(SeatOccupancy::class);
        $beforeCount = $this->database->table('trf_seat_allocations')->count();
        $beforeMovements = $this->database->table('trf_movements')->count();

        // At 12:00: alice is active, bob is released (11:00), carol is in otherPool => occupied=1, available=1.
        $atNoon = $service->readSnapshot($this->database, self::SPACE, $poolId, new DateTimeImmutable('2026-04-15T12:00:00Z'));
        self::assertSame('known', $atNoon['status']);
        self::assertSame(2, $atNoon['limit']);
        self::assertSame(1, $atNoon['occupied']);
        self::assertSame(1, $atNoon['available']);
        self::assertFalse($atNoon['over_limit']);
        self::assertSame([$activeSeatId], $atNoon['active_seat_ids']);
        self::assertSame(1, $atNoon['ignored']['expired']);

        // Return / historical boundary check at 10:30: both alice and bob were active => occupied=2, available=0.
        $atMorning = $service->readSnapshot($this->database, self::SPACE, $poolId, new DateTimeImmutable('2026-04-15T10:30:00Z'));
        self::assertSame(2, $atMorning['occupied']);
        self::assertSame(0, $atMorning['available']);
        self::assertEqualsCanonicalizing([$activeSeatId, $releasedSeatId], $atMorning['active_seat_ids']);

        // Missing pool / source returns source_unavailable with null counts (never 0).
        $missing = $service->readSnapshot($this->database, self::SPACE, $missingPoolId, new DateTimeImmutable('2026-04-15T12:00:00Z'));
        self::assertSame('source_unavailable', $missing['status']);
        self::assertNull($missing['occupied']);
        self::assertNull($missing['available']);

        // Recalculation never creates leases or movements.
        self::assertSame($beforeCount, $this->database->table('trf_seat_allocations')->count());
        self::assertSame($beforeMovements, $this->database->table('trf_movements')->count());

        // Suppress unused warnings from required fixtures if any.
        unset(
            $atNoon['ignored']['foreign'],
        );
    }
}
