<?php

declare(strict_types=1);

namespace Tariffler\Core\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;

#[Spi(kind: SpiKind::Implement, since: '1.0')]
interface AuthorityVerifier
{
    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof;
}
