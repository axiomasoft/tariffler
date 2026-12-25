<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Contracts;

use Packman\Attributes\Spi;
use Packman\Attributes\SpiKind;
use Tariffler\Quotas\Data\FeedScope;

/**
 * Optional host-provided authorization gate executed on every BillableFeedV2 call.
 * Throw FeedAccessDenied when the current caller may not access the supplied scope.
 */
#[Spi(kind: SpiKind::Implement, since: '2.0')]
interface FeedScopeAuthorizer
{
    public function authorize(FeedScope $scope): void;
}
