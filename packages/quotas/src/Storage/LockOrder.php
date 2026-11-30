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
 *   1. Space, authority, stream window and fact/advisory fences
 *   2. Existing reservations
 *   3. Pools and pool balances
 *   4. Grants
 *   5. Bindings and leaf binding windows
 *   6. Ancestor sublimits (binding windows shared by multiple leaves)
 *   7. Consent windows
 *   8. Outbox sequences
 *
 * @internal
 */
final class LockOrder
{
    public const int LEVEL_SPACE = 1;

    public const int LEVEL_AUTHORITY_HEAD = 1;

    public const int LEVEL_STREAM_WINDOW = 1;

    public const int LEVEL_RESERVATION = 2;

    public const int LEVEL_POOL_BALANCE = 3;

    public const int LEVEL_GRANT = 4;

    public const int LEVEL_BINDING_WINDOW = 5;

    public const int LEVEL_ANCESTOR_SUBLIMIT = 6;

    public const int LEVEL_CONSENT_WINDOW = 7;

    public const int LEVEL_OUTBOX = 8;

    public const int LEVEL_LEDGER_OR_FREEZE = self::LEVEL_OUTBOX;

    /** @var array<int, string> */
    public const array LEVELS = [
        self::LEVEL_SPACE => 'trf_spaces',
        self::LEVEL_RESERVATION => 'trf_reservations',
        self::LEVEL_POOL_BALANCE => 'trf_pool_balances',
        self::LEVEL_GRANT => 'trf_grants',
        self::LEVEL_BINDING_WINDOW => 'trf_pool_bindings/trf_binding_windows',
        self::LEVEL_ANCESTOR_SUBLIMIT => 'trf_binding_windows (ancestor)',
        self::LEVEL_CONSENT_WINDOW => 'trf_consent_windows',
        self::LEVEL_OUTBOX => 'trf_outbox_sequences',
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

        $query = $db->table($table)
            ->useWritePdo()
            ->where('space_id', Ref::normalizeId($space))
            ->whereIn($column, $sorted);
        if ($table === 'trf_binding_windows') {
            $query->orderBy('ancestor');
        }
        /** @var list<stdClass> $rows */
        $rows = $query->orderBy($column)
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
