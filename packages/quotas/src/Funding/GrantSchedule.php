<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;

final class GrantSchedule
{
    /** @return list<array{occurrence_key: string, period_key: string, starts_at: DateTimeImmutable, expires_at: DateTimeImmutable}> */
    public static function occurrences(
        Ref $schedule,
        DateTimeImmutable $from,
        DateTimeImmutable $until,
        FundingCalendar $calendar,
    ): array {
        if ($from >= $until) {
            throw new InvalidArgumentException('A grant schedule requires a nonempty term.');
        }

        $utc = new DateTimeZone('UTC');
        $until = $until->setTimezone($utc);
        $result = [];
        for ($start = $from->setTimezone($utc); $start < $until; $start = $end) {
            $period = $calendar->period($start);
            $end = min($period['end'], $until);
            $result[] = [
                'occurrence_key' => CanonicalJson::commandDigest(['schedule' => $schedule, 'period' => $period['key']]),
                'period_key' => $period['key'],
                'starts_at' => $start,
                'expires_at' => $end,
            ];
        }

        return $result;
    }
}
