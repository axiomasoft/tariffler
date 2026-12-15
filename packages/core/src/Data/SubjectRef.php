<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class SubjectRef
{
    public Ref $actor;

    public function __construct(
        public Ref $space,
        public Ref $beneficiary,
        ?Ref $actor = null,
        public ?Ref $viewer = null,
        public ?Ref $seller = null,
        public ?string $environment = null,
    ) {
        if ($environment === '') {
            throw new InvalidArgumentException('Subject environment cannot be empty.');
        }
        $this->actor = $actor ?? $beneficiary;
    }

    public static function fromQuery(AccessQuery $query): self
    {
        return new self(
            $query->space,
            $query->beneficiary,
            $query->actor,
            $query->viewer,
            $query->seller,
            $query->environment,
        );
    }

    public function toAccessQuery(
        string $featureKey,
        ?string $serviceContext = null,
        ?DateTimeImmutable $effectiveAt = null,
        ?DateTimeImmutable $knownAt = null,
        ?int $knownEpoch = null,
        ?string $coveragePath = null,
    ): AccessQuery {
        return new AccessQuery(
            $this->space,
            $this->actor,
            $this->beneficiary,
            $featureKey,
            $serviceContext,
            $effectiveAt,
            $knownAt,
            $knownEpoch,
            $this->viewer,
            $this->seller,
            $this->environment,
            $coveragePath,
        );
    }
}
