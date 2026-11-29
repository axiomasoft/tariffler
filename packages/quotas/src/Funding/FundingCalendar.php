<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tariffler\Core\Data\Ref;

/** A versioned contractual month. Short months clamp the anchor to their last day. */
final readonly class FundingCalendar
{
    public const string DST_POLICY = 'shift_forward_first_occurrence';

    private DateTimeZone $zone;

    public function __construct(
        public Ref $ref,
        public string $version,
        public string $timezone,
        public int $anchorDay = 1,
        public string $anchorTime = '00:00:00',
    ) {
        if ($version === '' || ! in_array($timezone, DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)
            || $anchorDay < 1 || $anchorDay > 31
            || preg_match('/^(?:[01][0-9]|2[0-3]):[0-5][0-9]:[0-5][0-9]$/D', $anchorTime) !== 1) {
            throw new InvalidArgumentException('A funding calendar needs an IANA zone, version and valid local anchor.');
        }
        $this->zone = new DateTimeZone($timezone);
    }

    /** @return array{key: string, start: DateTimeImmutable, end: DateTimeImmutable} */
    public function period(DateTimeImmutable $at): array
    {
        $month = new DateTimeImmutable($at->setTimezone($this->zone)->format('Y-m-01'), new DateTimeZone('UTC'));
        $start = $this->boundary($month);
        if ($at < $start) {
            $month = $month->modify('-1 month');
            $start = $this->boundary($month);
        }

        return ['key' => $month->format('Y-m'), 'start' => $start, 'end' => $this->boundary($month->modify('+1 month'))];
    }

    /** @return array{timezone: string, anchor_day: int, anchor_time: string, dst_policy: string} */
    public function rules(): array
    {
        return [
            'timezone' => $this->timezone, 'anchor_day' => $this->anchorDay, 'anchor_time' => $this->anchorTime,
            'dst_policy' => self::DST_POLICY,
        ];
    }

    private function boundary(DateTimeImmutable $month): DateTimeImmutable
    {
        $day = min($this->anchorDay, (int) $month->format('t'));
        $wall = $month->modify(sprintf('+%d days', $day - 1))->modify($this->anchorTime);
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
