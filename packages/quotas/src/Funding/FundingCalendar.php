<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\CalendarCadence;

/** A versioned contractual period calendar. Short months clamp the anchor to their last day. */
final readonly class FundingCalendar
{
    public const string DST_POLICY = 'shift_forward_first_occurrence';

    private DateTimeZone $zone;

    public CalendarCadence $cadence;

    public int $anchorMonth;

    public function __construct(
        public Ref $ref,
        public string $version,
        public string $timezone,
        public int $anchorDay = 1,
        public string $anchorTime = '00:00:00',
        CalendarCadence|string $cadence = CalendarCadence::Monthly,
        ?int $anchorMonth = null,
        public int $weekStart = 1,
        private bool $legacyAnnualKey = false,
    ) {
        $resolvedCadence = is_string($cadence) ? CalendarCadence::tryFrom($cadence) : $cadence;
        $this->anchorMonth = $anchorMonth ?? ($resolvedCadence === CalendarCadence::AcademicYear ? 9 : 1);
        if ($version === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || $anchorDay < 1 || $anchorDay > 31
            || $this->anchorMonth < 1 || $this->anchorMonth > 12 || $weekStart < 1 || $weekStart > 7
            || $resolvedCadence === null
            || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $anchorTime) !== 1) {
            throw new InvalidArgumentException('A funding calendar needs an IANA zone, version, cadence and valid local anchor.');
        }
        $this->cadence = $resolvedCadence;
        $this->zone = new DateTimeZone($timezone);
    }

    /** @return array{key: string, start: DateTimeImmutable, end: DateTimeImmutable} */
    public function period(DateTimeImmutable $at): array
    {
        $utc = new DateTimeZone('UTC');
        $local = $at->setTimezone($this->zone);
        $year = (int) $local->format('Y');
        $monthNum = (int) $local->format('n');

        if ($this->cadence === CalendarCadence::Daily || $this->cadence === CalendarCadence::Weekly) {
            $date = new DateTimeImmutable($local->format('Y-m-d'), $utc);
            $weekly = $this->cadence === CalendarCadence::Weekly;
            $days = $weekly ? 7 : 1;
            if ($weekly) {
                $offset = ((int) $date->format('N') - $this->weekStart + 7) % 7;
                $date = $date->modify("-$offset days");
            }
            $start = $this->localBoundary($date);
            if ($at < $start) {
                $date = $date->modify("-$days days");
                $start = $this->localBoundary($date);
            }

            return [
                'key' => $weekly ? $date->format('o-\\WW').'-D'.$this->weekStart : $date->format('Y-m-d'),
                'start' => $start,
                'end' => $this->localBoundary($date->modify("+$days days")),
            ];
        }

        if ($this->cadence === CalendarCadence::Monthly) {
            $month = new DateTimeImmutable($local->format('Y-m-01'), $utc);
            $start = $this->boundary($month);
            if ($at < $start) {
                $month = $month->modify('-1 month');
                $start = $this->boundary($month);
            }

            return [
                'key' => $month->format('Y-m'),
                'start' => $start->setTimezone($utc),
                'end' => $this->boundary($month->modify('+1 month'))->setTimezone($utc),
            ];
        }

        if ($this->cadence === CalendarCadence::Quarterly) {
            $offset = (($monthNum - $this->anchorMonth) % 3 + 3) % 3;
            $anchor = (new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $monthNum), $utc))->modify(sprintf('-%d months', $offset));
            $start = $this->boundary($anchor);
            if ($at < $start) {
                $anchor = $anchor->modify('-3 months');
                $start = $this->boundary($anchor);
            }
            $key = $this->anchorMonth === 1
                ? sprintf('%s-Q%d', $anchor->format('Y'), intdiv((int) $anchor->format('n') - 1, 3) + 1)
                : $anchor->format('Y-m').'-3m';

            return [
                'key' => $key,
                'start' => $start->setTimezone($utc),
                'end' => $this->boundary($anchor->modify('+3 months'))->setTimezone($utc),
            ];
        }

        $anchor = new DateTimeImmutable(sprintf('%04d-%02d-01', $year, $this->anchorMonth), $utc);
        $start = $this->boundary($anchor);
        if ($at < $start) {
            $anchor = $anchor->modify('-1 year');
            $start = $this->boundary($anchor);
        }
        $key = $this->cadence === CalendarCadence::AcademicYear
            ? 'AY'.$anchor->format('Y').'-'.$anchor->modify('+1 year')->format('Y')
            : sprintf('Y%s-M%02dD%02d', $anchor->format('Y'), $this->anchorMonth, $this->anchorDay);

        if ($this->cadence === CalendarCadence::Annual && $this->legacyAnnualKey) {
            $key = $this->anchorMonth === 1 ? $anchor->format('Y') : $anchor->format('Y-m').'-12m';
        }

        return [
            'key' => $key,
            'start' => $start->setTimezone($utc),
            'end' => $this->boundary($anchor->modify('+1 year'))->setTimezone($utc),
        ];
    }

    /** @return array{timezone: string, anchor_day: int, anchor_time: string, dst_policy: string, cadence?: string, anchor_month?: int, week_start?: int, annual_key_version?: int} */
    public function rules(): array
    {
        $rules = [
            'timezone' => $this->timezone,
            'anchor_day' => $this->anchorDay,
            'anchor_time' => $this->anchorTime,
            'dst_policy' => self::DST_POLICY,
        ];
        if ($this->cadence !== CalendarCadence::Monthly || $this->anchorMonth !== 1) {
            $rules['cadence'] = $this->cadence->value;
        }
        if ($this->anchorMonth !== 1) {
            $rules['anchor_month'] = $this->anchorMonth;
        }

        if ($this->cadence === CalendarCadence::Weekly) {
            $rules['week_start'] = $this->weekStart;
        }

        if ($this->cadence === CalendarCadence::Annual && ! $this->legacyAnnualKey) {
            $rules['annual_key_version'] = 2;
        }

        return $rules;
    }

    private function boundary(DateTimeImmutable $month): DateTimeImmutable
    {
        $day = min($this->anchorDay, (int) $month->format('t'));

        return $this->localBoundary($month->modify(sprintf('+%d days', $day - 1)));
    }

    private function localBoundary(DateTimeImmutable $date): DateTimeImmutable
    {
        $wall = $date->modify($this->anchorTime);
        $seconds = $wall->getTimestamp();
        $transitions = $this->zone->getTransitions($seconds - 172800, $seconds + 172800);
        // Use the first instant in a fold and shift forward by the gap in a skipped hour.
        $offset = $transitions[0]['offset'];
        foreach (array_slice($transitions, 1) as $transition) {
            $candidate = $seconds - $offset;
            if ($candidate < $transition['ts'] || $seconds - $transition['offset'] < $transition['ts']) {
                return $wall->setTimestamp($candidate);
            }
            $offset = $transition['offset'];
        }

        return $wall->setTimestamp($seconds - $offset);
    }
}
