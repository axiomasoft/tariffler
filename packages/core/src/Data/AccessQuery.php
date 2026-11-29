<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AccessQuery
{
    public ?string $serviceContext;

    public ?string $coveragePath;

    public function __construct(
        public Ref $space,
        public Ref $actor,
        public Ref $beneficiary,
        public string $featureKey,
        ?string $serviceContext = null,
        public ?DateTimeImmutable $effectiveAt = null,
        public ?DateTimeImmutable $knownAt = null,
        public ?int $knownEpoch = null,
        public ?Ref $viewer = null,
        public ?Ref $seller = null,
        public ?string $environment = null,
        ?string $coveragePath = null,
    ) {
        if ($featureKey === '' || $serviceContext === '' || $environment === ''
            || ($knownEpoch !== null && ($knownEpoch < 0 || $knownAt !== null))) {
            throw new InvalidArgumentException('Invalid access query or knowledge position.');
        }
        $this->serviceContext = Ref::normalizeId($serviceContext);
        $this->coveragePath = $coveragePath === null ? null : CoveragePath::validate($coveragePath);
    }
}
