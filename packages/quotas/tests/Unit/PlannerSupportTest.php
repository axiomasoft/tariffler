<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Usage\PlannerSupport;

final class PlannerSupportTest extends TestCase
{
    public function test_str_and_nullable_str_handle_scalars_and_reject_non_scalars(): void
    {
        self::assertSame('abc', PlannerSupport::str('abc'));
        self::assertSame('42', PlannerSupport::str(42));
        self::assertSame('3.5', PlannerSupport::str(3.5));
        self::assertNull(PlannerSupport::nullableStr(null));
        self::assertSame('7', PlannerSupport::nullableStr(7));

        $this->expectException(InvalidArgumentException::class);
        PlannerSupport::str(['not-scalar']);
    }

    public function test_nullable_stamp_formats_dates_empty_and_malformed_strings(): void
    {
        self::assertNull(PlannerSupport::nullableStamp(null));
        self::assertSame('', PlannerSupport::nullableStamp(''));
        self::assertSame(
            '2026-11-15T12:00:00.000000Z',
            PlannerSupport::nullableStamp(new DateTimeImmutable('2026-11-15T15:00:00+03:00')),
        );
        self::assertSame(
            '2026-11-15T12:00:00.000000Z',
            PlannerSupport::nullableStamp('2026-11-15 15:00:00+03'),
        );
        self::assertSame('not-a-timestamp', PlannerSupport::nullableStamp('not-a-timestamp'));
    }

    public function test_parse_quantity_accepts_numeric_38_0_and_rejects_invalid(): void
    {
        $max = str_repeat('9', 38);
        self::assertSame('0', PlannerSupport::parseQuantity('0'));
        self::assertSame($max, PlannerSupport::parseQuantity($max));
        self::assertNull(PlannerSupport::parseQuantity(str_repeat('9', 39)));
        self::assertNull(PlannerSupport::parseQuantity('-1'));
        self::assertNull(PlannerSupport::parseQuantity('01'));
        self::assertNull(PlannerSupport::parseQuantity('1.5'));
    }

    public function test_parse_instant_and_grant_closed_boundary(): void
    {
        $at = new DateTimeImmutable('2026-11-15T12:00:00Z');
        self::assertNull(PlannerSupport::parseInstant(null));
        self::assertSame($at, PlannerSupport::parseInstant($at));
        self::assertFalse(PlannerSupport::parseInstant(''));
        self::assertFalse(PlannerSupport::parseInstant('invalid-date'));
        self::assertInstanceOf(DateTimeImmutable::class, PlannerSupport::parseInstant('2026-11-15T12:00:00Z'));

        self::assertFalse(PlannerSupport::grantClosed(null, null, $at));
        self::assertFalse(PlannerSupport::grantClosed('2026-11-15T12:00:01Z', null, $at));
        self::assertTrue(PlannerSupport::grantClosed('2026-11-15T12:00:00Z', null, $at));
        self::assertTrue(PlannerSupport::grantClosed(null, '2026-11-15T11:59:59Z', $at));
        self::assertFalse(PlannerSupport::grantClosed('invalid', 'invalid', $at));
    }

    public function test_diff_match_keys_handles_multisets_missing_and_unexpected(): void
    {
        $exact = PlannerSupport::diffMatchKeys(['b', 'a', 'a'], ['a', 'b', 'a']);
        self::assertTrue($exact['matched']);
        self::assertSame(3, $exact['planned_count']);
        self::assertSame(3, $exact['persisted_count']);
        self::assertSame([], $exact['missing_in_persisted']);
        self::assertSame([], $exact['unexpected_in_persisted']);

        $diff = PlannerSupport::diffMatchKeys(['a', 'a', 'b'], ['a', 'c', 'c']);
        self::assertFalse($diff['matched']);
        self::assertSame(['a', 'b'], $diff['missing_in_persisted']);
        self::assertSame(['c', 'c'], $diff['unexpected_in_persisted']);
    }
}
