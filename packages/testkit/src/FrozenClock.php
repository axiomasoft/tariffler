<?php

declare(strict_types=1);

namespace Tariffler\Testkit;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Psr\Clock\ClockInterface;

final class FrozenClock implements ClockInterface
{
    private DateTimeImmutable $instant;

    public function __construct(DateTimeImmutable $instant)
    {
        $this->set($instant);
    }

    public function now(): DateTimeImmutable
    {
        return $this->instant;
    }

    public function set(DateTimeImmutable $instant): void
    {
        $this->instant = $instant->setTimezone(new DateTimeZone('UTC'));
    }

    public function advance(string $interval): void
    {
        if ($interval === '') {
            throw new InvalidArgumentException('The clock interval must be nonempty.');
        }
        $this->set($this->instant->modify($interval));
    }
}
