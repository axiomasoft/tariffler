<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use Tariffler\Core\Enums\SnapshotProfile;

/**
 * Parsed and signature-verified entitlement snapshot with original wire bytes preserved verbatim.
 */
final readonly class CompatibleSnapshot
{
    /**
     * @param  array<string, string>|null  $scopeAttrs
     * @param  list<string>  $activeSlots
     * @param  array<string, string>|null  $slotPaidThrough
     * @param  array<string, mixed>  $quotas
     */
    public function __construct(
        public SnapshotProfile $profile,
        public string $schema,
        public string $keyId,
        public string $rawBytes,
        public string $rawSha256,
        public string $verifiedCanonicalJson,
        public ?string $productCode,
        public ?string $edition,
        public string $accountId,
        public ?string $spaceId,
        public ?string $scopeKey,
        public ?array $scopeAttrs,
        public string $assignmentRevisionId,
        public int $policyEpoch,
        public string $fundingMode,
        public array $activeSlots,
        public ?string $issuedAt,
        public ?string $expiresAt,
        public ?string $paidThroughPeriod,
        public ?array $slotPaidThrough,
        public array $quotas,
    ) {}
}
