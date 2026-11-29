<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;

/** @internal */
final class UnavailableAuthorityVerifier implements AuthorityVerifier
{
    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, []);
    }
}
