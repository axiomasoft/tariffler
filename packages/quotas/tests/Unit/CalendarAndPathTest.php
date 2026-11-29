<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoveragePath;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\CalendarCadence;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Storage\QuotaStore;

final class CalendarAndPathTest extends TestCase
{
    public function test_quarterly_and_annual_calendars_produce_utc_explicit_boundaries_and_roundtrip(): void
    {
        $ref = new Ref('commerce', 'calendar', 'utc-fiscal');

        $quarterly = new FundingCalendar($ref, 'v1', 'UTC', 1, '00:00:00', CalendarCadence::Quarterly);
        $q2 = $quarterly->period(new DateTimeImmutable('2026-05-15T12:30:00+04:00'));
        self::assertSame('2026-Q2', $q2['key']);
        self::assertSame('UTC', $q2['start']->getTimezone()->getName());
        self::assertSame('UTC', $q2['end']->getTimezone()->getName());
        self::assertSame('2026-04-01T00:00:00+00:00', $q2['start']->format(DATE_ATOM));
        self::assertSame('2026-07-01T00:00:00+00:00', $q2['end']->format(DATE_ATOM));

        $annual = new FundingCalendar($ref, 'v2', 'America/New_York', 1, '00:00:00', CalendarCadence::Annual, anchorMonth: 4);
        $fy = $annual->period(new DateTimeImmutable('2027-02-10T00:00:00Z'));
        self::assertSame('2026-04-12m', $fy['key']);
        self::assertSame('UTC', $fy['start']->getTimezone()->getName());
        self::assertSame('2026-04-01T04:00:00+00:00', $fy['start']->format(DATE_ATOM));
        self::assertSame('2027-04-01T04:00:00+00:00', $fy['end']->format(DATE_ATOM));

        $restored = QuotaStore::calendar($ref->key(), 'v2', CanonicalJson::encode($annual->rules()));
        self::assertSame(CalendarCadence::Annual, $restored->cadence);
        self::assertSame(4, $restored->anchorMonth);
        self::assertEquals($fy, $restored->period(new DateTimeImmutable('2027-02-10T00:00:00Z')));
    }

    public function test_coverage_path_ltree_ancestors_and_capacity_mode(): void
    {
        self::assertSame(['org', 'org.dept_1', 'org.dept_1.team_a'], CoveragePath::ancestors('org.dept_1.team_a'));
        self::assertTrue(CoveragePath::matches('org.dept_1', 'org.dept_1.team_a'));
        self::assertFalse(CoveragePath::matches('org.dept_1', 'org.dept_10'));
        self::assertSame('capacity', PoolMode::Capacity->value);

        $this->expectException(InvalidArgumentException::class);
        CoveragePath::validate('org..bad');
    }
}
