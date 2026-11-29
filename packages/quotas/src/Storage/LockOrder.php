<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use Illuminate\Database\PostgresConnection;
use stdClass;
use Tariffler\Core\Data\Ref;

/**
 * Canonical D6 8-level total physical lock order across Tariffler tables.
 *
 * All multi-row transactions acquire row locks in strictly ascending level and
 * primary/resource key order to prevent SQLSTATE 40P01 deadlocks:
 *   1. trf_spaces (id)
 *   2. trf_authority_heads (authority_key, stream_scope_key, head_kind, scope_key)
 *   3. trf_stream_windows (id)
 *   4. trf_reservations (id)
 *   5. trf_pool_balances (pool_id)
 *   6. trf_binding_windows (id)
 *   7. trf_grants (id)
 *   8. trf_consent_windows / trf_grant_freezes / trf_outbox_sequences (id)
 *
 * @internal
 */
final class LockOrder
{
    public const int LEVEL_SPACE = 1;

    public const int LEVEL_AUTHORITY_HEAD = 2;

    public const int LEVEL_STREAM_WINDOW = 3;

    public const int LEVEL_RESERVATION = 4;

    public const int LEVEL_POOL_BALANCE = 5;

    public const int LEVEL_BINDING_WINDOW = 6;

    public const int LEVEL_GRANT = 7;

    public const int LEVEL_LEDGER_OR_FREEZE = 8;

    /** @var array<int, string> */
    public const array LEVELS = [
        self::LEVEL_SPACE => 'trf_spaces',
        self::LEVEL_AUTHORITY_HEAD => 'trf_authority_heads',
        self::LEVEL_STREAM_WINDOW => 'trf_stream_windows',
        self::LEVEL_RESERVATION => 'trf_reservations',
        self::LEVEL_POOL_BALANCE => 'trf_pool_balances',
        self::LEVEL_BINDING_WINDOW => 'trf_binding_windows',
        self::LEVEL_GRANT => 'trf_grants',
        self::LEVEL_LEDGER_OR_FREEZE => 'trf_grant_freezes',
    ];

    /**
     * Normalize, deduplicate, and sort UUID/string identifiers deterministically before locking.
     *
     * @param  list<string>  $ids
     * @return list<string>
     */
    public static function sortIds(array $ids): array
    {
        $normalized = array_values(array_unique(array_filter(
            array_map(static fn (string $id): string => Ref::normalizeId($id), $ids),
            static fn (string $id): bool => $id !== '',
        )));
        sort($normalized, SORT_STRING);

        return $normalized;
    }

    /**
     * Lock rows in deterministic physical key order within a space.
     *
     * @param  list<string>  $ids
     * @return array<string, stdClass>
     */
    public static function lockByColumn(
        PostgresConnection $db,
        string $space,
        string $table,
        string $column,
        array $ids,
        string $mode = 'for no key update',
    ): array {
        $sorted = self::sortIds($ids);
        if ($sorted === []) {
            return [];
        }

        /** @var list<stdClass> $rows */
        $rows = $db->table($table)
            ->useWritePdo()
            ->where('space_id', Ref::normalizeId($space))
            ->whereIn($column, $sorted)
            ->orderBy($column)
            ->lock($mode)
            ->get()
            ->all();

        $keyed = [];
        foreach ($rows as $row) {
            /** @var string $key */
            $key = $row->{$column};
            $keyed[$key] = $row;
        }

        return $keyed;
    }
}
