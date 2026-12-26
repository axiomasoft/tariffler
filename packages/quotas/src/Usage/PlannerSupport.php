<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateMalformedStringException;
use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Attributes\Internal;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Funding\MinorUnits;

/**
 * Shared pure value/timestamp/movement helpers for quota planners.
 */
#[Internal]
final class PlannerSupport
{
    public static function str(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException('Expected scalar string value.');
    }

    public static function nullableStr(mixed $value): ?string
    {
        return $value === null ? null : self::str($value);
    }

    public static function nullableStamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeImmutable) {
            return CatalogStore::timestamp($value);
        }
        $raw = self::str($value);
        if ($raw === '') {
            return '';
        }
        try {
            return CatalogStore::timestamp(new DateTimeImmutable($raw));
        } catch (DateMalformedStringException) {
            return $raw;
        }
    }

    /** @return numeric-string|null */
    public static function parseQuantity(string $value): ?string
    {
        try {
            return MinorUnits::validate($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    public static function parseInstant(DateTimeImmutable|string|null $value): DateTimeImmutable|false|null
    {
        if ($value === null || $value instanceof DateTimeImmutable) {
            return $value;
        }
        if ($value === '') {
            return false;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            return false;
        }
    }

    public static function grantClosed(?string $expiresAt, ?string $voidedAt, DateTimeImmutable $at): bool
    {
        $exp = self::parseInstant($expiresAt);
        $void = self::parseInstant($voidedAt);

        return ($exp instanceof DateTimeImmutable && $exp <= $at)
            || ($void instanceof DateTimeImmutable && $void <= $at);
    }

    /**
     * Compare two multisets of canonical movement match keys.
     *
     * @param  list<string>  $plannedKeys
     * @param  list<string>  $persistedKeys
     * @return array{
     *     matched: bool,
     *     planned_count: int,
     *     persisted_count: int,
     *     missing_in_persisted: list<string>,
     *     unexpected_in_persisted: list<string>
     * }
     */
    public static function diffMatchKeys(array $plannedKeys, array $persistedKeys): array
    {
        sort($plannedKeys, SORT_STRING);
        sort($persistedKeys, SORT_STRING);

        $missing = [];
        $unexpected = [];
        $plannedCounts = array_count_values($plannedKeys);
        $persistedCounts = array_count_values($persistedKeys);
        $allKeys = array_unique([...array_keys($plannedCounts), ...array_keys($persistedCounts)]);
        sort($allKeys, SORT_STRING);
        foreach ($allKeys as $key) {
            $pCount = $plannedCounts[$key] ?? 0;
            $sCount = $persistedCounts[$key] ?? 0;
            for ($i = 0; $i < $pCount - $sCount; $i++) {
                $missing[] = $key;
            }
            for ($i = 0; $i < $sCount - $pCount; $i++) {
                $unexpected[] = $key;
            }
        }

        return [
            'matched' => $missing === [] && $unexpected === [],
            'planned_count' => count($plannedKeys),
            'persisted_count' => count($persistedKeys),
            'missing_in_persisted' => $missing,
            'unexpected_in_persisted' => $unexpected,
        ];
    }
}
