<?php

declare(strict_types=1);

namespace Tariffler\Tests\Access;

use DateTimeImmutable;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;

final class TestAuthorityVerifier implements AuthorityVerifier
{
    /** @var list<string> */
    public array $denyActions = [];

    public ?DateTimeImmutable $historicalCheckedAt = null;

    public int $epoch = 1;

    public int $minimumSeq = 1;

    public static function authority(): Ref
    {
        return new Ref('test', 'authority', 'identity');
    }

    public static function stream(): Ref
    {
        return new Ref('test', 'stream', 'membership');
    }

    public static function subject(Ref $actor): Ref
    {
        return new Ref('test', 'membership', $actor->externalId);
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $historical = $query->knownAt !== null || $query->knownEpoch !== null;
        $checked = ($historical ? $this->historicalCheckedAt : null) ?? new DateTimeImmutable('-1 second');

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, [
            new AuthorityEvidence(
                self::authority(), self::stream(), self::subject($query->actor),
                $this->epoch, $this->minimumSeq, $checked, $checked->modify('+5 minutes'), $action,
                in_array($action, $this->denyActions, true) ? EvidenceOutcome::Deny : EvidenceOutcome::Allow,
            ),
        ]);
    }
}
