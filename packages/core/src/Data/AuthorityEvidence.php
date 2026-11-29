<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Enums\EvidenceOutcome;

final readonly class AuthorityEvidence
{
    /** @param string $scope The action this evidence authorizes. */
    public function __construct(
        public Ref $authorityRef,
        public Ref $streamScopeRef,
        public Ref $subjectScopeRef,
        public int $expectedEpoch,
        public int $minimumSourceSeq,
        public DateTimeImmutable $checkedAt,
        public DateTimeImmutable $validUntil,
        public string $scope,
        public EvidenceOutcome $outcome,
        public ?string $digest = null,
    ) {
        if ($expectedEpoch < 0 || $minimumSourceSeq < 0 || $checkedAt >= $validUntil || $scope === '') {
            throw new InvalidArgumentException('Invalid authority evidence position, interval or scope.');
        }
    }
}
