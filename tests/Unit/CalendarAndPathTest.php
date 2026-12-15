<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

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
        self::assertSame('Y2026-M04D01', $fy['key']);
        self::assertSame('UTC', $fy['start']->getTimezone()->getName());
        self::assertSame('2026-04-01T04:00:00+00:00', $fy['start']->format(DATE_ATOM));
        self::assertSame('2027-04-01T04:00:00+00:00', $fy['end']->format(DATE_ATOM));

        $restored = QuotaStore::calendar($ref->key(), 'v2', CanonicalJson::encode($annual->rules()));
        self::assertSame(CalendarCadence::Annual, $restored->cadence);
        self::assertSame(4, $restored->anchorMonth);
        self::assertEquals($fy, $restored->period(new DateTimeImmutable('2027-02-10T00:00:00Z')));
    }

    public function test_daily_weekly_and_academic_period_keys_and_local_boundaries(): void
    {
        $ref = new Ref('calendar', 'zone', 'local');
        $daily = new FundingCalendar($ref, 'v1', 'Europe/Berlin', cadence: CalendarCadence::Daily);
        foreach (['2024-03-31' => 23, '2024-10-27' => 25, '2024-02-29' => 24] as $day => $hours) {
            $p = $daily->period(new DateTimeImmutable($day.'T12:00:00Z'));
            self::assertSame($day, $p['key']);
            self::assertSame($hours * 3600, $p['end']->getTimestamp() - $p['start']->getTimestamp());
        }
        $date = new DateTimeImmutable('2024-09-01T12:00:00Z');
        foreach ([1 => '2024-W35-D1', 7 => '2024-W35-D7'] as $start => $expected) {
            $weekly = new FundingCalendar($ref, 'v1', 'Europe/Moscow', cadence: CalendarCadence::Weekly, weekStart: $start);
            $restored = QuotaStore::calendar($ref->key(), 'v1', CanonicalJson::encode($weekly->rules()));
            self::assertSame($expected, $restored->period($date)['key']);
            self::assertEquals($weekly->period($date), $restored->period($date));
        }
        $academic = new FundingCalendar($ref, 'v1', 'Europe/Moscow', cadence: CalendarCadence::AcademicYear);
        self::assertSame('AY2024-2025', $academic->period($date)['key']);
        self::assertSame('AY2023-2024', $academic->period(new DateTimeImmutable('2024-08-31T20:59:59Z'))['key']);
        $leap = new FundingCalendar($ref, 'v1', 'UTC', 29, cadence: CalendarCadence::Annual, anchorMonth: 2);
        $february = $leap->period(new DateTimeImmutable('2024-02-29T00:00:00Z'));
        self::assertSame('2024-02-29', $february['start']->format('Y-m-d'));
        self::assertSame('2025-02-28', $february['end']->format('Y-m-d'));
        $legacy = $leap->rules();
        unset($legacy['annual_key_version']);
        self::assertSame('2024-02-12m', QuotaStore::calendar($ref->key(), 'v1', CanonicalJson::encode($legacy))->period($february['start'])['key']);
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
