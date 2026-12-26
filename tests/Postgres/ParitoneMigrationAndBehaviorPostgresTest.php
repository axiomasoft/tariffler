<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use DateTimeImmutable;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Paritone\Core\Jcs;
use Paritone\Migration\Plan;
use PDO;
use PDOException;
use Symfony\Component\Process\Process;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Paritone\LegacyUuidBridge;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Paritone\QuotaBehaviorEngine;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture;
use Tariffler\Tests\Consumer\QuotaSandbox;

require_once dirname(__DIR__).'/Consumer/QuotaSandbox.php';
require_once dirname(__DIR__).'/Consumer/QuotaFixture.php';

final class ParitoneMigrationAndBehaviorPostgresTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class, SponsorshipServiceProvider::class];
    }

    public function test_pg19_migrations_match_byte_for_byte_and_enforce_usage_split_trigger(): void
    {
        $root = dirname(__DIR__, 2);
        [$host, $port] = [(string) getenv('DB_HOST'), (string) getenv('DB_PORT')];
        $migUser = getenv('PARITONE_MIGRATOR_USER') ?: 'ax_migrator';
        $migPass = getenv('PARITONE_MIGRATOR_PASSWORD') !== false ? (string) getenv('PARITONE_MIGRATOR_PASSWORD') : (string) getenv('DB_PASSWORD');
        self::assertMatchesRegularExpression('/^[a-z_][a-z0-9_]*$/D', $migUser);
        $admin = new PDO("pgsql:host=$host;port=$port;dbname=".getenv('DB_DATABASE'), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertGreaterThanOrEqual(190000, (int) $admin->query("SELECT current_setting('server_version_num')::int")->fetchColumn());

        [$manifestPath, $sqlDir] = ["$root/migrations/manifest.json", "$root/migrations/pg19"];
        $manifestJson = (string) file_get_contents($manifestPath);
        $steps = self::validateAndLoadManifest($manifestJson, $sqlDir);
        $stepCount = count($steps);

        $s = bin2hex(random_bytes(4));
        $dbStandalone = "trf_paritone_sql_$s";
        $admin->exec("CREATE DATABASE $dbStandalone OWNER \"$migUser\"");
        try {
            $standaloneDsn = "pgsql:host=$host;port=$port;dbname=$dbStandalone;user=$migUser;password=$migPass";
            $pdo = new PDO($standaloneDsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $pdo->beginTransaction();
            foreach ($steps as $step) {
                $pdo->exec(str_replace('__SCHEMA__', 'public', $step['sql']));
            }
            $pdo->commit();
            self::assertSame(41, (int) $pdo->query("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relname LIKE 'trf_%'")->fetchColumn());
            self::assertSame(8, (int) $pdo->query("SELECT count(*) FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid WHERE c.relname LIKE 'trf_%' AND k.contype = 'x'")->fetchColumn());
            self::assertSame('{"type": "t", "namespace": "ns", "external_id": "1"}', (string) $pdo->query("SELECT trf_ref_key('{\"namespace\":\"ns\",\"type\":\"t\",\"external_id\":\"1\"}'::jsonb)")->fetchColumn());
            self::assertStringContainsString('pending_reconciliation', (string) $pdo->query("SELECT string_agg(pg_get_constraintdef(oid), ' ') FROM pg_constraint WHERE conrelid = 'trf_reservations'::regclass AND contype = 'c'")->fetchColumn());
            self::assertUsageSplitTrigger($pdo);
            self::assertLaravelSchemaParity($pdo);
            $pdo = null;
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS $dbStandalone WITH (FORCE)");
        }

        if (! self::hasSiblingParitoneAndSdk()) {
            return;
        }

        $paritone = self::paritoneDir();
        require_once "$paritone/migrate-php/src/Plan.php";
        [$dbPhp, $dbRust] = ["trf_paritone_php_$s", "trf_paritone_rust_$s"];
        $admin->exec("CREATE DATABASE $dbPhp OWNER \"$migUser\"");
        $admin->exec("CREATE DATABASE $dbRust OWNER \"$migUser\"");
        try {
            $plan = Plan::load($manifestJson, $sqlDir);
            $phpDsn = "pgsql:host=$host;port=$port;dbname=$dbPhp;user=$migUser;password=$migPass";
            self::assertSame([$stepCount, 0], [$plan->apply($phpDsn, "$paritone/sql"), $plan->apply($phpDsn, "$paritone/sql")]);
            $phpPdo = new PDO($phpDsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $fpPhp = (string) $phpPdo->query("SELECT ax_schema_fingerprint('public', ARRAY['trf_'])")->fetchColumn();
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fpPhp);
            $rustUrl = sprintf('postgres://%s:%s@%s:%s/%s', rawurlencode($migUser), rawurlencode($migPass), $host, $port, $dbRust);
            $rustRes = json_decode($this->runRust(['migrate', $manifestPath, $sqlDir, $rustUrl]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([$stepCount, $fpPhp], [$rustRes['applied'], $rustRes['fingerprint']]);
            self::assertGreaterThanOrEqual(190000, $rustRes['server_version_num']);
            self::assertUsageSplitTrigger($phpPdo);
            $phpPdo = null;
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS $dbPhp WITH (FORCE)");
            $admin->exec("DROP DATABASE IF EXISTS $dbRust WITH (FORCE)");
        }
    }

    public function test_behavior_vectors_uuid_bridge_and_production_dispatch_expiry_parity(): void
    {
        $root = dirname(__DIR__, 2);
        $hasSibling = self::hasSiblingParitoneAndSdk();
        if ($hasSibling) {
            require_once self::paritoneDir().'/php/core/src/Jcs.php';
        }
        foreach (['reserve', 'replay_idempotent', 'expire', 'plan_switch'] as $name) {
            $path = "$root/spec/v1/behavior/$name.json";
            $sc = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $golden = CanonicalJson::encode(['state' => $sc['expectedNormalizedState'], 'results' => $sc['expectedResults'], 'events' => $sc['expectedEvents'], 'errors' => $sc['expectedErrorCodes']]);
            $php = CanonicalJson::encode(QuotaBehaviorEngine::run($sc));
            self::assertSame($golden, $php, "PHP/golden mismatch on $name");
            if ($hasSibling) {
                $goldenJcs = Jcs::canonical(json_encode(['state' => $sc['expectedNormalizedState'], 'results' => $sc['expectedResults'], 'events' => $sc['expectedEvents'], 'errors' => $sc['expectedErrorCodes']], JSON_THROW_ON_ERROR));
                $phpJcs = Jcs::canonical(json_encode(QuotaBehaviorEngine::run($sc), JSON_THROW_ON_ERROR));
                $rust = $this->runRust(['behavior', $path]);
                self::assertSame([$golden, $php, $goldenJcs, $goldenJcs, hash('sha256', $phpJcs)], [$goldenJcs, $phpJcs, $phpJcs, $rust, hash('sha256', $rust)], "3-way mismatch on $name");
            }
        }
        $mid = json_decode((string) file_get_contents("$root/spec/v1/behavior/expire.json"), true, flags: JSON_THROW_ON_ERROR);
        $mid['commands'] = array_slice($mid['commands'], 0, 4);
        $mRes = QuotaBehaviorEngine::run($mid)['state']['reservations'];
        self::assertSame(['expired', 'dispatching', '2026-12-01T00:01:00Z'], [$mRes['exp-1']['state'], $mRes['exp-2']['state'], $mRes['exp-2']['lease_until']]);

        $bad = '018f000000007000800000000000001f';
        foreach ([
            ['tenant', '00000000-0000-0000-0000-000000000000', 'ten_00000000000000000000000000'],
            ['reservation', 'ffffffff-ffff-ffff-ffff-ffffffffffff', 'ail_7ZZZZZZZZZZZZZZZZZZZZZZZZZ'],
            ['payer', '018f0000-0000-7000-8000-00000000001f', 'pyr_01HW000000E00800000000000Z'],
        ] as [$entity, $uuid, $ulid]) {
            self::assertSame($ulid, LegacyUuidBridge::toPrefixedUlid($entity, $uuid));
            if ($hasSibling) {
                self::assertSame(['ulid' => $ulid, 'uuid' => $uuid], json_decode($this->runRust(['bridge', $entity, $uuid]), true, flags: JSON_THROW_ON_ERROR));
            }
        }
        if ($hasSibling) {
            self::assertNotSame(0, (new Process(['bash', "$root/scripts/paritone-rust-runner.sh", 'bridge', 'payer', $bad], $root, timeout: 120))->run());
        }
        $this->assertProductionDispatchLeaseParity();
        $this->expectException(InvalidArgumentException::class);
        LegacyUuidBridge::toPrefixedUlid('payer', $bad);
    }

    private function assertProductionDispatchLeaseParity(): void
    {
        $sandbox = new QuotaSandbox;
        $sandbox->open();
        try {
            $f = new QuotaFixture($this->app, $sandbox, new DateTimeImmutable('2026-12-01T00:00:00Z'));
            [$school, $basis, $pool] = [$f->query('B')->beneficiary, Fixture::ref('basis', 'paritone-expire'), $f->pool('expire-pool')];
            $f->bind('B', $f->assign('expire-plan', $school, basis: $basis, payer: $school), $basis, 'direct', $pool, '500');
            QuotaFixture::result($f->grant($pool, 'grant-exp', ['exp-dec', $school, 'v1', '500', $f->start, $f->start->modify('+1 month'), Fixture::ref('evidence', 'exp')]));
            $f->window('december', $f->start, $f->start->modify('+1 month'), $basis);
            [$h1, $h2] = [$f->reserve('B', 'exp-1', '100'), $f->reserve('B', 'exp-2', '150')];
            $disp = $f->dispatch('B', 'exp-2', $h2);
            $lease = static fn (string $id): string => (new DateTimeImmutable((string) $f->db->table('trf_reservations')->where('id', $id)->value('lease_until')))->format('c');
            self::assertSame(['2026-12-01T00:00:30+00:00', '2026-12-01T00:01:00+00:00'], [$lease($h1->reservationId), $lease($h2->reservationId)]);
            $svc = $this->app->make(DispatchReservation::class);
            $f->advance('+31 seconds');
            self::assertSame(CommandResultCode::Succeeded, $svc->escalateExpiredDispatch($f->space, $h1->reservationId, $h1->stateVersion, $h1->fence, ReservationState::Held)->command->resultCode);
            $early = $svc->escalateExpiredDispatch($f->space, $disp->reservationId, $disp->stateVersion, $disp->fence, ReservationState::Dispatching);
            self::assertSame([CommandResultCode::Rejected, 'lease_not_due', 'dispatching'], [$early->command->resultCode, $early->reason, $f->db->table('trf_reservations')->where('id', $h2->reservationId)->value('state')]);
            $f->advance('+30 seconds');
            $late = $svc->escalateExpiredDispatch($f->space, $disp->reservationId, $disp->stateVersion, $disp->fence, ReservationState::Dispatching);
            self::assertSame([CommandResultCode::Succeeded, 'pending_reconciliation'], [$late->command->resultCode, $f->db->table('trf_reservations')->where('id', $h2->reservationId)->value('state')]);
        } finally {
            $sandbox->close();
        }
    }

    private static function assertLaravelSchemaParity(PDO $paritonePdo): void
    {
        $sandbox = new QuotaSandbox;
        $sandbox->open(freezeClock: false);
        try {
            $laravel = $sandbox->connection();
            $schema = $sandbox->schema();
            $prefix = $laravel->getTablePrefix();
            $fetch = static function (PDO $pdo, string $nsp, string $pfx): array {
                $stmt = $pdo->prepare(<<<'SQL'
                    SELECT substr(c.relname, length(:pfx) + 1) AS table_name,
                           a.attname AS column_name,
                           format_type(a.atttypid, a.atttypmod) AS column_type,
                           a.attnotnull AS not_null
                    FROM pg_class c
                    JOIN pg_namespace n ON n.oid = c.relnamespace
                    JOIN pg_attribute a ON a.attrelid = c.oid
                    WHERE n.nspname = :nsp
                      AND c.relkind = 'r'
                      AND starts_with(c.relname, :pfx || 'trf_')
                      AND a.attnum > 0
                      AND NOT a.attisdropped
                    ORDER BY 1, 2
                    SQL);
                $stmt->execute(['nsp' => $nsp, 'pfx' => $pfx]);

                return $stmt->fetchAll(PDO::FETCH_ASSOC);
            };
            $expected = $fetch($paritonePdo, 'public', '');
            $actual = $fetch($laravel->getPdo(), $schema, $prefix);
            self::assertSame($expected, $actual, 'Laravel migrations and Paritone SQL schemas diverged.');
        } finally {
            $sandbox->close();
        }
    }

    private static function assertUsageSplitTrigger(PDO $pdo): void
    {
        [$u, $d] = [static fn (int $n): string => sprintf('00000000-0000-4000-8000-%012d', $n), str_repeat('a', 64)];
        $pdo->exec("INSERT INTO trf_spaces (id,seller_namespace,seller_type,seller_external_id,environment,namespace,space_key) VALUES ('{$u(1)}','ns','t','s','test','ns','k')");
        $pdo->exec("INSERT INTO trf_meters VALUES ('{$u(1)}','{$u(2)}','tok','v1','unit',0,'additive','{}','h','v1','$d')");
        $pdo->exec("INSERT INTO trf_pools VALUES ('{$u(1)}','{$u(3)}','p','{}','{$u(2)}','finite_grants','{}','v1','{}')");
        $pdo->exec("INSERT INTO trf_pool_balances (space_id,pool_id,meter_id,mode,granted) VALUES ('{$u(1)}','{$u(3)}','{$u(2)}','finite_grants',100)");
        $pdo->exec("INSERT INTO trf_decision_snapshots VALUES ('{$u(1)}','{$u(4)}',1,'2026-12-01T00:00:00Z',1,'b','p','{}','$d')");
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO trf_usage_revisions (space_id,id,source_ref,fact_id,revision,snapshot_id,meter_id,unit,quantity,physical_breakdown,started_at,ended_at,evidence_ref,digest,result_body) VALUES ('{$u(1)}','{$u(5)}','{}','f1',1,'{$u(4)}','{$u(2)}','unit',40,'{}','2026-12-01T00:00:00Z','2026-12-01T00:00:01Z','{}','$d','{}')");
        $pdo->exec("INSERT INTO trf_usage_allocations (space_id,id,usage_revision_id,slice_key,kind,quantity,pool_id,basis_ref) VALUES ('{$u(1)}','{$u(6)}','{$u(5)}','s1','included',40,'{$u(3)}','{}')");
        $pdo->commit();
        $pdo->beginTransaction();
        $pdo->exec("INSERT INTO trf_usage_revisions (space_id,id,source_ref,fact_id,revision,snapshot_id,meter_id,unit,quantity,physical_breakdown,started_at,ended_at,evidence_ref,digest,result_body) VALUES ('{$u(1)}','{$u(7)}','{}','f2',1,'{$u(4)}','{$u(2)}','unit',40,'{}','2026-12-01T00:00:00Z','2026-12-01T00:00:01Z','{}','$d','{}')");
        $pdo->exec("INSERT INTO trf_usage_allocations (space_id,id,usage_revision_id,slice_key,kind,quantity,pool_id,basis_ref) VALUES ('{$u(1)}','{$u(8)}','{$u(7)}','s1','included',39,'{$u(3)}','{}')");
        try {
            $pdo->commit();
            self::fail('Unbalanced allocation must fail with SQLSTATE 23514.');
        } catch (PDOException $e) {
            self::assertSame('23514', $e->getCode());
        }
    }

    private static function paritoneDir(): string
    {
        return getenv('PARITONE_DIR') ?: (getenv('AIFINA_PROJECTS_ROOT') ?: getenv('HOME').'/projects').'/packages/paritone';
    }

    private static function erpSdkDir(): string
    {
        return getenv('ERP_SDK_DIR') ?: (getenv('AIFINA_PROJECTS_ROOT') ?: getenv('HOME').'/projects').'/packages/erp-sdk';
    }

    private static function hasSiblingParitoneAndSdk(): bool
    {
        $paritone = self::paritoneDir();

        return is_file("$paritone/migrate-php/src/Plan.php")
            && is_file("$paritone/php/core/src/Jcs.php")
            && is_file("$paritone/sql/ax_schema_fingerprint.sql")
            && is_dir(self::erpSdkDir().'/crates/axioma-core');
    }

    /** @return list<array{version: int, file: string, sha256: string, sql: string}> */
    private static function validateAndLoadManifest(string $json, string $sqlDir): array
    {
        $manifest = json_decode($json, true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($manifest);
        self::assertCount(9, $manifest);
        self::assertSame('paritone-migrations.v1', $manifest['format'] ?? null);
        self::assertSame('pg19', $manifest['dialect'] ?? null);
        self::assertSame(['trf_'], $manifest['owned_prefixes'] ?? null);
        $entries = $manifest['migrations'] ?? null;
        self::assertIsArray($entries);
        self::assertNotEmpty($entries);
        $steps = [];
        $lastVersion = 0;
        foreach ($entries as $entry) {
            self::assertIsArray($entry);
            $version = $entry['version'] ?? null;
            $file = $entry['file'] ?? null;
            $sha256 = $entry['sha256'] ?? null;
            self::assertIsInt($version);
            self::assertGreaterThan($lastVersion, $version);
            self::assertIsString($file);
            self::assertIsString($sha256);
            $sql = file_get_contents("$sqlDir/$file");
            self::assertIsString($sql);
            self::assertSame($sha256, hash('sha256', $sql), "SHA-256 mismatch for $file");
            $steps[] = ['version' => $version, 'file' => $file, 'sha256' => $sha256, 'sql' => $sql];
            $lastVersion = $version;
        }

        return $steps;
    }

    /** @param list<string> $args */
    private function runRust(array $args): string
    {
        return trim((new Process(['bash', dirname(__DIR__, 2).'/scripts/paritone-rust-runner.sh', ...$args], dirname(__DIR__, 2), timeout: 120))->mustRun()->getOutput());
    }
}
