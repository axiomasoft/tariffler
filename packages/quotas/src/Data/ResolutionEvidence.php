<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;

final readonly class ResolutionEvidence
{
    public function __construct(
        public AccessQuery $controller,
        public Ref $evidence,
        public string $digest,
        public Ref $reason,
    ) {
        if (preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('Resolution evidence requires a SHA-256 digest.');
        }
    }
}
