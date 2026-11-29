<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\MinorUnits;

final readonly class UsageFact
{
    public string $factId;

    public ?string $attempt;

    public string $meter;

    /** @param array<string, mixed> $breakdown */
    public function __construct(
        public Ref $source,
        string $factId,
        ?string $attempt,
        string $meter,
        public string $unit,
        public string $quantity,
        public DateTimeImmutable $from,
        public DateTimeImmutable $until,
        public Ref $evidence,
        public array $breakdown = [],
    ) {
        if ($factId === '' || $attempt === '' || $meter === '' || $unit === '' || $from >= $until) {
            throw new InvalidArgumentException('Usage facts require an identity, meter, unit and nonempty interval.');
        }
        MinorUnits::validate($quantity);
        CanonicalJson::encodeStoredObject((object) $breakdown);
        $this->factId = Ref::normalizeId($factId);
        $this->attempt = Ref::normalizeId($attempt);
        $this->meter = Ref::normalizeId($meter);
    }
}
