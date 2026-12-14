<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use PDO;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use Tariffler\Core\Paritone\LegacyUuidBridge;
use Tariffler\Quotas\Paritone\QuotaBehaviorEngine;

final class ParitoneMigrationAndBehaviorPostgresTest extends TestCase
{
    public function test_pg19_migrations_match_byte_for_byte_between_php_and_rust_runners(): void
    {
        [$root, $paritone] = [dirname(__DIR__, 2), self::paritoneDir()];
        require_once "$paritone/migrate-php/src/Plan.php";

        [$host, $port] = [(string) getenv('DB_HOST'), (string) getenv('DB_PORT')];
        $admin = new PDO("pgsql:host=$host;port=$port;dbname=".getenv('DB_DATABASE'), (string) getenv('DB_USERNAME'), (string) getenv('DB_PASSWORD'), [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        self::assertGreaterThanOrEqual(190000, (int) $admin->query("SELECT current_setting('server_version_num')::int")->fetchColumn());
        $admin->exec("DO \$\$ BEGIN IF NOT EXISTS (SELECT 1 FROM pg_roles WHERE rolname = 'ax_migrator') THEN CREATE ROLE ax_migrator LOGIN SUPERUSER PASSWORD 'tariffler_ci'; END IF; END \$\$");

        $s = bin2hex(random_bytes(4));
        [$dbPhp, $dbRust] = ["trf_paritone_php_$s", "trf_paritone_rust_$s"];
        $admin->exec("CREATE DATABASE $dbPhp OWNER ax_migrator");
        $admin->exec("CREATE DATABASE $dbRust OWNER ax_migrator");
        try {
            $manifest = "$root/migrations/manifest.json";
            $sqlDir = "$root/migrations/pg19";
            $plan = \Paritone\Migration\Plan::load((string) file_get_contents($manifest), $sqlDir);
            $phpDsn = "pgsql:host=$host;port=$port;dbname=$dbPhp;user=ax_migrator;password=tariffler_ci";
            self::assertSame(4, $plan->apply($phpDsn, "$paritone/sql"));
            self::assertSame(0, $plan->apply($phpDsn, "$paritone/sql"));

            $phpPdo = new PDO($phpDsn, null, null, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
            $fpPhp = (string) $phpPdo->query("SELECT ax_schema_fingerprint('public', ARRAY['trf_'])")->fetchColumn();
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $fpPhp);

            $rustRes = json_decode($this->runRust(['migrate', $manifest, $sqlDir, "postgres://ax_migrator:tariffler_ci@$host:$port/$dbRust"]), true, flags: JSON_THROW_ON_ERROR);
            self::assertSame([4, $fpPhp], [$rustRes['applied'], $rustRes['fingerprint']]);
            self::assertGreaterThanOrEqual(190000, $rustRes['server_version_num']);
            self::assertSame(40, (int) $phpPdo->query("SELECT count(*) FROM pg_class c JOIN pg_namespace n ON n.oid = c.relnamespace WHERE n.nspname = 'public' AND c.relkind = 'r' AND c.relname LIKE 'trf_%'")->fetchColumn());
            self::assertSame(8, (int) $phpPdo->query("SELECT count(*) FROM pg_constraint k JOIN pg_class c ON c.oid = k.conrelid WHERE c.relname LIKE 'trf_%' AND k.contype = 'x'")->fetchColumn());
            self::assertSame('{"type": "t", "namespace": "ns", "external_id": "1"}', (string) $phpPdo->query("SELECT trf_ref_key('{\"namespace\":\"ns\",\"type\":\"t\",\"external_id\":\"1\"}'::jsonb)")->fetchColumn());
            self::assertStringContainsString('pending_reconciliation', (string) $phpPdo->query("SELECT string_agg(pg_get_constraintdef(oid), ' ') FROM pg_constraint WHERE conrelid = 'trf_reservations'::regclass AND contype = 'c'")->fetchColumn());
            $phpPdo = null;
        } finally {
            $admin->exec("DROP DATABASE IF EXISTS $dbPhp WITH (FORCE)");
            $admin->exec("DROP DATABASE IF EXISTS $dbRust WITH (FORCE)");
        }
    }

    public function test_behavior_vectors_and_uuid_bridge_match_three_way_php_golden_rust(): void
    {
        [$root, $paritone] = [dirname(__DIR__, 2), self::paritoneDir()];
        require_once "$paritone/php/core/src/Jcs.php";

        foreach (['reserve', 'replay_idempotent', 'expire', 'plan_switch'] as $name) {
            $path = "$root/spec/v1/behavior/$name.json";
            $sc = json_decode((string) file_get_contents($path), true, flags: JSON_THROW_ON_ERROR);
            $golden = \Paritone\Core\Jcs::canonical(json_encode(['state' => $sc['expectedNormalizedState'], 'results' => $sc['expectedResults'], 'events' => $sc['expectedEvents'], 'errors' => $sc['expectedErrorCodes']], JSON_THROW_ON_ERROR));
            $php = \Paritone\Core\Jcs::canonical(json_encode(QuotaBehaviorEngine::run($sc), JSON_THROW_ON_ERROR));
            $rust = $this->runRust(['behavior', $path]);
            self::assertSame($golden, $php, "PHP vs Golden mismatch on $name");
            self::assertSame($golden, $rust, "Rust vs Golden mismatch on $name");
            self::assertSame(hash('sha256', $php), hash('sha256', $rust), "SHA-256 mismatch on $name");
        }

        foreach ([
            ['tenant', '00000000-0000-0000-0000-000000000000', 'ten_00000000000000000000000000'],
            ['reservation', 'ffffffff-ffff-ffff-ffff-ffffffffffff', 'ail_7ZZZZZZZZZZZZZZZZZZZZZZZZZ'],
            ['payer', '018f0000-0000-7000-8000-00000000001f', 'pyr_01HW000000E00800000000000Z'],
        ] as [$entity, $uuid, $ulid]) {
            self::assertSame($ulid, LegacyUuidBridge::toPrefixedUlid($entity, $uuid));
            self::assertSame(['ulid' => $ulid, 'uuid' => $uuid], json_decode($this->runRust(['bridge', $entity, $uuid]), true, flags: JSON_THROW_ON_ERROR));
        }
    }

    private static function paritoneDir(): string
    {
        return getenv('PARITONE_DIR') ?: (getenv('AIFINA_PROJECTS_ROOT') ?: getenv('HOME').'/projects').'/packages/paritone';
    }

    /** @param list<string> $args */
    private function runRust(array $args): string
    {
        $root = dirname(__DIR__, 2);

        return trim((new Process(['bash', "$root/scripts/paritone-rust-runner.sh", ...$args], $root, timeout: 120))->mustRun()->getOutput());
    }
}
