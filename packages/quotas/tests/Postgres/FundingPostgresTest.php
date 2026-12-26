<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\QuotasServiceProvider;

final class FundingPostgresTest extends TestCase
{
    private const string SPACE = 'e3100000-0000-4000-8000-000000000001';

    private const string OTHER_SPACE = 'e3100000-0000-4000-8000-000000000002';

    private const string ASSIGNMENT = 'e3100000-0000-4000-8000-00000000000a';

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
        $this->schema = 'quotas_'.bin2hex(random_bytes(8));
        $postgres = Config::array('database.connections.pgsql');
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        Config::set('database.connections.pgsql', array_replace($postgres, [
            'search_path' => [$this->schema, 'public'], 'prefix' => 'e31_',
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
        $this->school = new Ref('acme', 'school', 'school-a');
        $this->evidence = new Ref('commerce', 'evidence', 'signed-funding');
        $this->source = new Ref('commerce', 'source', 'funding-service');
        $this->calendar = new FundingCalendar(new Ref('commerce', 'calendar', 'utc-month'), 'v1', 'UTC');
        foreach ([self::SPACE, self::OTHER_SPACE] as $space) {
            $this->db->table('trf_spaces')->insert([
                'id' => $space, 'seller_namespace' => 'commerce', 'seller_type' => 'organization',
                'seller_external_id' => 'seller', 'environment' => 'test', 'namespace' => 'acme', 'space_key' => $space,
            ]);
        }
        $this->db->table('trf_assignments')->insert(['space_id' => self::SPACE, 'id' => self::ASSIGNMENT, 'assignment_key' => 'school-plan']);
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

    public function test_november_and_december_eligibility_and_independent_school_windows(): void
    {
        $meter = $this->meter();
        $pool = $this->pool('shared', $meter);
        $this->pool('school-tranche', $meter);
        $basis = new Ref('commerce', 'included-basis', 'agreement');
        $otherSchool = new Ref('acme', 'school', 'school-b');
        $common = new Ref('commerce', 'scope', 'all-schools');
        $november = self::at('2026-11-15T00:00:00Z');
        $december = self::at('2026-12-02T00:00:00Z');
        $monthStart = self::at('2026-11-01T00:00:00Z');
        $boundary = self::at('2026-12-01T00:00:00Z');

        $exact = $this->bind('school-a', $this->school, $basis, $meter, $pool, $monthStart, '120');
        $default = $this->bind('common', $common, $basis, $meter, $pool, $monthStart, '30');
        self::assertNull($this->funding->resolveBinding(self::SPACE, $this->decision($otherSchool, $basis), $meter, $november)['binding']);
        self::assertSame($default->resultRef, $this->funding->resolveBinding(self::SPACE, $this->decision($otherSchool, $basis), $meter, $november, $common)['binding']->id);
        $other = $this->bind('school-b', $otherSchool, $basis, $meter, $pool, $monthStart, '80');
        self::assertSame($exact->resultRef, $this->funding->resolveBinding(self::SPACE, $this->decision($this->school, $basis), $meter, $november, $common)['binding']->id);
        self::assertSame(DecisionReason::MissingPoolBinding, $this->funding->resolveBinding(
            self::SPACE, $this->decision($this->school, new Ref('commerce', 'included-basis', 'wrong')), $meter, $november, $common,
        )['reason']);
        $overlap = $this->bind('overlap', $this->school, $basis, $meter, $pool, $monthStart, '80');
        self::assertSame('overlapping_segments', $overlap->resultBody['reason']);
        $sharedCounter = $this->bind('different-scope', $otherSchool, $basis, $meter, $pool, $monthStart, '80', sublimitKey: 'school-a');
        self::assertSame('sublimit_scope_conflict', $sharedCounter->resultBody['reason']);
        $windows = $this->funding->openBindingWindows(self::SPACE, $exact->resultRef, [$november, $december]);
        $otherWindows = $this->funding->openBindingWindows(self::SPACE, $other->resultRef, [$november]);
        self::assertNotSame($windows['2026-11']['id'], $otherWindows['2026-11']['id']);

        $expiring = $this->issue('november', $pool, '100', $monthStart, $boundary);
        $permanent = $this->issue('purchase', $pool, '40', $monthStart);
        $decemberGrant = $this->issue('december', $pool, '60', $boundary, self::at('2027-01-01T00:00:00Z'));
        self::assertSame(3, $this->db->table('trf_grants')->count());
        self::assertSame(['140', '120', '120'], $this->amounts($pool, $november, $exact->resultRef));
        self::assertSame(['100', '100', '120'], $this->amounts($pool, $december, $exact->resultRef));
        self::assertSame(['100', '100', '120'], $this->amounts($pool, $boundary, $exact->resultRef));

        $updated = $this->bind('school-a', $this->school, $basis, $meter, $pool, $november, '125', 1);
        self::assertSame($updated->resultRef, $this->funding->resolveBinding(self::SPACE, $this->decision($this->school, $basis), $meter, $november)['binding']->id);
        self::assertSame($exact->resultRef, $this->funding->resolveBinding(self::SPACE, $this->decision($this->school, $basis, $exact->policyEpoch), $meter, $november)['binding']->id);
        $remainder = $this->funding->resolveBinding(self::SPACE, $this->decision($this->school, $basis), $meter, $monthStart)['binding'];
        self::assertSame('120', $remainder->sublimit_minor);
        $this->db->table('trf_binding_windows')->where('id', $windows['2026-11']['id'])->update(['held' => '7', 'used' => '3']);
        $updatedWindows = $this->funding->openBindingWindows(self::SPACE, $updated->resultRef, [$november, $december]);
        self::assertSame($windows['2026-11']['id'], $updatedWindows['2026-11']['id']);
        self::assertSame('115', $updatedWindows['2026-11']['available']);
        self::assertSame('125', $updatedWindows['2026-12']['available']);
        self::assertSame(['140', '115', '125'], $this->amounts($pool, $november, $updated->resultRef));
        self::assertSame('80', $this->ledger->remaining(self::SPACE, $pool, $november, $other->resultRef)['available']);

        self::assertSame(CommandResultCode::Succeeded, $this->expire($pool, $expiring, $boundary)->resultCode);
        self::assertSame(['100', '100', '125'], $this->amounts($pool, $december, $updated->resultRef));
        self::assertSame('140', $this->ledger->remaining(self::SPACE, $pool, $november)['eligible']);
        self::assertNull($this->grant($permanent)->expires_at);
        self::assertEquals($boundary, self::at($this->grant($decemberGrant)->starts_at));
        self::assertSame('100', $this->grant($expiring)->expired);
        self::assertSame('200', $this->db->table('trf_pool_balances')->where('pool_id', $pool)->value('granted'));
    }

    public function test_transfer_is_atomic_idempotent_and_preserves_provenance_and_lock_order(): void
    {
        $meter = $this->meter();
        $donor = $this->pool('sponsor', $meter);
        $recipient = $this->pool('school', $meter);
        $third = $this->pool('school-return', $meter);
        $at = self::at('2026-11-20T00:00:00Z');
        $expiry = self::at('2026-12-01T00:00:00Z');
        $origin = $this->issue('origin', $donor, '100', self::at('2026-11-01T00:00:00Z'), $expiry);
        self::assertSame('100', $this->ledger->remaining(self::SPACE, $donor, $at)['available']);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $recipient, $at)['available']);

        $this->db->enableQueryLog();
        $receipt = $this->transfer('T', $donor, $recipient, '30', $at);
        $locks = array_values(array_filter($this->db->getQueryLog(), static fn (array $q): bool => str_contains($q['query'], 'for no key update')));
        $this->db->disableQueryLog();
        self::assertStringContainsString('from "e31_trf_pools"', $locks[0]['query']);
        self::assertStringContainsString('order by "id" asc for no key update', $locks[0]['query']);
        self::assertStringContainsString('from "e31_trf_pool_balances"', $locks[1]['query']);
        self::assertStringContainsString('order by "pool_id" asc for no key update', $locks[1]['query']);
        self::assertStringContainsString('from "e31_trf_grants"', $locks[2]['query']);
        self::assertStringContainsString('order by "id" asc for no key update', $locks[2]['query']);
        $replay = $this->transfer('T', $donor, $recipient, '30', $at);
        self::assertTrue($replay->replayed);
        self::assertSame($receipt->resultBody, $replay->resultBody);
        self::assertSame(CommandResultCode::IdempotencyConflict, $this->transfer('T', $donor, $recipient, '31', $at)->resultCode);
        $part = $receipt->resultBody['parts'][0];
        $child = $this->grant($part['grant_id']);
        self::assertSame($origin, $part['source_grant_id']);
        self::assertEquals($expiry, self::at($child->expires_at));
        self::assertSame($this->grant($origin)->funding_evidence, $child->funding_evidence);
        self::assertSame(CommandResultCode::Succeeded, $this->transfer('consume-five', $recipient, $third, '5', $at)->resultCode);
        self::assertSame('70', $this->ledger->remaining(self::SPACE, $donor, $at)['available']);
        self::assertSame('25', $this->ledger->remaining(self::SPACE, $recipient, $at)['available']);
        self::assertSame(2, $this->db->table('trf_movements')->where('transfer_ref', $part['transfer_ref'])->count());
        self::assertSame('0', $this->grant($origin)->held);
        self::assertSame('0', $this->grant($origin)->used);
        $projections = $this->db->table('trf_pool_balances')->whereIn('pool_id', [$donor, $recipient])->get()->keyBy('pool_id');
        self::assertSame(['70', '0', '0'], [$projections[$donor]->granted, $projections[$donor]->held, $projections[$donor]->used]);
        self::assertSame(['25', '0', '0'], [$projections[$recipient]->granted, $projections[$recipient]->held, $projections[$recipient]->used]);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $recipient, $expiry)['available']);
        self::assertSame('100', $this->ledger->remaining(self::SPACE, $donor, $at->modify('-1 second'))['available']);

        $invalid = (array) $this->db->table('trf_movements')->where('transfer_ref', $part['transfer_ref'])->where('kind', 'transfer_out')->first();
        $invalid['transfer_ref'] = 'unpaired';
        $invalid['effect_key'] = 'unpaired';
        $this->expectSqlState('23514', fn () => $this->db->transaction(fn () => $this->db->table('trf_movements')->insert($invalid)));
        $this->expectSqlState('55000', fn () => $this->db->table('trf_movements')->where('transfer_ref', $part['transfer_ref'])->delete());
        $this->expectSqlState('55000', fn () => $this->db->statement('TRUNCATE "e31_trf_movements"'));
    }

    public function test_split_transfer_uses_contract_order_and_exact_38_digit_quantities(): void
    {
        $meter = $this->meter();
        $donor = $this->pool('donor', $meter);
        $recipient = $this->pool('recipient', $meter);
        $at = self::at('2026-11-20T00:00:00Z');
        $late = $this->issue('late', $donor, '90000000000000000000000000000000000000', $at);
        $early = $this->issue('early', $donor, '2', $at, self::at('2026-12-01T00:00:00Z'));
        $transfer = $this->transfer('split', $donor, $recipient, '90000000000000000000000000000000000001', $at);
        self::assertSame(CommandResultCode::Succeeded, $transfer->resultCode);
        $parts = $transfer->resultBody['parts'];
        self::assertSame([$early, $late], array_column($parts, 'source_grant_id'));
        self::assertSame(['2', '89999999999999999999999999999999999999'], array_column($parts, 'quantity'));
        self::assertNull($this->grant($parts[1]['grant_id'])->expires_at);
        self::assertSame('1', $this->ledger->remaining(self::SPACE, $donor, $at)['available']);
        self::assertSame('90000000000000000000000000000000000001', $this->ledger->remaining(self::SPACE, $recipient, $at)['available']);
    }

    public function test_void_and_replacement_leave_held_used_and_history_intact(): void
    {
        $meter = $this->meter();
        $pool = $this->pool('one', $meter);
        $otherPool = $this->pool('two', $meter);
        $start = self::at('2026-11-01T00:00:00Z');
        $void = self::at('2026-11-15T00:00:00Z');
        $expiry = self::at('2026-12-01T00:00:00Z');
        $first = $this->issue('original', $pool, '100', $start, $expiry);
        self::assertSame($first, $this->issue('original', $pool, '100', $start, $expiry, operation: 'delivery-2', revision: 'v2'));
        $this->db->table('trf_pool_balances')->where('pool_id', $pool)->update(['held' => '25', 'used' => '15']);
        $this->db->table('trf_grants')->where('id', $first)->update(['held' => '25', 'used' => '15']);
        self::assertSame('grant_not_due', $this->expire($pool, $first, $void)->resultBody['reason']);
        $voidArgs = [$pool, $void, 'approved withdrawal', $this->evidence];
        $auth = $this->proof(GrantLedger::VOID_GRANT, strtoupper($first), 'cancel', GrantLedger::voidInput(...$voidArgs));
        self::assertSame($first, $this->ledger->voidGrant($auth, ...$voidArgs)->resultRef);
        self::assertTrue($this->ledger->voidGrant($auth, ...$voidArgs)->replayed);
        $closed = $this->grant($first);
        self::assertSame(['25', '15', '60'], [$closed->held, $closed->used, $closed->expired]);
        $balance = $this->db->table('trf_pool_balances')->where('pool_id', $pool)->first();
        self::assertSame(['25', '15', '60'], [$balance->held, $balance->used, $balance->expired]);
        self::assertSame('60', $this->ledger->remaining(self::SPACE, $pool, $void->modify('-1 second'))['available']);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, $void)['available']);
        self::assertSame(1, $this->db->table('trf_movements')->where('grant_id', $first)->where('kind', 'grant_void')->count());

        $replacement = $this->issue('original', $pool, '40', $void, $expiry, $first, 'A1', 'replacement');
        self::assertSame($replacement, $this->issue('separate-delivery', $pool, '40', $void, $expiry, $first, 'A1', 'replacement-retry'));
        self::assertNotSame($first, $replacement);
        self::assertSame(1, $this->db->table('trf_grants')->where('replaced_grant_id', $first)->count());
        $crossPool = $this->issueReceipt('original', $otherPool, '40', $void, $expiry, $first, 'A1', 'wrong-pool');
        self::assertSame('replacement_grant_pool_mismatch', $crossPool->resultBody['reason']);

        $row = (array) $this->grant($replacement);
        $row['id'] = (string) Str::uuid();
        $row['occurrence_key'] = 'invalid';
        $this->expectSqlState('23505', fn () => $this->db->table('trf_grants')->insert($row));
        $this->expectSqlState('23503', fn () => $this->db->table('trf_grants')->insert(array_replace($row, ['pool_id' => $otherPool, 'amendment_ref' => 'A2'])));
        $this->expectSqlState('23514', fn () => $this->db->table('trf_grants')->insert(array_replace($row, ['amendment_ref' => null])));
        $this->expectSqlState('23503', fn () => $this->db->table('trf_grants')->insert(array_replace($row, ['space_id' => self::OTHER_SPACE])));

        $this->expectException(InvalidArgumentException::class);
        $this->issueReceipt('invalid', $pool, '40', $void, $expiry, $first, null, 'partial-replacement');
    }

    public function test_shared_bucket_keeps_one_window_and_reduced_cap_keeps_existing_commitments(): void
    {
        $meter = $this->meter();
        $this->pool('first-school', $meter);
        $this->pool('second-school', $meter);
        $now = self::at('now');
        $month = $this->calendar->period($now);
        $first = new Ref('commerce', 'overage-basis', 'first-school');
        $second = new Ref('commerce', 'overage-basis', 'second-school');
        $firstConsent = $this->consent('consent-one', $first, $meter, '100', $month['start']);
        $secondConsent = $this->consent('consent-two', $second, $meter, '100', $month['start']);
        self::assertSame($firstConsent->resultRef, $this->funding->resolveConsent(self::SPACE, $first, $meter, $now)->id);
        self::assertSame($secondConsent->resultRef, $this->funding->resolveConsent(self::SPACE, $second, $meter, $now)->id);
        $firstWindow = $this->funding->openConsentWindows(self::SPACE, $firstConsent->resultRef, [$now])[$month['key']];
        $secondWindow = $this->funding->openConsentWindows(self::SPACE, $secondConsent->resultRef, [$now])[$month['key']];
        self::assertSame($firstWindow['id'], $secondWindow['id']);
        $this->db->table('trf_consent_windows')->where('id', $firstWindow['id'])->update(['held' => '25', 'used' => '55']);

        $reduced = $this->consent('consent-one', $first, $meter, '50', $now, 1);
        $updated = $this->funding->openConsentWindows(self::SPACE, $reduced->resultRef, [$now])[$month['key']];
        $shared = $this->funding->openConsentWindows(self::SPACE, $secondConsent->resultRef, [$now])[$month['key']];
        self::assertSame($updated, $shared);
        self::assertSame(['50', '25', '55', '0'], [$updated['limit'], $updated['held'], $updated['used'], $updated['available']]);
        self::assertSame('80', $this->db->table('trf_consent_windows')->where('id', $firstWindow['id'])->value('cap_minor'));
        self::assertSame($firstWindow['id'], $updated['id']);
        self::assertSame(1, $this->db->table('trf_consent_windows')->count());
        self::assertSame($firstConsent->resultRef, $this->funding->resolveConsent(self::SPACE, $first, $meter, $now, $firstConsent->policyEpoch)->id);

        $this->consent('ambiguous', $first, $meter, '100', $now);
        self::assertNull($this->funding->resolveConsent(self::SPACE, $first, $meter, $now));
        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('consent_ambiguous');
        $this->funding->openConsentWindows(self::SPACE, $reduced->resultRef, [$now]);
    }

    public function test_annual_funding_issues_at_most_one_grant_per_month_across_agreement_revisions(): void
    {
        $pool = $this->pool('annual-funding', $this->meter());
        $schedule = new Ref('commerce', 'schedule', 'school-year');
        $term = GrantSchedule::occurrences($schedule, self::at('2026-01-01'), self::at('2027-01-01'), $this->calendar);
        foreach ($term as $index => $month) {
            $revision = $index >= 6 ? 'v2' : 'v1';
            $amount = $index >= 6 ? '120' : '100';
            $args = [$month['occurrence_key'], $this->school, $revision, $amount, $month['starts_at'], $month['expires_at'], $this->evidence, $schedule];
            $input = GrantLedger::issueInput(...$args);
            $proof = $this->proof(GrantLedger::ISSUE_GRANT, $pool, "month-$index", $input);
            $receipt = $this->ledger->issueGrant($proof, ...$args);
            self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
            $retry = $this->proof(GrantLedger::ISSUE_GRANT, $pool, "retry-month-$index", $input);
            self::assertSame($receipt->resultRef, $this->ledger->issueGrant($retry, ...$args)->resultRef);
        }
        $rows = $this->db->table('trf_grants')->where('pool_id', $pool)->orderBy('starts_at')->get();
        self::assertCount(12, $rows);
        self::assertSame(['v1', 'v2'], [$rows[5]->agreement_revision, $rows[6]->agreement_revision]);
        self::assertSame(['100', '120'], [$rows[5]->initial_minor, $rows[6]->initial_minor]);
        self::assertEquals(self::at('2026-07-01'), self::at($rows[5]->expires_at));
        self::assertEquals(self::at('2026-07-01'), self::at($rows[6]->starts_at));
    }

    public function test_pool_modes_and_proof_digest_are_enforced(): void
    {
        $unlimited = $this->pool('unlimited', $this->meter(), PoolMode::Unlimited);
        $seats = $this->pool('seats', $this->meter(MeterAggregation::SeatOccupancy), PoolMode::Seats, '50');
        $now = self::at('now');
        self::assertSame(PoolMode::Unlimited, $this->ledger->remaining(self::SPACE, $unlimited, $now)['mode']);
        self::assertNull($this->ledger->remaining(self::SPACE, $unlimited, $now)['available']);
        self::assertSame(PoolMode::Seats, $this->ledger->remaining(self::SPACE, $seats, $now)['mode']);
        self::assertSame('50', $this->ledger->remaining(self::SPACE, $seats, $now)['available']);
        self::assertSame('50', $this->db->table('trf_movements')->where('kind', 'seat_capacity')->value('delta_granted'));
        $proof = $this->proof(GrantLedger::ISSUE_GRANT, $unlimited, 'signed', GrantLedger::issueInput('one', $this->school, '1', '1', $now, null, $this->evidence));

        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('invalid_admin_proof');
        $this->ledger->issueGrant($proof, 'one', $this->school, '1', '2', $now, null, $this->evidence);
    }

    public function test_remaining_reuses_a_read_only_snapshot_on_the_direct_central_connection(): void
    {
        $pool = $this->pool('snapshot', $this->meter());
        $at = self::at('2026-11-15T00:00:00Z');
        $this->issue('first', $pool, '10', $at);
        $direct = CentralConnection::database(direct: true);
        self::assertNotSame($this->db->getPdo(), $direct->getPdo());
        $direct->transaction(function () use ($direct, $pool, $at): void {
            $direct->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');
            self::assertSame('10', $this->ledger->remaining(self::SPACE, $pool, $at)['available']);
            $this->issue('concurrent', $pool, '10', $at);
            self::assertSame('10', $this->ledger->remaining(self::SPACE, $pool, $at)['available']);
        });
        self::assertSame('20', $this->ledger->remaining(self::SPACE, $pool, $at)['available']);
    }

    public function test_a_future_void_keeps_the_grant_eligible_until_the_cutoff(): void
    {
        $pool = $this->pool('scheduled-revocation', $this->meter());
        $start = self::at('-1 day');
        $cutoff = self::at('+1 day');
        $grant = $this->issue('permanent', $pool, '20', $start);
        $args = [$pool, $cutoff, 'scheduled withdrawal', $this->evidence];
        $proof = $this->proof(GrantLedger::VOID_GRANT, $grant, 'schedule-void', GrantLedger::voidInput(...$args));
        self::assertSame(CommandResultCode::Succeeded, $this->ledger->voidGrant($proof, ...$args)->resultCode);
        self::assertSame('20', $this->ledger->remaining(self::SPACE, $pool, $cutoff->modify('-1 microsecond'))['available']);
        self::assertSame('0', $this->ledger->remaining(self::SPACE, $pool, $cutoff)['available']);
        self::assertSame('0', $this->grant($grant)->expired);
        self::assertSame(CommandResultCode::Succeeded, $this->expire($pool, $grant, $cutoff)->resultCode);
        self::assertSame('20', $this->grant($grant)->expired);
        self::assertSame('grant_void', $this->db->table('trf_movements')->where('grant_id', $grant)->where('kind', '<>', 'grant_issue')->value('kind'));
    }

    private function meter(MeterAggregation $aggregation = MeterAggregation::Additive): string
    {
        $definition = new class($aggregation) implements MeterDefinition
        {
            public function __construct(private MeterAggregation $aggregation) {}

            public function id(): string
            {
                return 'example.meter';
            }

            public function version(): string
            {
                return '1';
            }

            public function describe(): array
            {
                return ['unit' => 'unit', 'scale' => 0, 'aggregation' => $this->aggregation, 'dimension_schema' => []];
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
        $key = $aggregation->value;
        $receipt = $this->funding->registerMeter(
            $this->proof(ConfigureFunding::REGISTER_METER, $key, $key, ConfigureFunding::meterInput('1', $definition)), '1', $definition,
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function pool(string $key, string $meter, PoolMode $mode = PoolMode::FiniteGrants, ?string $capacity = null): string
    {
        $args = [$this->school, $meter, $mode, $this->calendar, $capacity];
        $receipt = $this->funding->registerPool($this->proof(ConfigureFunding::REGISTER_POOL, $key, $key, ConfigureFunding::poolInput(...$args)), ...$args);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt->resultRef;
    }

    private function bind(
        string $key, Ref $scope, Ref $basis, string $meter, string $pool, DateTimeImmutable $from, string $limit, int $revision = 0,
        ?string $sublimitKey = null,
    ): CommandReceipt {
        $args = [self::ASSIGNMENT, $basis, 'direct', $scope, $meter, $pool, $from, null, $sublimitKey ?? $key, $limit, $this->calendar];
        $proof = $this->proof(ConfigureFunding::BIND_POOL, $key, "$key-$revision", ConfigureFunding::bindingInput(...$args), $revision);

        return $this->funding->bindPool($proof, $revision, ...$args);
    }

    private function consent(string $key, Ref $basis, string $meter, string $cap, DateTimeImmutable $from, int $revision = 0): CommandReceipt
    {
        $payer = new Ref('commerce', 'payer', 'central');
        $args = ['shared-bucket', $basis, $payer, $payer, new Ref('commerce', 'agreement', 'shared'), '1',
            new Ref('commerce', 'component', 'overage'), $meter, 'unit', $cap, $this->calendar,
            'postpaid', $this->evidence, str_repeat('a', 64), $from];
        $proof = $this->proof(ConfigureFunding::SET_CONSENT, $key, "$key-$revision", ConfigureFunding::consentInput(...$args), $revision);
        $receipt = $this->funding->setConsent($proof, $revision, ...$args);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode, json_encode($receipt->resultBody));

        return $receipt;
    }

    private function issue(
        string $occurrence, string $pool, string $quantity, DateTimeImmutable $start, ?DateTimeImmutable $end = null,
        ?string $replaced = null, ?string $amendment = null, ?string $operation = null, string $revision = '1',
    ): string {
        $receipt = $this->issueReceipt($occurrence, $pool, $quantity, $start, $end, $replaced, $amendment, $operation, $revision);
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode, json_encode($receipt->resultBody));

        return $receipt->resultRef;
    }

    private function issueReceipt(
        string $occurrence, string $pool, string $quantity, DateTimeImmutable $start, ?DateTimeImmutable $end,
        ?string $replaced, ?string $amendment, ?string $operation, string $revision = '1',
    ): CommandReceipt {
        $args = [$occurrence, $this->school, $revision, $quantity, $start, $end, $this->evidence, null, 0, $replaced, $amendment];
        $proof = $this->proof(GrantLedger::ISSUE_GRANT, $pool, $operation ?? $occurrence, GrantLedger::issueInput(...$args));

        return $this->ledger->issueGrant($proof, ...$args);
    }

    private function expire(string $pool, string $grant, DateTimeImmutable $at): CommandReceipt
    {
        $proof = $this->proof(GrantLedger::EXPIRE_GRANT, $grant, $grant.$at->format(DATE_ATOM), GrantLedger::expiryInput($pool, $at));

        return $this->ledger->expireGrant($proof, $pool, $at);
    }

    private function transfer(string $key, string $donor, string $recipient, string $amount, DateTimeImmutable $at): CommandReceipt
    {
        $args = [$recipient, $this->school, $amount, $at];
        $proof = $this->proof(GrantLedger::TRANSFER_GRANT, $donor, $key, GrantLedger::transferInput(...$args));

        return $this->ledger->transferGrant($proof, ...$args);
    }

    private function proof(string $action, string $resource, string $key, array $input, int $revision = 0): AdminProof
    {
        $actor = new Ref('commerce', 'operator', 'funding-admin');
        $digest = AdminProof::digest($actor, $this->source, self::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $this->source, self::SPACE, $action, $resource, $key, $digest, self::at('+1 hour'));
    }

    private function decision(Ref $scope, Ref $basis, ?int $known = null): CoverageDecision
    {
        return new CoverageDecision(
            DecisionOutcome::Allow, DecisionReason::Allowed, assignmentId: self::ASSIGNMENT,
            policyEpoch: $known, coverageSelector: 'direct', scopeRef: $scope, includedFunding: $basis,
        );
    }

    private function amounts(string $pool, DateTimeImmutable $at, string $binding): array
    {
        $remaining = $this->ledger->remaining(self::SPACE, $pool, $at, $binding);

        return [$remaining['eligible'], $remaining['available'], $remaining['monthly_limit']];
    }

    private function grant(string $id): \stdClass
    {
        return $this->db->table('trf_grants')->where('id', $id)->first();
    }

    private function expectSqlState(string $expected, callable $statement): void
    {
        try {
            $statement();
            self::fail("Expected PostgreSQL state $expected.");
        } catch (QueryException $exception) {
            self::assertSame($expected, (string) $exception->getCode(), $exception->getMessage());
        } catch (\PDOException $exception) {
            self::assertSame($expected, (string) $exception->getCode(), $exception->getMessage());
        }
    }

    private static function at(string $date): DateTimeImmutable
    {
        return new DateTimeImmutable($date, new \DateTimeZone('UTC'));
    }
}
