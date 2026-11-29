<?php

declare(strict_types=1);

namespace Tariffler\Core\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CoverageCandidate;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface CoverageContributor
{
    /** @return list<CoverageCandidate> Read the supplied policy snapshot without side effects. */
    public function candidates(AccessQuery $query, AuthorityProof $proof, PolicyView $policyView): array;
}
