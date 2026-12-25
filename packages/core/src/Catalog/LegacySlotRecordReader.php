<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use InvalidArgumentException;
use JsonException;

/**
 * Pure reader that translates legacy catalog payloads before delegating to SlotRegistry.
 *
 * Missing `product_code` is accepted only for explicitly confirmed legacy origins.
 * New records, unconfirmed sources, and unknown product codes always fail closed
 * without falling back to `aifina`. Original bytes and arrays are never mutated.
 */
final readonly class LegacySlotRecordReader
{
    public const string SOURCE_LEGACY_ACCOUNTING_V1 = 'legacy_accounting_v1';

    public const string SOURCE_LEGACY_RESTO_V1 = 'legacy_resto_v1';

    public const string SOURCE_NEW_RECORD = 'new_record';

    /**
     * Confirmed legacy origins mapped to their explicit profile identity.
     *
     * @var array<string, array{product_code: string, profile_version: string}>
     */
    private const array CONFIRMED_LEGACY_SOURCES = [
        self::SOURCE_LEGACY_ACCOUNTING_V1 => [
            'product_code' => 'aifina',
            'profile_version' => 'v1',
        ],
        self::SOURCE_LEGACY_RESTO_V1 => [
            'product_code' => 'airesto',
            'profile_version' => 'v1',
        ],
    ];

    /**
     * Resolve the immutable SlotRegistry profile for a raw record without mutating it.
     *
     * @param  array<array-key, mixed>  $record
     */
    public static function resolveProfile(
        array $record,
        ?string $source = null,
        bool $isNewRecord = false,
    ): SlotRegistry {
        if (array_key_exists('product_code', $record)) {
            $productCode = $record['product_code'];
            if (! is_string($productCode) || trim($productCode) === '') {
                throw new InvalidArgumentException('Record product_code must be a non-empty string.');
            }
            $version = self::extractProfileVersion($record, SlotRegistry::DEFAULT_PROFILE_VERSION);

            return SlotRegistry::forProfile($productCode, $version);
        }

        if ($isNewRecord || $source === self::SOURCE_NEW_RECORD) {
            throw new InvalidArgumentException('New catalog record requires an explicit product_code.');
        }

        if ($source === null || ! isset(self::CONFIRMED_LEGACY_SOURCES[$source])) {
            $label = $source ?? 'null';
            throw new InvalidArgumentException("Missing product_code for unconfirmed source [$label].");
        }

        $legacy = self::CONFIRMED_LEGACY_SOURCES[$source];
        $version = self::extractProfileVersion($record, $legacy['profile_version']);

        return SlotRegistry::forProfile($legacy['product_code'], $version);
    }

    /**
     * Read and normalize a slot catalog record from decoded fields without mutating input.
     *
     * @param  array<array-key, mixed>  $record
     * @return array{
     *     profile: SlotRegistry,
     *     product_code: string,
     *     profile_version: string,
     *     normalized_slots: list<string>,
     *     used_legacy_origin: bool,
     *     source: ?string
     * }
     */
    public static function read(
        array $record,
        ?string $source = null,
        bool $isNewRecord = false,
        bool $allowDynamicExtensions = true,
    ): array {
        $profile = self::resolveProfile($record, $source, $isNewRecord);
        $slots = self::extractSlots($record);

        return [
            'profile' => $profile,
            'product_code' => $profile->productCode,
            'profile_version' => $profile->profileVersion,
            'normalized_slots' => $profile->normalize($slots, $allowDynamicExtensions),
            'used_legacy_origin' => ! array_key_exists('product_code', $record),
            'source' => $source,
        ];
    }

    /**
     * Read raw JSON bytes of a catalog record, preserving the original bytes untouched.
     *
     * @return array{
     *     profile: SlotRegistry,
     *     product_code: string,
     *     profile_version: string,
     *     normalized_slots: list<string>,
     *     used_legacy_origin: bool,
     *     source: ?string,
     *     raw_bytes: string,
     *     raw_sha256: string
     * }
     */
    public static function readJson(
        string $rawBytes,
        ?string $source = null,
        bool $isNewRecord = false,
        bool $allowDynamicExtensions = true,
    ): array {
        try {
            $decoded = json_decode($rawBytes, true, flags: JSON_THROW_ON_ERROR);
        } catch (JsonException $e) {
            throw new InvalidArgumentException("Invalid legacy catalog record JSON: {$e->getMessage()}", previous: $e);
        }

        if (! is_array($decoded) || array_is_list($decoded)) {
            throw new InvalidArgumentException('Catalog record JSON must decode to an object.');
        }

        $result = self::read($decoded, $source, $isNewRecord, $allowDynamicExtensions);

        return [
            ...$result,
            'raw_bytes' => $rawBytes,
            'raw_sha256' => hash('sha256', $rawBytes),
        ];
    }

    /**
     * @return list<string>
     */
    public static function confirmedLegacySources(): array
    {
        return array_keys(self::CONFIRMED_LEGACY_SOURCES);
    }

    /**
     * @param  array<array-key, mixed>  $record
     */
    private static function extractProfileVersion(array $record, string $defaultVersion): string
    {
        if (! array_key_exists('profile_version', $record)) {
            return $defaultVersion;
        }
        $version = $record['profile_version'];
        if (! is_string($version) || trim($version) === '') {
            throw new InvalidArgumentException('Record profile_version must be a non-empty string.');
        }

        return $version;
    }

    /**
     * @param  array<array-key, mixed>  $record
     * @return list<string>
     */
    private static function extractSlots(array $record): array
    {
        $hasActive = array_key_exists('active_slots', $record);
        $hasLegacy = array_key_exists('slots', $record);
        if ($hasActive && $hasLegacy) {
            throw new InvalidArgumentException('Catalog record must not declare both active_slots and slots.');
        }
        if (! $hasActive && ! $hasLegacy) {
            throw new InvalidArgumentException('Catalog record requires active_slots or slots.');
        }

        $rawSlots = $hasActive ? $record['active_slots'] : $record['slots'];
        if (! is_array($rawSlots) || ! array_is_list($rawSlots)) {
            throw new InvalidArgumentException('Catalog record slots must be a list of strings.');
        }

        $slots = [];
        foreach ($rawSlots as $slot) {
            if (! is_string($slot)) {
                throw new InvalidArgumentException('Catalog record slot entry must be a string.');
            }
            $slots[] = $slot;
        }

        return $slots;
    }
}
