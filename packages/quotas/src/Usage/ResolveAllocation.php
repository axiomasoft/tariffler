<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\ResolutionReceipt;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class ResolveAllocation
{
    public const string ACTION = 'resolve_allocation';

    public function __construct(private UsageStore $store, private UsageRevisions $revisions, private AuthorityVerifier $verifier) {}

    /** @return array<string, mixed> */
    public static function input(string $allocationId, string $expectedDigest, ResolutionDisposition $disposition, ResolutionEvidence $evidence): array
    {
        if (preg_match('/^[0-9a-f]{64}$/D', $expectedDigest) !== 1) {
            throw new InvalidArgumentException('Allocation resolution requires the expected usage revision digest.');
        }

        return UsageStore::context($evidence->controller) + [
            'allocation_id' => UsageStore::uuid($allocationId), 'expected_digest' => $expectedDigest, 'disposition' => $disposition->value,
            'evidence' => $evidence->evidence, 'evidence_digest' => $evidence->digest, 'reason' => $evidence->reason,
        ];
    }

    public function resolveAllocation(
        CommandIdentity $key, string $allocationId, string $expectedDigest, ResolutionDisposition $disposition, ResolutionEvidence $evidence,
    ): ResolutionReceipt {
        $id = UsageStore::uuid($allocationId);
        $query = $evidence->controller;
        $proof = $this->store->authorizeRevision($this->verifier, $key, $query, self::ACTION, self::input($id, $expectedDigest, $disposition, $evidence));
        if ($proof instanceof CommandReceipt) {
            return new ResolutionReceipt($proof);
        }
        $receipt = $this->store->runRevision(
            $key, $query, $proof,
            static function (): void {},
            fn (PostgresConnection $db): CommandEffect => $this->resolveLocked($db, $key, $id, $expectedDigest, $disposition, $evidence),
        );

        return new ResolutionReceipt($receipt);
    }

    private function resolveLocked(
        PostgresConnection $db, CommandIdentity $key, string $id, string $expectedDigest, ResolutionDisposition $disposition,
        ResolutionEvidence $evidence,
    ): CommandEffect {
        $space = $key->space->externalId;
        $allocation = $this->revisions->allocation($db, $space, $id);
        $revision = $allocation === null ? null : $this->revisions->byId($db, $space, $allocation->usage_revision_id);
        $source = Ref::fromKey($revision?->source_ref);
        if ($allocation === null || $revision === null || $source === null) {
            throw new CatalogRejection('stale');
        }
        $snapshot = $this->store->snapshotById($db, $space, $revision->snapshot_id);
        if (! UsageStore::sameSubject($evidence->controller, $snapshot)) {
            return UsageStore::reject('stale');
        }
        $windows = $this->store->lockSnapshotWindows($db, $space, $snapshot);
        $this->store->lockFact($db, $space, $source, $revision->fact_id);
        $head = $this->revisions->revision($db, $space, $source, $revision->fact_id);
        if ($head?->id !== $revision->id || ! hash_equals($revision->digest, $expectedDigest)) {
            return UsageStore::reject('stale');
        }
        if ($allocation->kind !== AllocationKind::Unresolved->value || $allocation->quantity === '0') {
            return UsageStore::reject('conflict');
        }
        if (! SettlePlanner::sameWindowSet($windows, $snapshot->windows)) {
            return UsageStore::reject('stream_window_unavailable');
        }
        $body = ['quantity' => $allocation->quantity, 'disposition' => $disposition->value, 'usage_revision_id' => $revision->id, 'allocation_id' => $id];
        /** @var object{id: string, disposition: string, reason_ref: string, evidence_ref: string, evidence_digest: string}|null $existing */
        $existing = $this->store->table($db, 'trf_resolutions', $space)->where('allocation_id', $id)->first();
        if ($existing !== null) {
            if ($existing->disposition !== $disposition->value || Ref::fromKey($existing->reason_ref)?->key() !== $evidence->reason->key()
                || Ref::fromKey($existing->evidence_ref)?->key() !== $evidence->evidence->key()
                || ! hash_equals($existing->evidence_digest, $evidence->digest)) {
                return UsageStore::reject('conflict');
            }

            return new CommandEffect(ref: $existing->id, body: $body + ['resolution_replay' => true]);
        }
        $row = QuotaStore::row($space, $body + [
            'resolution_ref' => CanonicalJson::commandDigest([$key->source, $key->operationKey]),
            'source_ref' => $key->source->key(),
            'reason_ref' => $evidence->reason->key(), 'evidence_ref' => $evidence->evidence->key(),
            'evidence_digest' => $evidence->digest, 'reviewer_ref' => $evidence->controller->actor->key(),
        ]);
        $db->table('trf_resolutions')->insert($row);
        $this->store->reopenWindows($db, $space, $windows);

        /** @var string $resolutionId */
        $resolutionId = $row['id'];

        return new CommandEffect(ref: $resolutionId, body: $body);
    }
}
