<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

final readonly class CoverageHop
{
    public function __construct(public string $coverageKey, public Ref $fromRef, public Ref $beneficiaryRef) {}
}
