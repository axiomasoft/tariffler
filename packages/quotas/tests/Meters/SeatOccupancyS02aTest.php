<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Meters\SeatOccupancy;

final class SeatOccupancyS02aTest extends TestCase
{
    private const string SPACE = '50200000-0000-4000-8000-000000000001';

    private const string OTHER_SPACE = '50200000-0000-4000-8000-000000000099';

    private const string POOL = '50200000-0000-4000-8000-000000000010';

    private const string OTHER_POOL = '50200000-0000-4000-8000-000000000090';

    public function test_y2_deduplicates_duplicate_binding_and_multiple_tabs_for_two_seat_profile(): void
    {
        $at = new DateTimeImmutable('2026-04-15T12:00:00Z');
        $active = [
            'id' => 'seat-1',
            'space_id' => self::SPACE,
            'pool_id' => self::POOL,
            'member_ref' => 'org:user:alice',
            'session_id' => 'sess-alice-1',
            'tab_id' => 'tab-1',
            'acquired_at' => '2026-04-15T10:00:00Z',
            'released_at' => null,
            'expires_at' => '2026-04-15T14:00:00Z',
        ];
        $allocations = [
            // Active binding delivered twice.
            $active,
            $active,
            // Two additional tabs belonging to the exact same session.
            [
                'id' => 'seat-1-tab-2',
                'space_id' => self::SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:alice',
                'session_id' => 'sess-alice-1',
                'tab_id' => 'tab-2',
                'acquired_at' => '2026-04-15T10:05:00Z',
            ],
            [
                'id' => 'seat-1-tab-3',
                'space_id' => self::SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:alice',
                'session_id' => 'sess-alice-1',
                'tab_id' => 'tab-3',
                'acquired_at' => '2026-04-15T10:06:00Z',
            ],
            // One expired binding (expires_at == $at is expired).
            [
                'id' => 'seat-expired',
                'space_id' => self::SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:bob',
                'session_id' => 'sess-bob-expired',
                'acquired_at' => '2026-04-15T08:00:00Z',
                'expires_at' => '2026-04-15T12:00:00Z',
            ],
            // One released binding.
            [
                'id' => 'seat-released',
                'space_id' => self::SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:carol',
                'session_id' => 'sess-carol-rel',
                'acquired_at' => '2026-04-15T08:00:00Z',
                'released_at' => '2026-04-15T11:59:59Z',
            ],
            // One foreign pool binding.
            [
                'id' => 'seat-foreign-pool',
                'space_id' => self::SPACE,
                'pool_id' => self::OTHER_POOL,
                'member_ref' => 'org:user:dave',
                'session_id' => 'sess-dave',
                'acquired_at' => '2026-04-15T10:00:00Z',
            ],
            // One foreign space binding.
            [
                'id' => 'seat-foreign-space',
                'space_id' => self::OTHER_SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:eve',
                'session_id' => 'sess-eve',
                'acquired_at' => '2026-04-15T10:00:00Z',
            ],
            // One future (not yet active) binding.
            [
                'id' => 'seat-future',
                'space_id' => self::SPACE,
                'pool_id' => self::POOL,
                'member_ref' => 'org:user:frank',
                'session_id' => 'sess-frank',
                'acquired_at' => '2026-04-15T12:00:01Z',
            ],
        ];

        $result = SeatOccupancy::countPure(2, $allocations, $at, self::POOL, 'session', self::SPACE);

        self::assertSame('known', $result['status']);
        self::assertSame('session', $result['unit']);
        self::assertSame(2, $result['limit']);
        self::assertSame(1, $result['occupied']);
        self::assertSame(1, $result['available']);
        self::assertFalse($result['over_limit']);
        self::assertSame(['seat-1'], $result['active_seat_ids']);
        self::assertSame(['session:sess-alice-1'], $result['active_units']);
        self::assertSame([
            'duplicate' => 3,
            'expired' => 2,
            'foreign' => 2,
            'inactive' => 1,
        ], $result['ignored']);

        // Reversed input order produces identical deterministic winner.
        $reversed = SeatOccupancy::countPure(2, array_reverse($allocations), $at, self::POOL, 'session', self::SPACE);
        self::assertSame($result, $reversed);
    }

    public function test_missing_source_returns_unknown_instead_of_guessing_zero(): void
    {
        $at = new DateTimeImmutable('2026-04-15T12:00:00Z');
        $missing = SeatOccupancy::countPure(2, null, $at, self::POOL, 'member', self::SPACE);

        self::assertSame('source_unavailable', $missing['status']);
        self::assertNull($missing['occupied']);
        self::assertNull($missing['available']);
        self::assertNull($missing['over_limit']);
        self::assertSame([], $missing['active_seat_ids']);
        self::assertSame([], $missing['active_units']);

        // Distinct from an empty verified source ([] => 0 occupied, 2 available).
        $empty = SeatOccupancy::countPure(2, [], $at, self::POOL, 'member', self::SPACE);
        self::assertSame('known', $empty['status']);
        self::assertSame(0, $empty['occupied']);
        self::assertSame(2, $empty['available']);
        self::assertFalse($empty['over_limit']);
    }

    public function test_device_unit_and_over_limit_detection(): void
    {
        $at = new DateTimeImmutable('2026-04-15T12:00:00Z');
        $rows = [
            ['id' => 'd1-a', 'space_id' => self::SPACE, 'pool_id' => self::POOL, 'device_id' => 'pos-1', 'acquired_at' => '2026-04-15T09:00:00Z'],
            ['id' => 'd1-b', 'space_id' => self::SPACE, 'pool_id' => self::POOL, 'device_id' => 'pos-1', 'acquired_at' => '2026-04-15T09:30:00Z'],
            ['id' => 'd2', 'space_id' => self::SPACE, 'pool_id' => self::POOL, 'device_id' => 'pos-2', 'acquired_at' => '2026-04-15T09:10:00Z'],
        ];

        $result = SeatOccupancy::countPure(1, $rows, $at, self::POOL, 'device', self::SPACE);
        self::assertSame('known', $result['status']);
        self::assertSame(2, $result['occupied']);
        self::assertSame(0, $result['available']);
        self::assertTrue($result['over_limit']);
        self::assertSame(['d1-a', 'd2'], $result['active_seat_ids']);
        self::assertSame(1, $result['ignored']['duplicate']);
    }

    public function test_rejects_invalid_unit_negative_limit_and_missing_required_fields(): void
    {
        $at = new DateTimeImmutable('2026-04-15T12:00:00Z');

        $this->expectException(InvalidArgumentException::class);
        SeatOccupancy::countPure(2, [], $at, self::POOL, 'browser_tab', self::SPACE);
    }

    public function test_rejects_negative_limit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SeatOccupancy::countPure(-1, [], new DateTimeImmutable('2026-04-15T12:00:00Z'), self::POOL);
    }

    public function test_rejects_missing_unit_identifier_for_session_unit(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SeatOccupancy::countPure(2, [
            ['id' => 's1', 'space_id' => self::SPACE, 'pool_id' => self::POOL, 'member_ref' => 'org:user:alice'],
        ], new DateTimeImmutable('2026-04-15T12:00:00Z'), self::POOL, 'session', self::SPACE);
    }

    public function test_rejects_missing_space_id_when_scoped(): void
    {
        $this->expectException(InvalidArgumentException::class);
        SeatOccupancy::countPure(2, [
            ['id' => 's1', 'pool_id' => self::POOL, 'member_ref' => 'org:user:alice'],
        ], new DateTimeImmutable('2026-04-15T12:00:00Z'), self::POOL, 'member', self::SPACE);
    }
}
