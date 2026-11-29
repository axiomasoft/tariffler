<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Database\PostgresConnection;
use PHPUnit\Framework\Assert;
use RuntimeException;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Tests\Consumer\QuotaFixture;

require_once dirname(__DIR__).'/Consumer/QuotaSandbox.php';
require_once dirname(__DIR__).'/Consumer/QuotaFixture.php';

final class E72Support
{
    public static function postgres(PostgresConnection $db): array
    {
        return (array) $db->selectOne(<<<'SQL'
            SELECT version() AS version, current_setting('server_version_num') AS version_num,
                current_setting('max_connections') AS max_connections, current_setting('shared_buffers') AS shared_buffers,
                current_setting('fsync') AS fsync, current_setting('synchronous_commit') AS synchronous_commit,
                current_setting('deadlock_timeout') AS deadlock_timeout,
                current_setting('track_activities') AS track_activities
            SQL);
    }

    public static function projections(QuotaFixture $fixture): array
    {
        $tables = [
            'trf_pool_balances' => ['pool_id', 'granted', 'held', 'used', 'expired'],
            'trf_grants' => ['id', 'pool_id', 'initial_minor', 'starts_at', 'expires_at', 'granted', 'held', 'used', 'expired'],
            'trf_binding_windows' => ['id', 'sublimit_key', 'starts_at', 'limit_minor', 'held', 'used'],
            'trf_consent_windows' => ['id', 'payer_ref', 'starts_at', 'cap_minor', 'held', 'used'],
        ];

        return $fixture->app->make(QuotaStore::class)->snapshot(static function (PostgresConnection $db) use ($fixture, $tables): array {
            $rows = [];
            foreach ($tables as $table => $columns) {
                $rows[$table] = $db->table($table)->where('space_id', $fixture->space)->orderBy($columns[0])->useWritePdo()
                    ->get($columns)->map(static fn (object $row): array => (array) $row)->all();
                Assert::assertNotEmpty($rows[$table], $table);
            }
            Assert::assertSame([], $fixture->app->make(VerifyProjections::class)->verify($fixture->space));
            foreach (['trf_pool_balances', 'trf_grants'] as $table) {
                foreach ($rows[$table] as $row) {
                    $consumed = bcadd(bcadd($row['held'], $row['used'], 0), $row['expired'], 0);
                    Assert::assertGreaterThanOrEqual(0, bccomp($row['granted'], $consumed, 0), $row[$tables[$table][0]]);
                }
            }
            foreach (['trf_binding_windows' => 'limit_minor', 'trf_consent_windows' => 'cap_minor'] as $table => $limit) {
                foreach ($rows[$table] as $row) {
                    Assert::assertGreaterThanOrEqual(0, bccomp($row[$limit], bcadd($row['held'], $row['used'], 0), 0), $row['id']);
                }
            }

            return $rows;
        });
    }

    public static function report(string $env, array $report): void
    {
        $path = getenv($env);
        if ($path === false) {
            return;
        }
        $json = json_encode($report, JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n";
        if (file_put_contents($path, $json) !== strlen($json)) {
            throw new RuntimeException("Could not write $path");
        }
    }
}
