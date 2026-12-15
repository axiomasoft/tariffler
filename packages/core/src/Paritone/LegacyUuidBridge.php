<?php

declare(strict_types=1);

namespace Tariffler\Core\Paritone;

use InvalidArgumentException;

/** Deterministic 128-bit bijection between Tariffler legacy UUIDs and Paritone PrefixedUlids. */
final class LegacyUuidBridge
{
    private const string CROCKFORD = '0123456789ABCDEFGHJKMNPQRSTVWXYZ';

    /** @var array<string, string> */
    public const array ENTITY_PREFIXES = [
        'assignment_revision' => 'trf_rev_',
        'tenant' => 'ten_', 'reservation' => 'ail_', 'seat_allocation' => 'lse_', 'consent' => 'cns_',
        'payer' => 'pyr_', 'organization' => 'org_', 'user' => 'usr_', 'instance' => 'inst_',
    ];

    public static function toPrefixedUlid(string $entity, string $uuid): string
    {
        $prefix = self::ENTITY_PREFIXES[$entity] ?? throw new InvalidArgumentException("Unknown bridge entity: $entity");
        $norm = strtolower(trim($uuid));
        if (preg_match('/^[0-9a-f]{8}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{4}-[0-9a-f]{12}$/D', $norm) !== 1) {
            throw new InvalidArgumentException("Invalid canonical UUID: $uuid");
        }
        $bytes = (string) hex2bin(str_replace('-', '', $norm));
        for ($bits = '', $i = 0; $i < 16; $i++) {
            $bits .= str_pad(decbin(ord($bytes[$i])), 8, '0', STR_PAD_LEFT);
        }
        $ulid = self::CROCKFORD[(int) bindec(substr($bits, 0, 3))];
        for ($pos = 3; $pos < 128; $pos += 5) {
            $ulid .= self::CROCKFORD[(int) bindec(substr($bits, $pos, 5))];
        }

        return $prefix.$ulid;
    }

    public static function toLegacyUuid(string $entity, string $prefixedUlid): string
    {
        $prefix = self::ENTITY_PREFIXES[$entity] ?? throw new InvalidArgumentException("Unknown bridge entity: $entity");
        if (! str_starts_with($prefixedUlid, $prefix)) {
            throw new InvalidArgumentException("Expected prefix $prefix for entity $entity.");
        }
        $body = substr($prefixedUlid, strlen($prefix));
        if (preg_match('/^[0-7][0-9A-HJKMNP-TV-Z]{25}$/D', $body) !== 1) {
            throw new InvalidArgumentException("Invalid PrefixedUlid body: $prefixedUlid");
        }
        $bits = str_pad(decbin((int) strpos(self::CROCKFORD, $body[0])), 3, '0', STR_PAD_LEFT);
        for ($i = 1; $i < 26; $i++) {
            $bits .= str_pad(decbin((int) strpos(self::CROCKFORD, $body[$i])), 5, '0', STR_PAD_LEFT);
        }
        for ($hex = '', $pos = 0; $pos < 128; $pos += 8) {
            $hex .= sprintf('%02x', bindec(substr($bits, $pos, 8)));
        }

        return sprintf('%s-%s-%s-%s-%s', substr($hex, 0, 8), substr($hex, 8, 4), substr($hex, 12, 4), substr($hex, 16, 4), substr($hex, 20, 12));
    }
}
