<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Collection;
use Illuminate\Support\Str;
use stdClass;
use Tariffler\Core\Access\PolicyView;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;

/**
 * @phpstan-type EdgeRow stdClass&object{id: string, coverage_key: string, sponsor_assignment_id: string, from_ref: string, beneficiary_ref: string,
 *     service_context: ?string, feature_selector: string, priority: int, delegable: bool, included_basis_ref: ?string,
 *     overage_basis_ref: ?string, payer_ref: ?string, relationship_key: string}
 */
final class CoverageStore
{
    private const array EDGE_FIELDS = [
        'sponsor_assignment_id', 'from_ref', 'beneficiary_ref', 'service_context', 'feature_selector', 'mode',
        'priority', 'delegable', 'included_basis_ref', 'overage_basis_ref', 'payer_ref', 'relationship_evidence',
    ];

    /** @return list<EdgeRow> */
    public function incoming(PolicyView $policy, AccessQuery $query, Ref $beneficiary, ?string $assignment = null): array
    {
        $edges = $policy->table('trf_coverages')->where('beneficiary_ref', $beneficiary->key())
            ->whereIn('feature_selector', ['*', $query->featureKey])
            ->whereRaw('valid @> ?::timestamptz AND known @> ?::bigint', [
                CatalogStore::timestamp($policy->effectiveAt), $policy->knownEpoch,
            ])->where(function (Builder $contexts) use ($query): void {
                $contexts->whereNull('service_context');
                if ($query->serviceContext !== null) {
                    $contexts->orWhere('service_context', $query->serviceContext);
                }
            });
        if ($assignment !== null) {
            $edges->where('sponsor_assignment_id', $assignment);
        }
        /** @var list<EdgeRow> $rows */
        $rows = $edges->select('*')->selectRaw('relationship_evidence::text AS relationship_key')
            ->orderBy('coverage_key')->get()->values()->all();

        return $rows;
    }

    public function replace(
        PostgresConnection $database,
        string $spaceId,
        string $key,
        int $expectedRevision,
        CoverageEdge $edge,
        CoveragePeriod $period,
        int $epoch,
        string $recordedAt,
    ): string {
        $segments = $database->table('trf_coverages')->where('space_id', $spaceId)->where('coverage_key', $key);
        /** @var int|string|null $latest */
        $latest = (clone $segments)->max('revision');
        if ((int) $latest !== $expectedRevision) {
            throw new CatalogRejection('stale_revision');
        }
        if (! $database->table('trf_assignments')->where('space_id', $spaceId)->where('id', $edge->assignmentId)->exists()) {
            throw new CatalogRejection('assignment_unavailable');
        }
        if ($this->wouldCycle($database, $spaceId, $key, $edge, $period)) {
            throw new CatalogRejection('coverage_cycle');
        }
        if (! $this->canDelegate($database, $spaceId, $key, $edge, $period)) {
            throw new CatalogRejection('delegation_unavailable');
        }

        $revision = $expectedRevision + 1;
        $id = (string) Str::uuid();
        $common = [
            'space_id' => $spaceId, 'coverage_key' => $key, 'revision' => $revision,
            'known' => "[$epoch,)", 'recorded_at' => $recordedAt,
        ];
        $coverage = $database->getQueryGrammar()->wrapTable('trf_coverages');
        $database->update(
            "UPDATE $coverage SET known = int8range(lower(known), ?::bigint, '[)')
                WHERE space_id = ? AND coverage_key = ? AND upper_inf(known)",
            [$epoch, $spaceId, $key],
        );
        $this->carryRemainders($database, $segments, $period, $epoch, $common);
        $database->table('trf_coverages')->insert([
            ...$common, ...$edge->fields(), 'id' => $id, 'segment' => 1, 'valid' => $period->range,
        ]);

        return $id;
    }

    private function wouldCycle(PostgresConnection $database, string $spaceId, string $key, CoverageEdge $edge, CoveragePeriod $period): bool
    {
        $coverage = $database->getQueryGrammar()->wrapTable('trf_coverages');

        // Only windows in which all links coexist can form a cycle.
        return (bool) $database->scalar(<<<SQL
            WITH RECURSIVE reachable(node, active_range) AS (
                VALUES (?::jsonb, ?::tstzrange)
                UNION
                SELECT edge.beneficiary_ref, edge.valid * path.active_range
                FROM reachable path
                JOIN $coverage edge ON edge.from_ref = path.node AND edge.valid && path.active_range
                WHERE edge.space_id = ? AND edge.coverage_key <> ? AND upper_inf(edge.known)
            )
            SELECT EXISTS (SELECT FROM reachable WHERE node = ?::jsonb)
            SQL, [$edge->beneficiary->key(), $period->range, $spaceId, $key, $edge->from->key()], false);
    }

    private function canDelegate(PostgresConnection $database, string $spaceId, string $key, CoverageEdge $edge, CoveragePeriod $period): bool
    {
        $grammar = $database->getQueryGrammar();
        $coverage = $grammar->wrapTable('trf_coverages');
        $assignments = $grammar->wrapTable('trf_assignment_revisions');

        // Each part of the new edge's window needs a delegable path with at least its scope.
        return (bool) $database->scalar(<<<SQL
            WITH RECURSIVE upstream(node, active_range) AS (
                VALUES (?::jsonb, ?::tstzrange)
                UNION
                SELECT edge.from_ref, edge.valid * path.active_range
                FROM upstream path
                JOIN $coverage edge ON edge.beneficiary_ref = path.node AND edge.valid && path.active_range
                WHERE edge.space_id = ? AND edge.coverage_key <> ? AND upper_inf(edge.known)
                    AND edge.sponsor_assignment_id = ? AND edge.delegable
                    AND (edge.service_context IS NULL OR edge.service_context = ?)
                    AND (edge.feature_selector = '*' OR edge.feature_selector = ?)
            )
            SELECT coalesce(range_agg(assignment.valid * path.active_range) @> ?::tstzrange, false)
            FROM upstream path
            JOIN $assignments assignment ON assignment.valid && path.active_range
                AND (assignment.subject_ref = path.node OR (
                    assignment.subject_ref->>'namespace' = path.node->>'namespace'
                    AND assignment.subject_ref->>'type' = path.node->>'type'
                    AND path.node->>'external_id' ~ '^[0-9a-f]{8}(-[0-9a-f]{4}){3}-[0-9a-f]{12}$'
                    AND lower(assignment.subject_ref->>'external_id') = path.node->>'external_id'
                ))
            WHERE assignment.space_id = ? AND assignment.assignment_id = ? AND upper_inf(assignment.known)
                AND (assignment.service_context IS NULL OR lower(assignment.service_context) = ?
                    OR assignment.service_context = ?)
            SQL, [
            $edge->from->key(), $period->range, $spaceId, $key, $edge->assignmentId, $edge->serviceContext,
            $edge->featureSelector, $period->range, $spaceId, $edge->assignmentId,
            $edge->serviceContext !== null && Ref::isUuid($edge->serviceContext) ? $edge->serviceContext : null,
            $edge->serviceContext,
        ], false);
    }

    /** @param array<string, int|string> $common */
    private function carryRemainders(PostgresConnection $database, Builder $segments, CoveragePeriod $period, int $epoch, array $common): void
    {
        $closed = (clone $segments)->whereRaw('upper(known) = ?::bigint', [$epoch]);
        $ordinal = 1;
        $closed->select('id')->chunkById(500, function (Collection $chunk) use ($database, $closed, $period, $common, &$ordinal): void {
            $fields = (clone $closed)->whereIn('id', $chunk->pluck('id'))->select(self::EDGE_FIELDS)
                ->selectRaw('unnest(tstzmultirange(valid) - tstzmultirange(?::tstzrange)) AS remaining_valid', [$period->range])
                ->orderBy('id')->get();
            foreach ($fields->chunk(500) as $part) {
                $rows = [];
                foreach ($part as $row) {
                    /** @var array<string, bool|int|string|null> $values */
                    $values = (array) $row;
                    $remaining = $values['remaining_valid'];
                    unset($values['remaining_valid']);
                    $rows[] = [...$common, ...$values, 'id' => (string) Str::uuid(), 'segment' => ++$ordinal, 'valid' => $remaining];
                }
                $database->table('trf_coverages')->insert($rows);
            }
        });
    }
}
