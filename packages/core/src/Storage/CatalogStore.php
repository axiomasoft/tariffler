<?php

declare(strict_types=1);

namespace Tariffler\Core\Storage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Str;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

/**
 * @phpstan-type VersionRow object{id: string, state: string, draft_revision: int, draft_token: string,
 *     base_version_id: ?string, terms_digest: ?string}&stdClass
 * @phpstan-type TermRow object{
 *     id: string, feature_key: string, feature_id: string, definition_version: int|string, kind: string,
 *     rule_state: string, limit_minor: ?string, override_policy: string, origin_version_id: string,
 *     handler_id: string, handler_version: string, params_json: ?string, schema_version: ?string,
 *     config_schema_version: string, meter_policy_ref: ?string
 * }&stdClass
 * @phpstan-type AssignmentRow object{
 *     id: string, assignment_id: string, plan_version_id: string, service_context: ?string, priority: int|string,
 *     funding_mode: string, included_basis_ref: ?string, overage_basis_ref: ?string, payer_ref: ?string,
 *     agreement_ref: ?string, agreement_revision: ?string, component_ref: ?string
 * }&stdClass
 */
final class CatalogStore
{
    private const array SEGMENT_FIELDS = [
        'trf_assignment_revisions' => 'subject_ref, service_context, slot, plan_version_id, agreement_ref,
            agreement_revision, component_ref, priority, funding_mode, included_basis_ref, overage_basis_ref,
            payer_ref, evidence_ref',
        'trf_overrides' => 'target_ref, service_context, feature_id, priority, assignment_id, action, value,
            authority_ref, evidence_ref',
    ];

    public function __construct(private readonly CommandJournal $journal = new CommandJournal) {}

    /** @internal */
    public function connection(): PostgresConnection
    {
        return CentralConnection::database();
    }

    /**
     * @param array<array-key, array{
     *     featureId: string, ruleState: RuleState, limitMinor?: ?string, overridePolicy?: OverridePolicy,
     *     meterPolicyRef?: ?Ref, params?: array<string, mixed>, schemaVersion?: string
     * }> $terms Terms keyed by stable feature key.
     */
    public function createDraft(string $spaceId, string $planId, int $version, ?string $baseVersionId = null, array $terms = []): string
    {
        if ($version < 1) {
            throw new InvalidArgumentException('Plan versions start at 1.');
        }

        $id = (string) Str::uuid();
        $rows = [];
        foreach ($terms as $featureKey => $term) {
            PlanTermView::validateLimit($term['ruleState'], $term['limitMinor'] ?? null);
            $rows[] = [
                'space_id' => $spaceId,
                'id' => (string) Str::uuid(),
                'version_id' => $id,
                'feature_id' => $term['featureId'],
                'feature_key' => $featureKey,
                'rule_state' => $term['ruleState']->value,
                'limit_minor' => $term['limitMinor'] ?? null,
                'meter_policy_ref' => ($term['meterPolicyRef'] ?? null)?->key(),
                'params_json' => isset($term['params']) ? CanonicalJson::encodeStoredObject((object) $term['params']) : null,
                'schema_version' => $term['schemaVersion'] ?? null,
                'override_policy' => ($term['overridePolicy'] ?? OverridePolicy::Forbidden)->value,
                'origin_version_id' => $id,
            ];
        }

        $database = $this->connection();
        $database->transaction(function () use ($database, $spaceId, $planId, $version, $baseVersionId, $id, $rows): void {
            // Keep the space-before-version lock order when the insert checks its base.
            $database->table('trf_spaces')->where('id', $spaceId)->lock('for key share')->first(['id']);
            $database->table('trf_plan_versions')->insert([
                'space_id' => $spaceId,
                'id' => $id,
                'plan_id' => $planId,
                'version' => $version,
                'base_version_id' => $baseVersionId,
            ]);
            $this->insertTerms($database, $rows);
        });

        return $id;
    }

    /**
     * @internal Call within the transaction that owns the version write.
     *
     * @param  list<array<string, int|string|null>>  $rows
     */
    public function insertTerms(PostgresConnection $database, array $rows): void
    {
        // Keep even full batches well below PostgreSQL's 65,535 bound parameters.
        foreach (array_chunk($rows, 1000) as $batch) {
            $database->table('trf_plan_terms')->insert($batch);
        }
    }

    /**
     * @internal
     *
     * @param  array<string, mixed>|Closure(PostgresConnection, bool): (array<string, mixed>|null)  $input
     * @param  callable(PostgresConnection, int, string): (string|array{ref: string, body: array<string, mixed>})  $write
     */
    public function mutate(
        string $spaceId,
        AdminProof $adminProof,
        string $action,
        string $resource,
        string $operationKey,
        int $expectedRevision,
        array|Closure $input,
        callable $write,
    ): CatalogResult {
        try {
            $receipt = $this->command($spaceId, $adminProof, $action, $resource, $operationKey, $expectedRevision, $input, $write);
        } catch (CatalogRejection $rejection) {
            return new CatalogResult(rejection: $rejection->getMessage());
        }

        if ($receipt->resultCode !== CommandResultCode::Succeeded) {
            $reason = $receipt->resultBody['reason'] ?? null;

            return new CatalogResult(rejection: is_string($reason) ? $reason : $receipt->resultCode->value);
        }

        return new CatalogResult($receipt->resultRef, $receipt->policyEpoch, $receipt->recordedAt);
    }

    /**
     * @internal A validated policy command takes the same fence and epoch as catalog mutations.
     *
     * @param  array<string, mixed>|Closure(PostgresConnection, bool): (array<string, mixed>|null)  $input
     * @param  callable(PostgresConnection, int, string): (string|array{ref: string, body: array<string, mixed>})  $write
     */
    public function command(
        string $spaceId,
        AdminProof $adminProof,
        string $action,
        string $resource,
        string $operationKey,
        int $expectedRevision,
        array|Closure $input,
        callable $write,
    ): CommandReceipt {
        if ($operationKey === '' || $resource === '' || $expectedRevision < 0) {
            throw new InvalidArgumentException('Policy mutations need a resource, operation key and nonnegative expected revision.');
        }

        $suppliedSpace = $spaceId;
        $suppliedResource = $resource;
        $spaceId = Ref::normalizeId($spaceId);
        $resource = Ref::normalizeId($resource);
        $operationKey = Ref::normalizeId($operationKey);
        $database = $this->connection();
        if (! $database->table('trf_spaces')->useWritePdo()->where('id', $spaceId)->exists()) {
            throw new CatalogRejection('space_unavailable');
        }
        if ($adminProof->spaceId !== $spaceId || $adminProof->action !== $action
            || $adminProof->resource !== $resource || $adminProof->operationKey !== $operationKey) {
            throw new CatalogRejection('invalid_admin_proof');
        }

        $deferred = $input instanceof Closure;
        $readInput = $deferred ? $input : static fn (): array => $input;
        if ($deferred) {
            // The journal can replay a final outcome after its draft has been deleted.
            $this->checkProofExpiry($database, $adminProof);
        } else {
            $this->authorize($database, $adminProof, $expectedRevision, $input);
        }
        $identity = new CommandIdentity(
            new Ref('tariffler', 'space', $spaceId), $adminProof->source, $action, $operationKey, $adminProof->inputDigest,
        );
        $legacyDigest = static function (string $recordedKey, string $recordedSourceKey) use (
            $readInput, $database, $adminProof, $suppliedSpace, $action, $suppliedResource, $expectedRevision,
        ): ?string {
            $payload = $readInput($database, false);

            return $payload === null ? null : AdminProof::legacyDigest(
                $adminProof->actor, $recordedSourceKey, $suppliedSpace, $action, $suppliedResource, $recordedKey, $expectedRevision, $payload,
            );
        };

        $receipt = $this->journal->runCatalog($identity, function (PostgresConnection $connection) use (
            $spaceId, $adminProof, $expectedRevision, $readInput, $write, $deferred,
        ): CommandEffect {
            // NO KEY UPDATE serializes policy writers without upgrading the FK's key-share lock.
            $connection->table('trf_spaces')->where('id', $spaceId)->lock('for no key update')->first(['id']);
            $payload = $readInput($connection, true) ?? throw new CatalogRejection('stale_revision');
            $this->authorize($connection, $adminProof, $expectedRevision, $payload);

            // The draft token remains available on success. A rejected draft can be deleted independently.
            $replayInput = $deferred ? ['authorized_input' => $payload] : [];
            try {
                return $connection->transaction(function () use ($connection, $spaceId, $write): CommandEffect {
                    $spaces = $connection->getQueryGrammar()->wrapTable('trf_spaces');
                    /** @var object{policy_epoch: int|string, recorded_at: string} $position */
                    $position = $connection->selectOne(<<<SQL
                        UPDATE $spaces SET policy_epoch = policy_epoch + 1,
                            last_policy_recorded_at = greatest(clock_timestamp(), last_policy_recorded_at + interval '1 microsecond')
                        WHERE id = ?
                        RETURNING policy_epoch, to_char(last_policy_recorded_at AT TIME ZONE 'UTC', ?) AS recorded_at
                        SQL, [$spaceId, CommandJournal::UTC_FORMAT], false);
                    $epoch = (int) $position->policy_epoch;
                    $result = $write($connection, $epoch, $position->recorded_at);

                    return new CommandEffect(
                        ref: is_string($result) ? $result : $result['ref'],
                        body: is_string($result) ? [] : $result['body'],
                        policyEpoch: $epoch,
                        recordedAt: new DateTimeImmutable($position->recorded_at),
                    );
                });
            } catch (CatalogRejection $rejection) {
                return new CommandEffect(CommandResultCode::Rejected, body: ['reason' => $rejection->getMessage(), ...$replayInput]);
            } catch (QueryException $exception) {
                if (! CommandJournal::hasSqlState($exception, '23P01')) {
                    throw $exception;
                }

                return new CommandEffect(CommandResultCode::Rejected, body: ['reason' => 'overlapping_segments', ...$replayInput]);
            }
        }, $legacyDigest);
        if ($receipt->replayed || $receipt->resultCode === CommandResultCode::IdempotencyConflict) {
            /** @var array<string, mixed>|null $payload */
            $payload = $receipt->resultBody['authorized_input'] ?? $readInput($database, false);
            if ($payload !== null) {
                $this->authorize($database, $adminProof, $expectedRevision, $payload);
            } else {
                $this->checkProofExpiry($database, $adminProof);
                if ($receipt->replayed) {
                    throw new CatalogRejection('stale_revision');
                }
            }
        }

        return $receipt;
    }

    /** @param array<string, mixed> $payload */
    private function authorize(PostgresConnection $database, AdminProof $proof, int $expectedRevision, array $payload): void
    {
        $digest = AdminProof::digest(
            $proof->actor, $proof->source, $proof->spaceId, $proof->action, $proof->resource, $proof->operationKey,
            $expectedRevision, $payload,
        );
        if (! hash_equals($digest, $proof->inputDigest)) {
            throw new CatalogRejection('invalid_admin_proof');
        }
        $this->checkProofExpiry($database, $proof);
    }

    private function checkProofExpiry(PostgresConnection $database, AdminProof $proof): void
    {
        if ($proof->validUntil <= CommandJournal::now($database)) {
            throw new CatalogRejection('invalid_admin_proof');
        }
    }

    /**
     * @internal
     *
     * @return VersionRow|null
     */
    public function version(PostgresConnection $database, string $spaceId, string $id, bool $lock = false): ?stdClass
    {
        $query = $database->table('trf_plan_versions')->where('space_id', $spaceId)->where('id', $id)->useWritePdo();
        if ($lock) {
            $query->lockForUpdate();
        }

        /** @var (object{id: string, state: string, draft_revision: int|string, draft_token: string,
         *     base_version_id: ?string, terms_digest: ?string}&stdClass)|null $row
         */
        $row = $query->first();
        if ($row !== null) {
            $row->draft_revision = (int) $row->draft_revision;
        }

        /** @var VersionRow|null $row */
        return $row;
    }

    /**
     * @internal
     *
     * @return list<TermRow>
     */
    public function termRows(PostgresConnection $database, string $spaceId, string $versionId, ?string $featureKey = null): array
    {
        $query = $database->table('trf_plan_terms AS t')
            ->join('trf_features AS f', fn (JoinClause $join) => $join->on('t.space_id', 'f.space_id')->on('t.feature_id', 'f.id'))
            ->where('t.space_id', $spaceId)->where('t.version_id', $versionId)->useWritePdo();
        if ($featureKey !== null) {
            $query->where('t.feature_key', $featureKey);
        }

        /** @var list<TermRow> */
        return $query->get(['t.*', 'f.definition_version', 'f.kind', 'f.handler_id', 'f.handler_version', 'f.config_schema_version'])->all();
    }

    /**
     * @internal
     *
     * @param  TermRow  $row
     */
    public function termView(stdClass $row): PlanTermView
    {
        /** @var array<string, mixed> $params */
        $params = $row->params_json === null ? [] : (array) CanonicalJson::decodeStoredObject($row->params_json);

        return new PlanTermView(
            $row->id, $row->feature_key, $row->feature_id, (int) $row->definition_version, FeatureKind::from($row->kind),
            RuleState::from($row->rule_state), $row->limit_minor, OverridePolicy::from($row->override_policy),
            $row->origin_version_id, $row->handler_id, $row->handler_version, $row->schema_version ?? $row->config_schema_version,
            $params, Ref::fromKey($row->meter_policy_ref),
        );
    }

    /** @return array<array-key, PlanTermView> */
    public function terms(string $spaceId, string $versionId): array
    {
        $database = $this->connection();
        $version = $this->version($database, $spaceId, $versionId);
        if ($version === null || $version->state === 'draft') {
            return [];
        }

        $terms = [];
        foreach ($this->termRows($database, $spaceId, $versionId) as $row) {
            $terms[$row->feature_key] = $this->termView($row);
        }

        return $terms;
    }

    public function epochAt(string $spaceId, DateTimeImmutable $knownAt, ?PostgresConnection $database = null): int
    {
        /** @var int|string|null $epoch */
        $epoch = ($database ?? $this->connection())->table('trf_commands')->useWritePdo()
            ->where('space_id', $spaceId)->whereNotNull('policy_epoch')
            ->where('recorded_at', '<=', self::timestamp($knownAt))
            ->orderByDesc('recorded_at')->orderByDesc('policy_epoch')->value('policy_epoch');

        return (int) $epoch;
    }

    /** @return list<AssignmentRow> */
    public function assignmentsAt(
        string $spaceId,
        Ref $subject,
        ?string $context,
        DateTimeImmutable $effectiveAt,
        int $knownEpoch,
        ?PostgresConnection $database = null,
        bool $includeFallback = false,
    ): array {
        $query = ($database ?? $this->connection())->table('trf_assignment_revisions')->useWritePdo()
            ->where('space_id', $spaceId);
        /** @var array<AssignmentRow> $rows */
        $rows = RefKey::where(RefKey::whereContext($query, $context, $includeFallback), 'subject_key', $subject)
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [self::timestamp($effectiveAt), $knownEpoch])
            ->orderBy('priority')->orderBy('id')->get()->all();

        return array_values($rows);
    }

    /** @return list<stdClass> */
    public function localBlocksAt(
        string $spaceId,
        Ref $subject,
        ?string $context,
        string $featureKey,
        DateTimeImmutable $effectiveAt,
        int $knownEpoch,
        ?PostgresConnection $database = null,
    ): array {
        $query = ($database ?? $this->connection())->table('trf_overrides AS o')->useWritePdo()
            ->join('trf_features AS f', fn (JoinClause $join) => $join->on('o.space_id', 'f.space_id')->on('o.feature_id', 'f.id'))
            ->where('o.space_id', $spaceId)
            ->where('f.feature_key', $featureKey)->where('o.action', 'local_block');
        $rows = RefKey::where(RefKey::whereContext($query, $context), 'target_key', $subject)
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [self::timestamp($effectiveAt), $knownEpoch])
            ->orderBy('o.priority')->orderBy('o.id')->get(['o.*'])->all();

        return array_values($rows);
    }

    /**
     * @internal
     *
     * @param  'trf_assignment_revisions'|'trf_overrides'  $table
     * @param  array<string, int|string|null>  $fields  Fields of the replacement segment.
     */
    public function replaceSegments(
        PostgresConnection $database,
        string $table,
        string $spaceId,
        string $key,
        int $expectedRevision,
        array $fields,
        string $valid,
        int $epoch,
        string $recordedAt,
    ): string {
        $keyColumn = $table === 'trf_assignment_revisions' ? 'assignment_id' : 'override_key';
        if ($keyColumn === 'override_key') {
            $key = $this->overrideKey($database, $spaceId, $key);
        }
        $revision = $this->reviseSegments($database, $table, $spaceId, $keyColumn, $key, $expectedRevision, $valid, $epoch, $recordedAt);
        $this->checkLegacySegmentOverlap($database, $table, $spaceId, $fields, $valid, $epoch);

        $id = (string) Str::uuid();
        $database->table($table)->insert([
            'space_id' => $spaceId,
            'id' => $id,
            $keyColumn => $key,
            'revision' => $revision,
            'segment' => 1,
            'valid' => $valid,
            'known' => "[$epoch,)",
            'recorded_at' => $recordedAt,
            ...$fields,
        ]);

        return $id;
    }

    /**
     * Called under the space write fence after the previous segments for this key have been closed.
     *
     * @param  'trf_assignment_revisions'|'trf_overrides'  $table
     * @param  array<string, int|string|null>  $fields
     */
    private function checkLegacySegmentOverlap(
        PostgresConnection $database,
        string $table,
        string $spaceId,
        array $fields,
        string $valid,
        int $epoch,
    ): void {
        $assignment = $table === 'trf_assignment_revisions';
        $refKey = $fields[$assignment ? 'subject_ref' : 'target_ref'];
        $ref = Ref::fromKey(is_string($refKey) ? $refKey : null);
        $context = is_string($fields['service_context']) ? $fields['service_context'] : null;
        if ($ref === null || (! Ref::isUuid($ref->externalId) && ($context === null || ! Ref::isUuid($context)))) {
            return;
        }

        // The existing exclusion compares stored text, including pre-normalization UUID spelling.
        $query = $database->table($table)->useWritePdo()->where('space_id', $spaceId)
            ->whereRaw('valid && ?::tstzrange AND known @> ?::bigint', [$valid, $epoch]);
        RefKey::where(RefKey::whereContext($query, $context), $assignment ? 'subject_key' : 'target_key', $ref);
        if ($assignment) {
            $query->where('slot', $fields['slot']);
        } else {
            $slot = $fields['action'] === 'local_block' ? 'local_block' : $fields['action'].':'.$fields['assignment_id'];
            $query->where('slot', $slot)->where('feature_id', $fields['feature_id'])->where('priority', $fields['priority']);
        }
        if ($query->exists()) {
            throw new CatalogRejection('overlapping_segments');
        }
    }

    /**
     * @internal
     *
     * @param  'trf_assignment_revisions'|'trf_overrides'  $table
     * @param  array{valid: string, reason: string, evidence_ref: Ref}  $input
     * @return array{ref: string, body: array<string, mixed>}
     */
    public function revokeSegments(
        PostgresConnection $database,
        string $table,
        string $spaceId,
        string $key,
        int $expectedRevision,
        array $input,
        Ref $actor,
        int $epoch,
        string $recordedAt,
    ): array {
        $keyColumn = $table === 'trf_assignment_revisions' ? 'assignment_id' : 'override_key';
        if ($keyColumn === 'override_key') {
            $key = $this->overrideKey($database, $spaceId, $key);
        }
        $revision = $this->reviseSegments($database, $table, $spaceId, $keyColumn, $key, $expectedRevision, $input['valid'], $epoch, $recordedAt);
        $affected = $database->table($table)->where('space_id', $spaceId)->where($keyColumn, $key)
            ->whereRaw('upper(known) = ?::bigint AND valid && ?::tstzrange', [$epoch, $input['valid']])
            ->orderBy('id')->pluck('id')->all();
        if ($affected === []) {
            throw new CatalogRejection('segments_unavailable');
        }

        return ['ref' => $key, 'body' => [
            ...$input,
            'actor_ref' => $actor,
            'revision' => $revision,
            'replaced_segment_ids' => $affected,
        ]];
    }

    private function overrideKey(PostgresConnection $database, string $spaceId, string $key): string
    {
        if (! Ref::isUuid($key)) {
            return $key;
        }
        $query = $database->table('trf_overrides')->useWritePdo()->where('space_id', $spaceId);
        /** @var list<string> $matches */
        $matches = RefKey::whereId($query, 'override_key', $key)->distinct()->limit(2)->pluck('override_key')->values()->all();
        if (count($matches) > 1) {
            throw new CatalogRejection('ambiguous_override_key');
        }

        return $matches[0] ?? $key;
    }

    /**
     * @internal
     *
     * @return array{valid: string, reason: string, evidence_ref: Ref}
     */
    public static function revocationInput(DateTimeImmutable $from, ?DateTimeImmutable $until, string $reason, Ref $evidence): array
    {
        if (trim($reason) === '') {
            throw new InvalidArgumentException('Revocation requires a reason.');
        }

        return ['valid' => self::validRange($from, $until), 'reason' => $reason, 'evidence_ref' => $evidence];
    }

    /**
     * @param  'trf_assignment_revisions'|'trf_overrides'  $table
     * @param  'assignment_id'|'override_key'  $keyColumn
     */
    private function reviseSegments(
        PostgresConnection $database,
        string $table,
        string $spaceId,
        string $keyColumn,
        string $key,
        int $expectedRevision,
        string $valid,
        int $epoch,
        string $recordedAt,
    ): int {
        // A full revocation can advance the revision without leaving any visible rows.
        /** @var int|string|null $latest */
        $latest = $database->table($table)->where('space_id', $spaceId)->where($keyColumn, $key)
            ->max($database->raw('greatest(revision, closed_by_revision)'));
        if ((int) $latest !== $expectedRevision) {
            throw new CatalogRejection('stale_revision');
        }

        $revision = $expectedRevision + 1;
        $grammar = $database->getQueryGrammar();
        $relation = $grammar->wrapTable($table);
        $database->update(
            "UPDATE $relation SET known = int8range(lower(known), ?::bigint, '[)'), closed_by_revision = ?
             WHERE space_id = ? AND $keyColumn = ? AND upper_inf(known)",
            [$epoch, $revision, $spaceId, $key],
        );

        $columns = self::SEGMENT_FIELDS[$table];
        $database->insert(
            "INSERT INTO $relation (space_id, id, $keyColumn, revision, segment, valid, known, recorded_at, $columns)
             SELECT space_id, gen_random_uuid(), $keyColumn, ?,
                 row_number() OVER (ORDER BY lower(remainder.valid), id) + 1,
                 remainder.valid, int8range(?::bigint, NULL, '[)'), ?, $columns
             FROM $relation
             CROSS JOIN LATERAL unnest(tstzmultirange($relation.valid) - tstzmultirange(?::tstzrange)) AS remainder(valid)
             WHERE space_id = ? AND $keyColumn = ? AND upper(known) = ?::bigint",
            [$revision, $epoch, $recordedAt, $valid, $spaceId, $key, $epoch],
        );

        return $revision;
    }

    /** @internal */
    public static function timestamp(DateTimeImmutable $value): string
    {
        return $value->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s.u\Z');
    }

    /** @internal */
    public static function validRange(DateTimeImmutable $from, ?DateTimeImmutable $until): string
    {
        if ($until !== null && $from >= $until) {
            throw new InvalidArgumentException('The valid range must be nonempty.');
        }

        return '['.self::timestamp($from).','.($until === null ? '' : self::timestamp($until)).')';
    }
}
