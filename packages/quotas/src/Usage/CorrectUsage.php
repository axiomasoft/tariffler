<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;

/** @phpstan-import-type Window from UsageStore */
final readonly class CorrectUsage
{
    public const string ACTION = 'correct_usage';

    private StreamStore $streams;

    public function __construct(
        private UsageStore $store,
        private UsageRevisions $revisions,
        private AuthorityVerifier $verifier,
        ?StreamStore $streams = null,
    ) {
        $this->streams = $streams ?? new StreamStore($store);
    }

    /** @return array<string, mixed> */
    public static function input(AccessQuery $query, UsageFact $replacement, Ref $reason): array
    {
        return UsageStore::context($query) + ['fact' => $replacement->input(), 'reason' => $reason];
    }

    public function correct(CommandIdentity $identity, AccessQuery $query, UsageFact $replacement, Ref $reason): AllocationResult
    {
        if ($replacement->revision < 2 || $replacement->source->key() !== $identity->source->key()) {
            throw new InvalidArgumentException('A correction requires a later revision from the original command source.');
        }
        $proof = $this->store->authorizeRevision($this->verifier, $identity, $query, self::ACTION, self::input($query, $replacement, $reason));
        if ($proof instanceof CommandReceipt) {
            return new AllocationResult($proof);
        }
        $space = $identity->space->externalId;
        $receipt = $this->store->runRevision(
            $identity, $query, $proof,
            static function (): void {},
            fn (PostgresConnection $db): CommandEffect => $this->correctLocked($db, $space, $query, $replacement, $reason),
        );

        return new AllocationResult($receipt);
    }

    /**
     * @internal Runs after authorization, with the gauge window gate held when provided.
     *
     * @param  Window|null  $gaugeWindow
     */
    public function correctLocked(
        PostgresConnection $db, string $space, AccessQuery $query, UsageFact $fact, Ref $reason, ?stdClass $gaugeWindow = null,
    ): CommandEffect {
        $head = $this->revisions->revision($db, $space, $fact->source, $fact->factId);
        if ($head === null) {
            throw new CatalogRejection('predecessor_expected');
        }
        $snapshot = $this->store->snapshotById($db, $space, $head->snapshot_id);
        if (! UsageStore::sameSubject($query, $snapshot)) {
            return UsageStore::reject('fact_unavailable');
        }
        if ($gaugeWindow !== null) {
            $windows = [$gaugeWindow];
        } else {
            // The snapshot is fixed for the chain. Re-read the head after taking both gates.
            $windows = $this->store->lockSnapshotWindows($db, $space, $snapshot);
            $this->store->lockFact($db, $space, $fact->source, $fact->factId);
            $head = $this->revisions->revision($db, $space, $fact->source, $fact->factId)
                ?? throw new CatalogRejection('predecessor_expected');
            if ($this->revisions->isGaugeRevision($db, $space, $fact->source, $head)) {
                return UsageStore::reject('conflict');
            }
        }
        if (! UsageRevisions::matchesSnapshot($fact, $snapshot) || $fact->workRef !== $head->work_ref || $fact->attempt !== $head->attempt_ref) {
            return UsageStore::reject('conflict');
        }
        if (! $fact->final) {
            throw new CatalogRejection('fact_not_final');
        }
        $digest = UsageRevisions::digest($fact, $snapshot, $reason);
        if ($fact->revision <= $head->revision) {
            $existing = $this->revisions->revision($db, $space, $fact->source, $fact->factId, $fact->revision);

            return $existing === null ? UsageStore::reject('conflict') : UsageRevisions::replay($existing, $digest);
        }
        if ($fact->revision - 1 !== $head->revision) {
            throw new CatalogRejection('predecessor_expected');
        }
        if (! hash_equals($head->digest, $fact->predecessorDigest ?? '')) {
            return UsageStore::reject('conflict');
        }
        if (count($windows) !== count($snapshot->windows)) {
            return UsageStore::reject('stream_window_unavailable');
        }
        $parts = $head->reservation_id === null
            ? (isset($snapshot->record_part) ? [$snapshot->record_part] : [])
            : $this->store->parts($db, $space, $head->reservation_id);
        $result = $this->revisions->write($db, $space, $fact, $snapshot, $digest, $parts, $head->reservation_id, $head, $reason);
        if ($gaugeWindow === null) {
            $this->streams->recordRevision($db, $space, $windows, $fact, $snapshot, $result, $head->id);
        } else {
            $this->streams->publishRevision($db, $space, $windows, $fact, $snapshot, $result);
        }

        return $result;
    }
}
