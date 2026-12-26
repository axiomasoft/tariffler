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
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\PreparedCorrectionCommand;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Storage\IssuesPreparedCommands;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;
use WeakMap;

/** @phpstan-import-type Window from UsageStore */
final readonly class CorrectUsage
{
    use IssuesPreparedCommands;

    public const string ACTION = 'correct_usage';

    private StreamStore $streams;

    /** @var WeakMap<object, array{correctionVersion: ?string, headRevision: ?int, headDigest: ?string}> */
    private WeakMap $expectedVersions;

    public function __construct(
        private UsageStore $store,
        private UsageRevisions $revisions,
        private AuthorityVerifier $verifier,
        ?StreamStore $streams = null,
        private CommandJournal $journal = new CommandJournal,
    ) {
        $this->issued = new WeakMap;
        $this->expectedVersions = new WeakMap;

        $this->streams = $streams ?? new StreamStore($store);
    }

    /** @return array<string, mixed> */
    public static function input(AccessQuery $query, UsageFact $replacement, Ref $reason): array
    {
        return UsageStore::context($query) + ['fact' => $replacement->input(), 'reason' => $reason];
    }

    public function correct(
        CommandIdentity $identity,
        AccessQuery $query,
        UsageFact $replacement,
        Ref $reason,
        ?string $expectedCorrectionVersion = null,
        ?int $expectedHeadRevision = null,
        ?string $expectedHeadDigest = null,
    ): AllocationResult {
        $prepared = $this->prepareCorrection(
            $identity,
            $query,
            $replacement,
            $reason,
            $expectedCorrectionVersion,
            $expectedHeadRevision,
            $expectedHeadDigest,
        );

        return new AllocationResult($this->journal->standalone($identity,
            fn (PostgresConnection $db) => $this->executePreparedCorrection($db, $prepared)->command));
    }

    public function prepareCorrection(
        CommandIdentity $identity,
        AccessQuery $query,
        UsageFact $replacement,
        Ref $reason,
        ?string $expectedCorrectionVersion = null,
        ?int $expectedHeadRevision = null,
        ?string $expectedHeadDigest = null,
    ): PreparedCorrectionCommand {
        $this->store->outsideTransaction();
        if ($replacement->revision < 2 || $replacement->source->key() !== $identity->source->key()) {
            throw new InvalidArgumentException('A correction requires a later revision from the original command source.');
        }
        [$proof, $previous] = $this->store->prepareAuthority($this->verifier, $identity, $query, self::ACTION,
            self::input($query, $replacement, $reason));

        $prepared = $this->issue(new PreparedCorrectionCommand($identity, $query, $proof, $replacement, $reason,
            $previous === null ? null : new AllocationResult($previous)));
        $this->expectedVersions[$prepared] = [
            'correctionVersion' => $expectedCorrectionVersion,
            'headRevision' => $expectedHeadRevision,
            'headDigest' => $expectedHeadDigest,
        ];

        return $prepared;
    }

    public function executePreparedCorrection(PostgresConnection $db, PreparedCorrectionCommand $prepared): AllocationResult
    {
        $this->requireIssued($prepared);
        $expected = $this->expectedVersions[$prepared] ?? [
            'correctionVersion' => null,
            'headRevision' => null,
            'headDigest' => null,
        ];

        return new AllocationResult($this->store->runRevisionInTransaction(
            $db, $prepared->identity, $prepared->query, $prepared->proof, $prepared->immediateResult?->command,
            fn (PostgresConnection $tx) => $this->correctLocked(
                $tx,
                $prepared->identity->space->externalId,
                $prepared->query,
                $prepared->replacement,
                $prepared->reason,
                expectedCorrectionVersion: $expected['correctionVersion'],
                expectedHeadRevision: $expected['headRevision'],
                expectedHeadDigest: $expected['headDigest'],
            ),
        ));
    }

    /**
     * @internal Runs after authorization, with the gauge window gate held when provided.
     *
     * @param  Window|null  $gaugeWindow
     */
    public function correctLocked(
        PostgresConnection $db,
        string $space,
        AccessQuery $query,
        UsageFact $fact,
        Ref $reason,
        ?stdClass $gaugeWindow = null,
        ?string $expectedCorrectionVersion = null,
        ?int $expectedHeadRevision = null,
        ?string $expectedHeadDigest = null,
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
            if ($existing !== null && hash_equals($existing->digest, $digest)) {
                return UsageRevisions::replay($existing, $digest);
            }
            if (($expectedHeadRevision !== null && $expectedHeadRevision !== $head->revision)
                || ($expectedHeadDigest !== null && ! hash_equals($expectedHeadDigest, $head->digest))) {
                throw new CatalogRejection('version_conflict');
            }

            return UsageStore::reject('conflict');
        }
        if ($fact->revision - 1 !== $head->revision) {
            if (($expectedHeadRevision !== null && $expectedHeadRevision !== $head->revision)
                || ($expectedHeadDigest !== null && ! hash_equals($expectedHeadDigest, $head->digest))) {
                throw new CatalogRejection('version_conflict');
            }
            throw new CatalogRejection('predecessor_expected');
        }
        if (! hash_equals($head->digest, $fact->predecessorDigest ?? '')) {
            return UsageStore::reject('conflict');
        }
        if (! SettlePlanner::sameWindowSet($windows, $snapshot->windows)) {
            return UsageStore::reject('stream_window_unavailable');
        }
        if ($head->reservation_id !== null) {
            $this->store->reservation($db, $space, $head->reservation_id, lock: true);
        }
        $parts = $head->reservation_id === null
            ? (isset($snapshot->record_part) ? [$snapshot->record_part] : [])
            : $this->store->parts($db, $space, $head->reservation_id);
        $result = $this->revisions->write(
            $db,
            $space,
            $fact,
            $snapshot,
            $digest,
            $parts,
            $head->reservation_id,
            $head,
            $reason,
            expectedCorrectionVersion: $expectedCorrectionVersion,
            expectedHeadRevision: $expectedHeadRevision,
            expectedHeadDigest: $expectedHeadDigest,
        );
        if ($gaugeWindow === null) {
            $this->streams->recordRevision($db, $space, $windows, $fact, $snapshot, $result, $head->id);
        } else {
            $this->streams->publishRevision($db, $space, $windows, $fact, $snapshot, $result);
        }

        return $result;
    }
}
