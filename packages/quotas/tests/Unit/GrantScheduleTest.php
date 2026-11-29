<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\Funding\MinorUnits;

final class GrantScheduleTest extends TestCase
{
    public function test_annual_schedule_has_twelve_stable_occurrences_across_dst_and_calendar_versions(): void
    {
        $schedule = new Ref('commerce', 'schedule', 'school-year');
        $calendarRef = new Ref('commerce', 'calendar', 'new-york');
        $calendar = new FundingCalendar($calendarRef, 'v1', 'America/New_York');
        $start = new DateTimeImmutable('2026-01-01T05:00:00Z');
        $end = new DateTimeImmutable('2027-01-01T05:00:00Z');
        $occurrences = GrantSchedule::occurrences($schedule, $start, $end, $calendar);

        self::assertCount(12, $occurrences);
        self::assertCount(12, array_unique(array_column($occurrences, 'occurrence_key')));
        self::assertSame('2026-04-01T04:00:00+00:00', $occurrences[3]['starts_at']->format(DATE_ATOM));
        self::assertSame('2026-12-01T05:00:00+00:00', $occurrences[11]['starts_at']->format(DATE_ATOM));
        foreach (array_slice($occurrences, 1) as $index => $next) {
            self::assertEquals($occurrences[$index]['expires_at'], $next['starts_at']);
        }
        self::assertEquals($end, $occurrences[11]['expires_at']);

        $revision = new FundingCalendar($calendarRef, 'v2', 'America/New_York');
        $remaining = GrantSchedule::occurrences($schedule, $occurrences[3]['starts_at'], $end, $revision);
        self::assertSame(array_slice(array_column($occurrences, 'occurrence_key'), 3), array_column($remaining, 'occurrence_key'));
    }

    public function test_calendar_handles_a_skipped_hour_a_repeated_hour_and_a_short_month(): void
    {
        $ref = new Ref('commerce', 'calendar', 'west');
        $gap = new FundingCalendar($ref, 'v1', 'America/New_York', 8, '02:30:00');
        $fold = new FundingCalendar($ref, 'v2', 'America/New_York', 1, '01:30:00');
        $longMonth = new FundingCalendar($ref, 'v3', 'UTC', 31);

        self::assertSame('2026-03-08T07:30:00+00:00', $gap->period(new DateTimeImmutable('2026-03-08T07:30:00Z'))['start']->format(DATE_ATOM));
        self::assertSame('2026-11-01T05:30:00+00:00', $fold->period(new DateTimeImmutable('2026-11-01T06:00:00Z'))['start']->format(DATE_ATOM));
        self::assertSame('2026-01', $longMonth->period(new DateTimeImmutable('2026-02-27T23:59:59Z'))['key']);
        self::assertSame('2026-02-28T00:00:00+00:00', $longMonth->period(new DateTimeImmutable('2026-02-28T00:00:00Z'))['start']->format(DATE_ATOM));
        self::assertSame('2026-03-31T00:00:00+00:00', $longMonth->period(new DateTimeImmutable('2026-02-28T00:00:00Z'))['end']->format(DATE_ATOM));
    }

    #[TestWith(['00'])]
    #[TestWith(['+1'])]
    #[TestWith(['1.0'])]
    #[TestWith(['1e2'])]
    #[TestWith(['-1'])]
    #[TestWith(["1\n"])]
    #[TestWith(['100000000000000000000000000000000000000'])]
    public function test_quantity_rejects_noncanonical_or_out_of_range_amounts(string $quantity): void
    {
        $this->expectException(InvalidArgumentException::class);
        MinorUnits::validate($quantity);
    }
}
