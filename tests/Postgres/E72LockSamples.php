<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use Illuminate\Database\PostgresConnection;

final class E72LockSamples
{
    private int $polls = 0;

    private array $waits = [];

    public function observe(PostgresConnection $db, array $backendPids): void
    {
        $this->polls++;
        $pids = implode(', ', array_fill(0, count($backendPids), '?'));
        $rows = $db->select(<<<SQL
            SELECT locks.pid, locks.locktype, locks.waitstart::text AS started_at, activity.query,
                EXTRACT(EPOCH FROM (pg_catalog.clock_timestamp() - locks.waitstart)) * 1000 AS elapsed_ms
            FROM pg_catalog.pg_locks AS locks
            JOIN pg_catalog.pg_stat_activity AS activity ON activity.pid = locks.pid
            WHERE locks.pid IN ($pids) AND NOT locks.granted AND locks.waitstart IS NOT NULL
            SQL, $backendPids, false);
        $poolTable = '"'.$db->getTablePrefix().'trf_pool_balances"';
        foreach ($rows as $row) {
            $key = "$row->pid:$row->started_at:$row->locktype";
            $this->waits[$key] = [
                'elapsed_ms' => max($this->waits[$key]['elapsed_ms'] ?? 0.0, (float) $row->elapsed_ms),
                'pool_balance_statement' => str_contains($row->query, $poolTable),
            ];
        }
    }

    public function report(): array
    {
        $pool = array_filter($this->waits, static fn (array $wait): bool => $wait['pool_balance_statement']);

        return [
            'polls' => $this->polls, 'all_writer_locks' => self::waitSummary($this->waits), 'pool_balance_statements' => self::waitSummary($pool),
        ];
    }

    private static function waitSummary(array $waits): array
    {
        $values = array_column($waits, 'elapsed_ms');

        return ['observed_episodes' => count($values), 'total_lower_bound_ms' => round(array_sum($values), 3), 'lower_bound_ms' => self::percentiles($values)];
    }

    public static function percentiles(array $values): array
    {
        sort($values, SORT_NUMERIC);
        $count = count($values);
        $percentiles = [];
        foreach ([50, 95, 99] as $rank) {
            $percentiles["p$rank"] = $count === 0 ? null : round($values[(int) ceil($rank * $count / 100) - 1], 3);
        }

        return $percentiles;
    }
}
