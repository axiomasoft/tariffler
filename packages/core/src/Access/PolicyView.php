<?php

declare(strict_types=1);

namespace Tariffler\Core\Access;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageCandidate;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\PlanVersionState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\RefKey;

/**
 * A space-scoped snapshot passed to local policy contributors.
 *
 * @phpstan-import-type AssignmentRow from CatalogStore
 * @phpstan-import-type VersionRow from CatalogStore
 */
final class PolicyView
{
    private bool $unresolvedCoverageChain = false;

    /** @var array<string, list<AssignmentRow>> */
    private array $assignmentCache = [];

    /** @var array<string, bool> */
    private array $featureContextCache = [];

    /** @var array<string, ?VersionRow> */
    private array $versionCache = [];

    /** @var array<string, ?PlanTermView> */
    private array $termCache = [];

    private function __construct(
        private readonly PostgresConnection $database,
        private readonly CatalogStore $catalog,
        public readonly string $spaceId,
        public readonly DateTimeImmutable $effectiveAt,
        public readonly int $knownEpoch,
        public readonly DateTimeImmutable $now,
        public readonly DateTimeImmutable $knownAt,
    ) {}

    /**
     * @internal
     *
     * @template T
     *
     * @param  callable(PostgresConnection): T  $read
     * @return T
     */
    public static function snapshot(CatalogStore $catalog, callable $read): mixed
    {
        $database = $catalog->connection();
        if ($database->transactionLevel() !== 0) {
            throw new LogicException('Public access reads require their own read-only transaction.');
        }

        return $database->transaction(static function () use ($database, $read): mixed {
            $database->statement('SET TRANSACTION ISOLATION LEVEL REPEATABLE READ READ ONLY');

            return $read($database);
        });
    }

    /** @internal */
    public static function spaceEpoch(PostgresConnection $database, AccessQuery $query, bool $fence = false): ?int
    {
        $space = $database->table('trf_spaces')->useWritePdo()->where('id', $query->space->externalId);
        if ($query->seller !== null) {
            $space->where('seller_namespace', $query->seller->namespace)
                ->where('seller_type', $query->seller->type);
            RefKey::whereId($space, 'seller_external_id', $query->seller->externalId);
        }
        if ($query->environment !== null) {
            $space->where('environment', $query->environment);
        }
        if ($fence) {
            $space->sharedLock();
        }

        /** @var (stdClass&object{policy_epoch: int|string})|null $row */
        $row = $space->first(['policy_epoch']);

        return $row === null ? null : (int) $row->policy_epoch;
    }

    /** @internal */
    public static function at(
        PostgresConnection $database,
        CatalogStore $catalog,
        AccessQuery $query,
        int $currentEpoch,
        DateTimeImmutable $now,
    ): ?self {
        $id = $query->space->externalId;
        $epoch = $query->knownEpoch
            ?? ($query->knownAt === null ? $currentEpoch : $catalog->epochAt($id, $query->knownAt, $database));
        if ($epoch > $currentEpoch || ($query->knownAt !== null && $query->knownAt > $now)) {
            return null;
        }
        $knownAt = $query->knownAt ?? $now;
        if ($query->knownEpoch !== null || $query->knownAt !== null) {
            $positions = $database->table('trf_commands')->useWritePdo()->where('space_id', $id);
            /** @var string|null $recordedAt */
            $recordedAt = $epoch === 0 ? null : (clone $positions)->where('policy_epoch', $epoch)
                ->selectRaw("to_char(recorded_at AT TIME ZONE 'UTC', ?) AS recorded_utc", [CommandJournal::UTC_FORMAT])
                ->value('recorded_utc');
            if (($epoch > 0 && $recordedAt === null)
                || ($query->knownAt !== null && $epoch < $currentEpoch
                    && ! $positions->where('policy_epoch', $epoch + 1)->exists())) {
                return null;
            }
            if ($query->knownAt === null && $recordedAt !== null) {
                $knownAt = new DateTimeImmutable($recordedAt);
            }
        }

        return new self($database, $catalog, $id, $query->effectiveAt ?? $now, $epoch, $now, $knownAt);
    }

    /** Create a query for a space-owned policy table on the snapshot connection. */
    public function table(string $table): Builder
    {
        return $this->database->table($table)->useWritePdo()->where('space_id', $this->spaceId);
    }

    /** A contributor had an applicable edge without a complete, authorized path. */
    public function reportUnresolvedCoverageChain(): void
    {
        $this->unresolvedCoverageChain = true;
    }

    /** @internal */
    public function hasUnresolvedCoverageChain(): bool
    {
        return $this->unresolvedCoverageChain;
    }

    /** @internal */
    public function resetUnresolvedCoverageChain(): void
    {
        $this->unresolvedCoverageChain = false;
    }

    /** @return AssignmentRow|null */
    public function sponsorAssignment(string $assignmentId, Ref $owner, ?string $context): ?stdClass
    {
        $assignments = RefKey::where($this->table('trf_assignment_revisions'), 'subject_key', $owner);
        /** @var AssignmentRow|null $row */
        $row = RefKey::whereContext($assignments, $context, includeFallback: true)->where('assignment_id', $assignmentId)
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [CatalogStore::timestamp($this->effectiveAt), $this->knownEpoch])
            ->first();

        return $row;
    }

    /** @internal */
    public function requiresContext(AccessQuery $query): bool
    {
        if ($query->serviceContext !== null) {
            return false;
        }

        // Definition versions used by this beneficiary's pinned terms take precedence.
        $assignments = RefKey::where($this->table('trf_assignment_revisions'), 'subject_key', $query->beneficiary)
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [CatalogStore::timestamp($this->effectiveAt), $this->knownEpoch]);
        $versions = $assignments->select('plan_version_id');
        $features = $this->table('trf_features')->where('feature_key', $query->featureKey);
        $pinned = (clone $features)->whereIn('id', $this->table('trf_plan_terms')->where('feature_key', $query->featureKey)
            ->whereIn('version_id', $versions)->select('feature_id'));
        /** @var (stdClass&object{cnt: int|string, req: ?bool})|null $pinnedState */
        $pinnedState = $pinned->selectRaw('COUNT(*) AS cnt, BOOL_OR(requires_context) AS req')->first();
        if ($pinnedState !== null && (int) $pinnedState->cnt > 0) {
            return (bool) $pinnedState->req;
        }

        if ($this->knownEpoch === 0) {
            return false;
        }

        // A published term makes its immutable definition part of recorded policy.
        $published = $this->table('trf_plan_versions')
            ->where('published_at', '<=', CatalogStore::timestamp($this->knownAt))->select('id');
        $definitions = $this->table('trf_plan_terms')->where('feature_key', $query->featureKey)
            ->whereIn('version_id', $published)->select('feature_id');

        return (bool) $features->whereIn('id', $definitions)->orderByDesc('definition_version')->value('requires_context');
    }

    /** @internal */
    public function locallyBlocked(AccessQuery $query): bool
    {
        return $this->catalog->localBlocksAt(
            $this->spaceId, $query->beneficiary, $query->serviceContext, $query->featureKey,
            $this->effectiveAt, $this->knownEpoch, $this->database,
        ) !== [];
    }

    /** @internal
     * @return list<AssignmentRow>
     */
    public function assignments(AccessQuery $query): array
    {
        $key = CanonicalJson::encode([$query->beneficiary, $query->serviceContext]);

        return $this->assignmentCache[$key] ??= $this->catalog->assignmentsAt(
            $this->spaceId, $query->beneficiary, $query->serviceContext, $this->effectiveAt, $this->knownEpoch,
            $this->database, includeFallback: true,
        );
    }

    /** @return ?VersionRow */
    private function versionRow(string $versionId): ?stdClass
    {
        if (! array_key_exists($versionId, $this->versionCache)) {
            $this->versionCache[$versionId] = $this->catalog->version($this->database, $this->spaceId, $versionId);
        }

        return $this->versionCache[$versionId];
    }

    /** Read the immutable term pinned to a plan version. */
    public function term(string $versionId, string $featureKey): ?PlanTermView
    {
        $cacheKey = $versionId."\0".$featureKey;
        if (array_key_exists($cacheKey, $this->termCache)) {
            return $this->termCache[$cacheKey];
        }

        $version = $this->versionRow($versionId);
        if ($version === null || $version->state === PlanVersionState::Draft->value) {
            return $this->termCache[$cacheKey] = null;
        }
        $row = $this->catalog->termRows($this->database, $this->spaceId, $versionId, $featureKey)[0] ?? null;

        return $this->termCache[$cacheKey] = $row === null ? null : $this->catalog->termView($row);
    }

    /** @internal */
    public function termRequiresContext(PlanTermView $term): bool
    {
        return $this->featureContextCache[$term->featureId] ??= $this->table('trf_features')
            ->where('id', $term->featureId)
            ->where('requires_context', true)
            ->exists();
    }

    /** @internal */
    public function versionDigest(string $versionId): ?string
    {
        return $this->versionRow($versionId)->terms_digest ?? null;
    }

    /** @internal
     * @return list<array<string, mixed>>
     */
    public function overrides(AccessQuery $query, CoverageCandidate $candidate, PlanTermView $term): array
    {
        $overrides = $this->table('trf_overrides')->where('assignment_id', $candidate->assignmentId)
            ->where('feature_id', $term->featureId)->where('action', '<>', 'local_block');
        /** @var Collection<int, stdClass&object{action: string, value: ?string, id: string}> $rows */
        $rows = RefKey::where(RefKey::whereContext($overrides, $query->serviceContext, includeFallback: true), 'target_key', $query->beneficiary)
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [CatalogStore::timestamp($this->effectiveAt), $this->knownEpoch])
            ->orderByRaw("CASE WHEN context_key = '' THEN 1 ELSE 0 END")->orderBy('priority')->orderBy('id')
            ->get(['action', 'value', 'id']);

        return array_values($rows->map(static fn (stdClass $row): array => [
            'action' => $row->action,
            'value' => $row->value === null ? null : json_decode($row->value, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
            'id' => $row->id,
        ])->all());
    }

    /**
     * Capture an autonomous, JSON-safe snapshot of all inputs needed to evaluate $query
     * without retaining DB connections, builders, mutable rows, or clock references.
     *
     * @return array{
     *     space_id: string,
     *     beneficiary: string,
     *     feature_key: string,
     *     service_context: ?string,
     *     effective_at: string,
     *     known_at: string,
     *     known_epoch: int,
     *     captured_at: string,
     *     requires_context: bool,
     *     locally_blocked: bool,
     *     assignments: list<array{
     *         assignment_id: string,
     *         assignment_revision_id: string,
     *         plan_version_id: string,
     *         terms_digest: ?string,
     *         service_context: ?string,
     *         priority: int,
     *         funding_mode: string,
     *         included_basis_ref: ?string,
     *         overage_basis_ref: ?string,
     *         payer_ref: ?string,
     *         agreement_ref: ?string,
     *         agreement_revision: ?string,
     *         component_ref: ?string,
     *         term: ?array{
     *             id: string,
     *             feature_key: string,
     *             feature_id: string,
     *             definition_version: int,
     *             kind: string,
     *             rule_state: string,
     *             limit_minor: ?string,
     *             override_policy: string,
     *             origin_version_id: string,
     *             handler_id: string,
     *             handler_version: string,
     *             schema_version: string,
     *             params: array<string, mixed>,
     *             meter_policy_ref: ?string,
     *             requires_context: bool
     *         },
     *         overrides: list<array<string, mixed>>
     *     }>
     * }
     */
    public function capture(AccessQuery $query): array
    {
        if (Ref::normalizeId($query->space->externalId) !== Ref::normalizeId($this->spaceId)) {
            throw new InvalidArgumentException('Access query space does not match policy snapshot space.');
        }

        $assignments = [];
        foreach ($this->assignments($query) as $row) {
            $term = $this->term($row->plan_version_id, $query->featureKey);
            $termData = null;
            $overrides = [];
            if ($term !== null) {
                $candidate = new CoverageCandidate(
                    $term->id,
                    $row->assignment_id,
                    $row->id,
                    $row->plan_version_id,
                    'direct',
                    $query->beneficiary,
                    (int) $row->priority,
                    0,
                    (Ref::normalizeId($row->service_context) === $query->serviceContext ? 2 : 0) + 1,
                    FundingMode::from($row->funding_mode),
                    Ref::fromKey($row->included_basis_ref),
                    Ref::fromKey($row->overage_basis_ref),
                    Ref::fromKey($row->payer_ref),
                );
                $overrides = $this->overrides($query, $candidate, $term);
                $termData = [
                    'id' => $term->id,
                    'feature_key' => $term->featureKey,
                    'feature_id' => $term->featureId,
                    'definition_version' => $term->definitionVersion,
                    'kind' => $term->kind->value,
                    'rule_state' => $term->ruleState->value,
                    'limit_minor' => $term->limitMinor,
                    'override_policy' => $term->overridePolicy->value,
                    'origin_version_id' => $term->originVersionId,
                    'handler_id' => $term->handlerId,
                    'handler_version' => $term->handlerVersion,
                    'schema_version' => $term->schemaVersion,
                    'params' => $term->params,
                    'meter_policy_ref' => $term->meterPolicyRef?->key(),
                    'requires_context' => $this->termRequiresContext($term),
                ];
            }

            $assignments[] = [
                'assignment_id' => Ref::normalizeId($row->assignment_id),
                'assignment_revision_id' => Ref::normalizeId($row->id),
                'plan_version_id' => Ref::normalizeId($row->plan_version_id),
                'terms_digest' => $this->versionDigest($row->plan_version_id),
                'service_context' => Ref::normalizeId($row->service_context),
                'priority' => (int) $row->priority,
                'funding_mode' => $row->funding_mode,
                'included_basis_ref' => $row->included_basis_ref,
                'overage_basis_ref' => $row->overage_basis_ref,
                'payer_ref' => $row->payer_ref,
                'agreement_ref' => $row->agreement_ref,
                'agreement_revision' => $row->agreement_revision,
                'component_ref' => $row->component_ref,
                'term' => $termData,
                'overrides' => $overrides,
            ];
        }

        return [
            'space_id' => $this->spaceId,
            'beneficiary' => $query->beneficiary->key(),
            'feature_key' => $query->featureKey,
            'service_context' => $query->serviceContext,
            'effective_at' => CatalogStore::timestamp($this->effectiveAt),
            'known_at' => CatalogStore::timestamp($this->knownAt),
            'known_epoch' => $this->knownEpoch,
            'captured_at' => CatalogStore::timestamp($this->now),
            'requires_context' => $this->requiresContext($query),
            'locally_blocked' => $this->locallyBlocked($query),
            'assignments' => $assignments,
        ];
    }
}
