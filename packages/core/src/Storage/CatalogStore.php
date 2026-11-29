<?php

declare(strict_types=1);

namespace Tariffler\Core\Storage;

use Closure;
use DateTimeImmutable;
use DateTimeZone;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\JoinClause;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Config;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\PlanTermView;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;

/**
 * @phpstan-type VersionRow object{id: string, state: string, draft_revision: int, draft_token: string, base_version_id: ?string}&stdClass
 * @phpstan-type TermRow object{
 *     id: string, feature_key: string, feature_id: string, definition_version: int|string, kind: string,
 *     rule_state: string, limit_minor: ?string, override_policy: string, origin_version_id: string,
 *     handler_id: string, handler_version: string, params_json: ?string, schema_version: ?string,
 *     config_schema_version: string, meter_policy_ref: ?string
 * }&stdClass
 */
final class CatalogStore
{
    private const string SQL_UTC_TIMESTAMP_FORMAT = 'YYYY-MM-DD"T"HH24:MI:SS.US"Z"';

    private const array SEGMENT_FIELDS = [
        'trf_assignment_revisions' => 'subject_ref, service_context, slot, plan_version_id, agreement_ref,
            agreement_revision, component_ref, priority, funding_mode, included_basis_ref, overage_basis_ref,
            payer_ref, evidence_ref',
        'trf_overrides' => 'target_ref, service_context, feature_id, priority, assignment_id, action, value,
            authority_ref, evidence_ref',
    ];

    /** @internal */
    public function connection(): PostgresConnection
    {
        $database = DB::connection(CentralConnection::name());
        if (! $database instanceof PostgresConnection) {
            throw new LogicException('Tariffler storage requires PostgreSQL.');
        }

        return $database;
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
     * @param list<array<string, int|string|null>> $rows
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
     * @param  array<string, mixed>|Closure(PostgresConnection): array<string, mixed>  $input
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
        if ($operationKey === '' || $resource === '' || $expectedRevision < 0) {
            throw new InvalidArgumentException('Catalog mutations need a resource, operation key and nonnegative expected revision.');
        }

        $database = $this->connection();
        try {
            return $database->transaction(function () use (
                $database, $spaceId, $adminProof, $action, $resource, $operationKey, $expectedRevision, $input, $write,
            ): CatalogResult {
                $timeout = Config::integer('tariffler.lock_timeout_ms', 2000);
                if ($timeout < 1) {
                    throw new InvalidArgumentException('Tariffler lock timeout must be positive.');
                }
                $previousTimeout = $database->transactionLevel() > 1
                    ? $database->scalar("SELECT current_setting('lock_timeout')", [], false)
                    : null;
                $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$timeout.'ms'], false);
                $space = $database->table('trf_spaces')->where('id', $spaceId)->lockForUpdate()->first();
                if ($space === null) {
                    throw new CatalogRejection('space_unavailable');
                }

                if ($adminProof->spaceId !== $spaceId || $adminProof->action !== $action
                    || $adminProof->resource !== $resource || $adminProof->operationKey !== $operationKey) {
                    throw new CatalogRejection('invalid_admin_proof');
                }

                $digest = AdminProof::digest(
                    $adminProof->actor, $adminProof->source, $spaceId, $action, $resource, $operationKey, $expectedRevision,
                    $input instanceof Closure ? $input($database) : $input,
                );
                /** @var string $now */
                $now = $database->scalar(
                    "SELECT to_char(clock_timestamp() AT TIME ZONE 'UTC', ?)",
                    [self::SQL_UTC_TIMESTAMP_FORMAT],
                    false,
                );
                if (! hash_equals($digest, $adminProof->inputDigest) || $adminProof->validUntil <= new DateTimeImmutable($now)) {
                    throw new CatalogRejection('invalid_admin_proof');
                }

                $grammar = $database->getQueryGrammar();
                $spaces = $grammar->wrapTable('trf_spaces');
                /** @var object{policy_epoch: int|string, recorded_at: string} $position */
                $position = $database->selectOne(<<<SQL
                    UPDATE $spaces SET policy_epoch = policy_epoch + 1,
                        last_policy_recorded_at = greatest(clock_timestamp(), last_policy_recorded_at + interval '1 microsecond')
                    WHERE id = ?
                    RETURNING policy_epoch, to_char(last_policy_recorded_at AT TIME ZONE 'UTC', ?) AS recorded_at
                    SQL, [$spaceId, self::SQL_UTC_TIMESTAMP_FORMAT], false);
                $epoch = (int) $position->policy_epoch;
                $recordedAt = $position->recorded_at;
                $result = $write($database, $epoch, $recordedAt);
                $resultRef = is_string($result) ? $result : $result['ref'];
                $resultBody = is_string($result) ? '{}' : CanonicalJson::encode((object) $result['body']);

                // E1.2 stores the committed policy position. The public replay protocol is owned by CommandJournal.
                $commands = $grammar->wrapTable('trf_commands');
                $insert = $database->affectingStatement(<<<SQL
                    INSERT INTO $commands (space_id, source_ref, command_kind, operation_key, input_digest,
                        result_code, result_ref, result_body, recorded_at, policy_epoch)
                    VALUES (?, ?, ?, ?, ?, 'succeeded', ?, ?, ?, ?)
                    ON CONFLICT (space_id, source_key, command_kind, operation_key) DO NOTHING
                    SQL, [
                    $spaceId, $adminProof->source->key(), $action, $operationKey, $digest,
                    $resultRef, $resultBody, $recordedAt, $epoch,
                ]);
                if ($insert === 0) {
                    throw new CatalogRejection('operation_key_used');
                }

                // A nested success keeps SET LOCAL changes. A rollback to the savepoint restores them.
                if ($previousTimeout !== null) {
                    $database->selectOne("SELECT set_config('lock_timeout', ?, true)", [$previousTimeout], false);
                }

                return new CatalogResult($resultRef, $epoch, new DateTimeImmutable($recordedAt)->setTimezone(new DateTimeZone('UTC')));
            });
        } catch (CatalogRejection $rejection) {
            return new CatalogResult(rejection: $rejection->getMessage());
        } catch (QueryException $exception) {
            if ($exception->getCode() === '23P01') {
                return new CatalogResult(rejection: 'overlapping_segments');
            }

            throw $exception;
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

        /** @var (object{id: string, state: string, draft_revision: int|string, draft_token: string, base_version_id: ?string}&stdClass)|null $row */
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
    public function termRows(PostgresConnection $database, string $spaceId, string $versionId): array
    {
        /** @var list<TermRow> */
        return $database->table('trf_plan_terms AS t')
            ->join('trf_features AS f', fn (JoinClause $join) => $join->on('t.space_id', 'f.space_id')->on('t.feature_id', 'f.id'))
            ->where('t.space_id', $spaceId)->where('t.version_id', $versionId)->useWritePdo()
            ->get(['t.*', 'f.definition_version', 'f.kind', 'f.handler_id', 'f.handler_version', 'f.config_schema_version'])
            ->all();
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
        /** @var object{namespace: string, type: string, external_id: string}|null $meterRef */
        $meterRef = $row->meter_policy_ref === null ? null : json_decode($row->meter_policy_ref, flags: JSON_THROW_ON_ERROR);

        return new PlanTermView(
            $row->id, $row->feature_key, $row->feature_id, (int) $row->definition_version, FeatureKind::from($row->kind),
            RuleState::from($row->rule_state), $row->limit_minor, OverridePolicy::from($row->override_policy),
            $row->origin_version_id, $row->handler_id, $row->handler_version, $row->schema_version ?? $row->config_schema_version,
            $params, $meterRef === null ? null : new Ref($meterRef->namespace, $meterRef->type, $meterRef->external_id),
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

    public function epochAt(string $spaceId, DateTimeImmutable $knownAt): int
    {
        /** @var int|string|null $epoch */
        $epoch = $this->connection()->table('trf_commands')->useWritePdo()
            ->where('space_id', $spaceId)->whereNotNull('policy_epoch')
            ->where('recorded_at', '<=', self::timestamp($knownAt))
            ->orderByDesc('recorded_at')->orderByDesc('policy_epoch')->value('policy_epoch');

        return (int) $epoch;
    }

    /** @return list<stdClass> */
    public function assignmentsAt(string $spaceId, Ref $subject, ?string $context, DateTimeImmutable $effectiveAt, int $knownEpoch): array
    {
        $rows = $this->connection()->table('trf_assignment_revisions')->useWritePdo()
            ->where('space_id', $spaceId)->where('context_key', $context ?? '')
            ->whereRaw('subject_key = (?::jsonb)::text', [$subject->key()])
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
    ): array {
        $rows = $this->connection()->table('trf_overrides AS o')->useWritePdo()
            ->join('trf_features AS f', fn (JoinClause $join) => $join->on('o.space_id', 'f.space_id')->on('o.feature_id', 'f.id'))
            ->where('o.space_id', $spaceId)->where('o.context_key', $context ?? '')
            ->where('f.feature_key', $featureKey)->where('o.action', 'local_block')
            ->whereRaw('target_key = (?::jsonb)::text', [$subject->key()])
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
        $revision = $this->reviseSegments($database, $table, $spaceId, $keyColumn, $key, $expectedRevision, $valid, $epoch, $recordedAt);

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
