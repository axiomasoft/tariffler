<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;

final class FiniteGrantS02cPostgresTest extends TestCase
{
    private const string SPACE = '502c0000-0000-4000-8000-000000000001';

    private const string OTHER_SPACE = '502c0000-0000-4000-8000-000000000002';

    private PostgresConnection $db;

    private string $schema;

    private ConfigureFunding $funding;

    private GrantLedger $ledger;

    private Ref $school;

    private Ref $evidence;

    private Ref $source;

    private FundingCalendar $calendar;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 's02c_'.bin2hex(random_bytes(8));
        $postgres = Config::array('database.connections.pgsql');
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        Config::set('database.connections.pgsql', array_replace($postgres, [
            'search_path' => [$this->schema, 'public'],
            'prefix' => 's02c_',
            'direct' => ['host' => $postgres['host']],
        ]));
        Config::set('database.connections.tariffler_unused_default', [
            'driver' => 'pgsql',
            'host' => '127.0.0.1',
            'port' => '1',
            'database' => 'tariffler_unused_default',
            'username' => 'tariffler_unused',
            'password' => '',
        ]);
        Config::set('database.default', 'tariffler_unused_default');
        Config::set('tariffler.connection', null);
        $this->db = CentralConnection::database();
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());
        $this->funding = $this->app->make(ConfigureFunding::class);
        $this->ledger = $this->app->make(GrantLedger::class);
        $this->school = new Ref('acme', 'school', 'school-s02c');
        $this->evidence = new Ref('commerce', 'evidence', 's02c-grant-evidence');
        $this->source = new Ref('commerce', 'source', 's02c-funding-service');
        $this->calendar = new FundingCalendar(new Ref('commerce', 'calendar', 'utc-month'), 'v1', 'UTC');
        foreach ([self::SPACE, self::OTHER_SPACE] as $space) {
            $this->db->table('trf_spaces')->insert([
                'id' => $space,
                'seller_namespace' => 'commerce',
                'seller_type' => 'organization',
                'seller_external_id' => 'seller',
                'environment' => 'test',
                'namespace' => 'acme',
                'space_key' => $space,
            ]);
        }
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->db)) {
                $this->db->statement("DROP SCHEMA $this->schema CASCADE");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_finite_grant_boundaries_historical_return_and_space_isolation(): void
    {
        $meter = $this->meter();
        $pool = $this->pool('s02c-finite', $meter);

        $startsAt = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-04-15T11:00:00Z');
        $grantId = $this->issue('grant-5', $pool, '5', $startsAt, $expiresAt);

        // Record 3 consumed units on the finite grant and balance.
        $this->db->table('trf_grants')->where('space_id', self::SPACE)->where('id', $grantId)->update(['used' => '3']);
        $this->db->table('trf_pool_balances')->where('space_id', self::SPACE)->where('pool_id', $pool)->update(['used' => '3']);

        // Add an expired grant (100) and a voided grant (50) that must NOT expand available quantity.
        $expiredGrantId = $this->issue('grant-expired', $pool, '100', new DateTimeImmutable('2026-04-15T08:00:00Z'), $startsAt);
        $voidedGrantId = $this->issue('grant-voided', $pool, '50', $startsAt, $expiresAt);
        $voidArgs = [$pool, new DateTimeImmutable('2026-04-15T10:15:00Z'), 'superseded', $this->evidence];
        $voidReceipt = $this->ledger->voidGrant($this->proof(GrantLedger::VOID_GRANT, $voidedGrantId, 'void-50', GrantLedger::voidInput(...$voidArgs)), ...$voidArgs);
        self::assertSame(CommandResultCode::Succeeded, $voidReceipt->resultCode);

        // Before any grant starts: 0 units available.
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T07:59:59.999999Z'))['available']);
        // 1us before 10:00: only grant-expired [08:00, 10:00) is active; grant-5 and grant-voided have not started.
        self::assertSame('100', $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T09:59:59.999999Z'))['available']);
        // At exact 10:00: grant-expired drops to 0, grant-5 gives 2, grant-voided gives 50 until 10:15.
        self::assertSame('52', $this->ledger->remaining(self::SPACE, $pool, $startsAt)['available']);
        // At exact void boundary 10:15: voided grant drops to 0, only grant-5's 2 units remain.
        self::assertSame('2', $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T10:15:00Z'))['available']);
        // 1us before expiry 11:00: only 2 units remain (expired 100 and voided 50 do not expand entitlement).
        $beforeEnd = $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T10:59:59.999999Z'));
        self::assertSame(PoolMode::FiniteGrants, $beforeEnd['mode']);
        self::assertSame('2', $beforeEnd['eligible']);
        self::assertSame('2', $beforeEnd['available']);

        // At and after exclusive right boundary: 0 units remain.
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, $expiresAt)['available']);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T11:00:00.000001Z'))['available']);

        // Expire the grant and verify historical boundary return keeps used=3 and term intact.
        $expireReceipt = $this->ledger->expireGrant(
            $this->proof(GrantLedger::EXPIRE_GRANT, $grantId, 'expire-5', GrantLedger::expiryInput($pool, $expiresAt)),
            $pool,
            $expiresAt,
        );
        self::assertSame(CommandResultCode::Succeeded, $expireReceipt->resultCode);
        $this->ledger->expireGrant(
            $this->proof(GrantLedger::EXPIRE_GRANT, $expiredGrantId, 'expire-100', GrantLedger::expiryInput($pool, $expiresAt)),
            $pool,
            $expiresAt,
        );

        $beforeClosure = $this->ledger->remaining(self::SPACE, $pool, new DateTimeImmutable('2026-04-15T10:59:59.999999Z'));
        self::assertSame('2', $beforeClosure['eligible']);
        self::assertSame('2', $beforeClosure['available']);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, $expiresAt)['available']);

        $row = $this->db->table('trf_grants')->where('space_id', self::SPACE)->where('id', $grantId)->sole();
        self::assertSame('5', $row->granted);
        self::assertSame('3', $row->used);
        self::assertSame('2', $row->expired);
        self::assertEquals($startsAt, new DateTimeImmutable($row->starts_at));
        self::assertEquals($expiresAt, new DateTimeImmutable($row->expires_at));

        // Cross-space read must fail closed and never leak SPACE grants.
        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('pool_unavailable');
        $this->ledger->remaining(self::OTHER_SPACE, $pool, new DateTimeImmutable('2026-04-15T10:30:00Z'));
    }

    private function meter(): string
    {
        $definition = new class implements MeterDefinition
        {
            public function id(): string
            {
                return 'credits';
            }

            public function version(): string
            {
                return '1';
            }

            public function describe(): array
            {
                return ['unit' => 'unit', 'scale' => 0, 'aggregation' => MeterAggregation::Additive, 'dimension_schema' => []];
            }

            public function validate(array $fact): void {}

            public function estimate(array $upperBounds, array $params): string
            {
                return '0';
            }

            public function measure(array $confirmedBreakdown, array $params): string
            {
                return '0';
            }
        };
        $receipt = $this->funding->registerMeter(
            $this->proof(ConfigureFunding::REGISTER_METER, 'credits', 'meter-s02c', ConfigureFunding::meterInput('1', $definition)),
            '1',
            $definition,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function pool(string $key, string $meter): string
    {
        $args = [$this->school, $meter, PoolMode::FiniteGrants, $this->calendar, null];
        $receipt = $this->funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, $key, 'pool-'.$key, ConfigureFunding::poolInput(...$args)),
            ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function issue(string $occurrence, string $pool, string $quantity, DateTimeImmutable $startsAt, ?DateTimeImmutable $expiresAt): string
    {
        $args = [$occurrence, $this->school, 'v1', $quantity, $startsAt, $expiresAt, $this->evidence, null, 0, null, null];
        $receipt = $this->ledger->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $pool, 'issue-'.$occurrence, GrantLedger::issueInput(...$args)),
            ...$args,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    /** @param array<string, mixed> $input */
    private function proof(string $action, string $resource, string $operation, array $input): AdminProof
    {
        $actor = new Ref('commerce', 'operator', 's02c-admin');
        $digest = AdminProof::digest($actor, $this->source, self::SPACE, $action, $resource, $operation, 0, $input);

        return new AdminProof($actor, $this->source, self::SPACE, $action, $resource, $operation, $digest, new DateTimeImmutable('+1 hour'));
    }
}
