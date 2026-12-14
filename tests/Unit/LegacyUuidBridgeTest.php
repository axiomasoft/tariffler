<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Paritone\LegacyUuidBridge;

final class LegacyUuidBridgeTest extends TestCase
{
    /** @return array<string, array{string, string, string}> */
    public static function literalVectors(): array
    {
        return [
            'tenant zero uuid' => ['tenant', '00000000-0000-0000-0000-000000000000', 'ten_00000000000000000000000000'],
            'reservation max uuid' => ['reservation', 'ffffffff-ffff-ffff-ffff-ffffffffffff', 'ail_7ZZZZZZZZZZZZZZZZZZZZZZZZZ'],
            'seat allocation unit uuid' => ['seat_allocation', '00000000-0000-0000-0000-000000000001', 'lse_00000000000000000000000001'],
            'consent base32 carry uuid' => ['consent', '00000000-0000-0000-0000-000000000020', 'cns_00000000000000000000000010'],
            'payer mixed bits uuid' => ['payer', '018f0000-0000-7000-8000-00000000001f', 'pyr_01HW000000E00800000000000Z'],
        ];
    }

    #[DataProvider('literalVectors')]
    public function test_bijective_literal_uuid_and_prefixed_ulid_conversion(string $entity, string $uuid, string $expectedUlid): void
    {
        self::assertSame($expectedUlid, LegacyUuidBridge::toPrefixedUlid($entity, $uuid));
        self::assertSame($uuid, LegacyUuidBridge::toLegacyUuid($entity, $expectedUlid));
    }

    public function test_tenant_uses_ten_prefix_never_acc(): void
    {
        self::assertSame('ten_', LegacyUuidBridge::ENTITY_PREFIXES['tenant']);
        self::assertNotContains('acc_', LegacyUuidBridge::ENTITY_PREFIXES);
    }

    public function test_rejects_mismatched_prefix_overflow_and_ambiguous_crockford(): void
    {
        foreach ([
            ['tenant', 'acc_00000000000000000000000000'],
            ['reservation', 'ail_80000000000000000000000000'],
            ['reservation', 'ail_0000000000000000000000000I'],
            ['unknown_entity', 'ten_00000000000000000000000000'],
        ] as [$entity, $bad]) {
            try {
                LegacyUuidBridge::toLegacyUuid($entity, $bad);
                self::fail("Expected InvalidArgumentException for $entity / $bad");
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
