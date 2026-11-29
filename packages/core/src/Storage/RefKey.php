<?php

declare(strict_types=1);

namespace Tariffler\Core\Storage;

use Illuminate\Database\Query\Builder;
use Tariffler\Core\Data\Ref;

/** @internal Compare normalized references with both current and pre-normalization catalog rows. */
final class RefKey
{
    /** @param 'assignment_key'|'context_key'|'operation_key'|'override_key'|'seller_external_id' $column */
    public static function whereId(Builder $query, string $column, string $id): Builder
    {
        if (! Ref::isUuid($id)) {
            return $query->where($column, $id);
        }

        return $query->whereRaw("lower($column) = ?", [$id]);
    }

    public static function whereContext(Builder $query, ?string $context, bool $includeFallback = false): Builder
    {
        $key = Ref::normalizeId($context) ?? '';
        if (! $includeFallback || $key === '') {
            return self::whereId($query, 'context_key', $key);
        }

        return $query->where(static function (Builder $match) use ($key): void {
            self::whereId($match, 'context_key', $key)->orWhere('context_key', '');
        });
    }

    /** @param 'source_key'|'subject_key'|'target_key' $column */
    public static function where(Builder $query, string $column, Ref $ref, bool $legacy = true): Builder
    {
        $canonical = "$column = (?::jsonb)::text";
        if (! $legacy || ! Ref::isUuid($ref->externalId)) {
            return $query->whereRaw($canonical, [$ref->key()]);
        }

        return $query->where(static function (Builder $match) use ($column, $ref, $canonical): void {
            $match->whereRaw($canonical, [$ref->key()])
                ->orWhereRaw(<<<SQL
                    $column::jsonb->>'namespace' = ? AND $column::jsonb->>'type' = ?
                        AND lower($column::jsonb->>'external_id') = ?
                    SQL, [$ref->namespace, $ref->type, $ref->externalId]);
        });
    }
}
