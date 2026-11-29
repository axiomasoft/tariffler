<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use Tariffler\Core\Data\CoverageCandidate;

/** @internal Collected only for a viewer authorized for details, funding and evidence. */
final class CoverageTrace
{
    /** @var list<array{candidate: CoverageCandidate, disposition: string}> */
    public array $candidates = [];

    public function record(CoverageCandidate $candidate, string $disposition): void
    {
        $this->candidates[] = ['candidate' => $candidate, 'disposition' => $disposition];
    }
}
