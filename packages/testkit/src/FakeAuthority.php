<?php

declare(strict_types=1);

namespace Tariffler\Testkit;

use Psr\Clock\ClockInterface;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\EvidenceOutcome;

final class FakeAuthority implements AuthorityVerifier
{
    /** @var array<string, list<array{Ref, Ref, Ref}>> */
    private array $relationships = [];

    /** @var array<string, true> */
    private array $revoked = [];

    /** @var array<string, string> */
    private array $digests = [];

    public function __construct(private readonly ClockInterface $clock) {}

    public function grant(AccessQuery $query, Ref $authority, Ref $stream, Ref $subject): void
    {
        $this->relationships[self::pair($query)][] = [$authority, $stream, $subject];
    }

    public function revoke(AccessQuery $query): void
    {
        $this->revoked[self::pair($query)] = true;
    }

    public function bind(CommandIdentity $identity, AccessQuery $query): void
    {
        $this->digests[self::operation($query, $identity->kind, $identity->operationKey)] = $identity->inputDigest;
    }

    public function verify(AccessQuery $query, string $action, ?string $operationKey = null): AuthorityProof
    {
        $pair = self::pair($query);
        $now = $query->knownAt ?? $this->clock->now();
        $digest = $this->digests[self::operation($query, $action, $operationKey)] ?? null;
        $outcome = isset($this->revoked[$pair]) ? EvidenceOutcome::Deny : EvidenceOutcome::Allow;
        $evidence = [];
        foreach ($this->relationships[$pair] ?? [] as [$authority, $stream, $subject]) {
            $evidence[] = new AuthorityEvidence(
                $authority, $stream, $subject, 1, 1, $now, $now->modify('+5 minutes'), $action, $outcome, $digest,
            );
        }

        return new AuthorityProof($action, $query->actor, $query->beneficiary, $query->serviceContext, $operationKey, $evidence);
    }

    private static function pair(AccessQuery $query): string
    {
        return CanonicalJson::encode([$query->space, $query->actor, $query->beneficiary]);
    }

    private static function operation(AccessQuery $query, string $action, ?string $key): string
    {
        return CanonicalJson::encode([self::pair($query), $action, $key]);
    }
}
