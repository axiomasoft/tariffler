<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;
use Tariffler\Tests\Consumer\QuotaScenarios;

require_once dirname(__DIR__, 4).'/tests/Consumer/QuotaSandbox.php';
require_once dirname(__DIR__, 4).'/tests/Consumer/QuotaFixture.php';
require_once dirname(__DIR__, 4).'/tests/Consumer/QuotaScenarios.php';

final class QuotaReplayPostgresTest extends TestCase
{
    private QuotaSandbox $sandbox;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class, SponsorshipServiceProvider::class];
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
            $this->sandbox->close();
        } finally {
            parent::tearDown();
        }
    }

    public function test_shared_and_tranche_use_one_writer_from_two_tenant_databases(): void
    {
        $db = $this->sandbox->connection();
        $default = Config::get('database.default');
        $created = [];
        try {
            foreach (['A', 'B'] as $school) {
                $name = 'quota_tenant_'.bin2hex(random_bytes(8));
                $db->statement("CREATE DATABASE $name");
                $created[$school] = $name;
                Config::set("database.connections.$name", array_replace(Config::array('database.connections.pgsql'), [
                    'database' => $name, 'search_path' => 'public', 'prefix' => '',
                ]));
            }
            $seen = [];
            $tenant = function (string $school) use ($created, &$seen): void {
                $name = $created[$school];
                Config::set('database.default', $name);
                $seen[$school] = DB::connection()->scalar('SELECT current_database()');
                self::assertSame($name, $seen[$school]);
                self::assertFalse(DB::connection()->getSchemaBuilder()->hasTable('trf_movements'));
                self::assertFalse(DB::connection()->getSchemaBuilder()->hasTable('e35_trf_movements'));
            };
            $scenarios = new QuotaScenarios($this->app, $this->sandbox, true, $tenant);
            $shared = $scenarios->shared();
            $tranche = $scenarios->tranche();
            self::assertSame($created, $seen);
            self::assertSame([], $shared['projection_snapshot']['differences']);
            self::assertSame(1, $shared['B_initial_export']['count']);
            self::assertSame(['ministry' => '0', 'B' => '200'], $tranche['used']);
        } finally {
            Config::set('database.default', $default);
            foreach ($created as $name) {
                DB::purge($name);
                $db->statement("DROP DATABASE $name");
            }
        }
    }

    public function test_snapshot_detects_committed_drift_only_at_the_next_position_and_postgres_rejects_foreign_grant(): void
    {
        $f = new QuotaFixture($this->app, $this->sandbox);
        $space = $f->space;
        $school = $f->query('B')->beneficiary;
        $basis = Fixture::ref('basis', 'B');
        $assignment = $f->assign('self-pay', $school, basis: $basis, payer: $school);
        $pool = $f->pool('local');
        $f->bind('B', $assignment, $basis, 'direct', $pool, '100');
        $end = $f->start->modify('+1 month');
        $args = ['initial', $school, 'v1', '100', $f->start, $end, Fixture::ref('evidence', 'issue')];
        $grant = QuotaFixture::result($f->grant($pool, 'grant-local', $args));
        $f->window('november', $f->start, $f->start->modify('+1 month'), $basis);
        $decision = $this->app->make(DecideAccess::class)->decide($f->query('B'));
        self::assertSame(FundingMode::SelfPay, $decision->fundingMode);
        $hold = $f->reserve('B', 'hold', '10');
        QuotaFixture::result($hold->command);
        $f->authority->revoke($f->query('B'));
        $revoked = $f->dispatch('B', 'hold', $hold);
        self::assertSame(DecisionReason::AuthorityRevoked->value, $revoked->reason);
        self::assertFalse($revoked->dispatchAuthorized);
        self::assertSame('held', $f->db->table('trf_reservations')->where('id', $hold->reservationId)->value('state'));

        $verify = $this->app->make(VerifyProjections::class);
        $balance = $f->db->table('trf_pool_balances')->where('space_id', $space)->where('pool_id', $pool);
        $this->app->make(QuotaStore::class)->snapshot(function ($reader) use ($verify, $space, $balance, $f): void {
            self::assertNotSame($f->db->scalar('SELECT pg_backend_pid()'), $reader->scalar('SELECT pg_backend_pid()', [], false));
            self::assertSame([], $verify->verify($space));
            self::assertSame(1, (clone $balance)->update(['held' => '9']));
            self::assertSame([], $verify->verify($space));
        });
        self::assertSame([[
            'table' => 'trf_pool_balances', 'id' => $pool, 'column' => 'held', 'expected' => '10', 'actual' => '9',
        ]], $verify->verify($space));
        (clone $balance)->update(['held' => '10']);
        self::assertSame([], $verify->verify($space));

        $foreign = new QuotaFixture($this->app, $this->sandbox);
        $foreignPool = $foreign->pool('foreign');
        $foreignGrant = QuotaFixture::result($foreign->grant($foreignPool, 'grant-foreign', $args));
        self::assertSame($foreign->space, $foreign->db->table('trf_grants')->where('id', $foreignGrant)->value('space_id'));
        $part = (array) $f->db->table('trf_reservation_parts')->where('reservation_id', $hold->reservationId)->sole();
        $part['id'] = (string) Str::uuid();
        $part['ordinal']++;
        $part['grant_id'] = $foreignGrant;
        $movements = $f->db->table('trf_movements')->where('space_id', $space);
        $before = (clone $movements)->count();
        try {
            $f->db->table('trf_reservation_parts')->insert($part);
            self::fail('A reservation part accepted a grant from another space.');
        } catch (QueryException $error) {
            self::assertSame('23503', $error->errorInfo[0]);
            self::assertStringContainsString('(space_id, pool_id, grant_id)', $error->getMessage());
        }
        self::assertSame($before, $movements->count());
        self::assertSame([], $verify->verify($space));

        $ledger = $this->app->make(GrantLedger::class);
        $expire = function (string $operation) use ($ledger, $f, $pool, $grant) {
            $now = $f->clock->now();
            $proof = $f->proof(GrantLedger::EXPIRE_GRANT, $grant, $operation, GrantLedger::expiryInput($pool, $now));

            return $ledger->expireGrant($proof, $pool, $now);
        };
        self::assertSame(CommandResultCode::Rejected, $expire('early-expiry')->resultCode);
        $f->advance('+15 minutes');
        self::assertSame($grant, QuotaFixture::result($expire('month-expiry')));
        $lot = $f->db->table('trf_grants')->where('space_id', $space)->where('id', $grant)->sole();
        self::assertSame(['10', '90'], [$lot->held, $lot->expired]);
        self::assertSame([], $verify->verify($space));
    }

    public function test_source_windows_annual_issuance_and_replacements(): void
    {
        $scenarios = new QuotaScenarios($this->app, $this->sandbox, true);
        $direct = $scenarios->direct();
        self::assertSame('B', $direct['scope']);
        $windows = $direct['source_window']['manifests'];
        self::assertSame(['1', '0'], [$windows['covered']['payload']['input_count'], $windows['empty']['payload']['input_count']]);
        self::assertSame($windows['mixed'][0]['digest'], $windows['mixed'][1]['payload']['prior_digest']);
        self::assertSame(12, $scenarios->annual()['occurrences']);
        self::assertSame(['100', '0', '50'], $scenarios->replacements()['original_lot_spent']);
    }
}
