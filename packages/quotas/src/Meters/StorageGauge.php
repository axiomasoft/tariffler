<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Meters;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Data\WindowSealResult;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageRevisions;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\SettleUsage;

/**
 * @phpstan-import-type Window from UsageStore
 * @phpstan-import-type Revision from UsageRevisions
 *
 * @phpstan-type Binding object{meter_id: string, source_ref: string, basis_ref: string, metric: string, pending_input_windows: string}
 * @phpstan-type Sample object{id: string, sample_key: string, event_at: string, state: string, byte_level: ?numeric-string,
 *     digest: string, revision: int, input_partition: string, source_seq: numeric-string, observation_seq: numeric-string}
 * @phpstan-type Measurement array{byte_seconds: numeric-string, time_weighted_avg: numeric-string, peak: numeric-string, latest: numeric-string}
 */
final readonly class StorageGauge
{
    public const string AGGREGATE = 'aggregate_gauge';

    public function __construct(
        private StreamStore $streams,
        private UsageStore $usage,
        private UsageRevisions $revisions,
        private AuthorityVerifier $verifier,
        private SettleUsage $settle,
        private CorrectUsage $correct,
    ) {}

    /**
     * The host authenticates the input supplier before calling this method.
     * A timestamp correction supplies both the retraction and its replacement.
     * Returns false on an exact replay. An early revision can be retried after its predecessor.
     */
    public function recordGauge(string $space, Ref $source, GaugeSample $sample, ?GaugeSample $replacement = null): bool
    {
        $space = UsageStore::uuid($space);
        $series = $sample->series->key();
        if ($replacement === null ? $sample->correction !== null : (
            $sample->correction === null || $sample->correction->key() !== $replacement->correction?->key()
            || $sample->state !== GaugeSampleState::Retracted || $replacement->revision !== 1
            || $series !== $replacement->series->key() || $sample->sampleKey === $replacement->sampleKey
            || $sample->eventAt == $replacement->eventAt
        )) {
            throw new InvalidArgumentException('A gauge time correction needs a paired retraction and new sample at another instant.');
        }

        return $this->streams->transaction(fn (PostgresConnection $db): bool => $this->recordLocked(
            $db, $space, $series, $source, $replacement === null ? [$sample] : [$sample, $replacement],
        ));
    }

    /** @return array<string, mixed> */
    public static function aggregateInput(AccessQuery $query, string $window, Ref $series, PreapprovedBasis $basis): array
    {
        return UsageStore::context($query) + [
            'window_id' => UsageStore::uuid($window), 'series' => $series, 'approval' => (array) $basis,
        ];
    }

    public function aggregate(CommandIdentity $identity, AccessQuery $query, string $window, Ref $series, PreapprovedBasis $basis): AllocationResult
    {
        $window = UsageStore::uuid($window);
        $proof = $this->usage->authorizeRevision($this->verifier, $identity, $query, self::AGGREGATE, self::aggregateInput($query, $window, $series, $basis));
        if ($proof instanceof CommandReceipt) {
            return new AllocationResult($proof);
        }
        $space = $identity->space->externalId;
        $db = $this->streams->primary();
        $binding = $this->binding($db, $space, $window, $series->key());
        if ($binding === null || Ref::fromKey($binding->source_ref)?->key() !== $identity->source->key()) {
            return new AllocationResult(UsageStore::refused($db, $identity, 'gauge_series_unavailable')->command);
        }
        /** @var Window $bounds */
        $bounds = $this->streams->table($db, 'trf_stream_windows', $space)->where('id', $window)->sole();
        $factId = UsageFact::GAUGE_PREFIX.CanonicalJson::commandDigest([
            $series, $binding->meter_id, $binding->metric, $binding->basis_ref, $window,
        ]);
        $capability = null;
        if ($basis->allowsPostpaidWithoutReservation && ! $basis->requiresHardLimit
            && $this->revisions->revision($db, $space, $identity->source, $factId) === null) {
            $candidate = new UsageFact(
                $identity->source, $factId, null, $binding->meter_id, 'byte', '0',
                new DateTimeImmutable($bounds->starts_at), new DateTimeImmutable($bounds->ends_at), $series,
            );
            $capability = $this->settle->qualifyRecord($db, $space, $basis, $candidate);
        }

        return new AllocationResult($this->usage->runRevision(
            $identity, $query, $proof,
            fn (PostgresConnection $db) => $this->streams->lockSeries($db, $space, [$series->key()]),
            fn (PostgresConnection $db, int $epoch): CommandEffect => $this->aggregateLocked(
                $db, $identity, $query, $bounds, $series, $basis, $factId, $epoch, $capability,
            ),
        ));
    }

    /** @param non-empty-list<GaugeSample> $samples */
    private function recordLocked(PostgresConnection $db, string $space, string $series, Ref $source, array $samples): bool
    {
        $this->streams->lockSeries($db, $space, [$series]);
        $writes = [];
        foreach ($samples as $sample) {
            $position = $sample->position;
            $binding = $this->binding($db, $space, $position->windowId, $series);
            if ($binding === null || Ref::fromKey($binding->source_ref)?->key() !== $source->key()) {
                throw new CatalogRejection('gauge_series_unavailable');
            }
            $chain = $this->samples($db, $space, $series)->where('sample_key', $sample->sampleKey);
            /** @var Sample|null $existing */
            $existing = (clone $chain)->where('revision', $sample->revision)->first();
            if ($existing !== null) {
                if (! hash_equals($existing->digest, $position->digest)) {
                    throw new CatalogRejection('gauge_sample_conflict');
                }

                continue;
            }
            /** @var Sample|null $head */
            $head = $chain->orderByDesc('revision')->first();
            if ($sample->revision !== ($head->revision ?? 0) + 1) {
                throw new CatalogRejection('predecessor_expected');
            }
            if ($head !== null && ($sample->predecessorDigest !== $head->digest || $sample->eventAt != new DateTimeImmutable($head->event_at)
                || $position->partition !== $head->input_partition || bccomp($position->sequence, $head->source_seq, 0) <= 0)) {
                throw new CatalogRejection('gauge_sample_predecessor');
            }
            $writes[] = [$sample, [
                'space_id' => $space, 'id' => (string) Str::uuid(),
                'series_ref' => $series, 'meter_id' => $binding->meter_id, 'sample_key' => $sample->sampleKey,
                'revision' => $sample->revision, 'predecessor_id' => $head->id ?? null, 'predecessor_digest' => $sample->predecessorDigest,
                'input_partition' => $position->partition, 'source_seq' => $position->sequence,
                'observation_seq' => $head->observation_seq ?? $position->sequence,
                'event_at' => CatalogStore::timestamp($sample->eventAt), 'state' => $sample->state->value, 'byte_level' => $sample->byteLevel,
                'correction_ref' => $sample->correction?->key(), 'digest' => $position->digest,
            ]];
        }
        if ($writes === []) {
            return false;
        }
        if (count($writes) !== count($samples)) {
            throw new CatalogRejection('gauge_correction_conflict');
        }
        $origins = array_values(array_unique(array_map(static fn (GaugeSample $sample): string => $sample->position->windowId, $samples)));
        $candidates = $this->candidateWindows($db, $space, $series, $writes);
        $windows = $this->streams->lockWindows($db, $space, array_values(array_unique([...$origins, ...$candidates])));
        $previousDigests = [];
        foreach ($candidates as $id) {
            $previousDigests[$id] = self::timelineDigest($this->timeline($db, $space, $series, $windows[$id]));
        }
        foreach ($writes as [$sample, $row]) {
            $window = $windows[$sample->position->windowId];
            if ($sample->eventAt >= new DateTimeImmutable($window->ends_at)) {
                throw new CatalogRejection('gauge_sample_outside_window');
            }
            $db->table('trf_gauge_samples')->insert($row);
            $this->streams->recordInput($db, $space, $window, $source, $sample->position, 'gauge', sample: $row['id']);
        }
        $affected = $origins;
        foreach ($candidates as $id) {
            $digest = self::timelineDigest($this->timeline($db, $space, $series, $windows[$id]));
            if ($digest === $previousDigests[$id]) {
                continue;
            }
            $affected[] = $id;
            $binding = $this->binding($db, $space, $id, $series) ?? throw new LogicException('A locked gauge window lost its series.');
            /** @var list<string> $pending */
            $pending = json_decode($binding->pending_input_windows, flags: JSON_THROW_ON_ERROR);
            $pending = array_values(array_unique([...$pending, ...$origins]));
            sort($pending, SORT_STRING);
            $this->links($db, $space, $id, $series)->update([
                'dirty' => true, 'pending_input_windows' => CanonicalJson::encode($pending),
                'revision_digest' => $digest,
            ]);
            $this->streams->refreshWindowSeries($db, $space, $id);
        }
        $this->usage->reopenWindows($db, $space, array_values(array_intersect_key($windows, array_flip($affected))));

        return true;
    }

    /**
     * @param  non-empty-list<array{GaugeSample, array{observation_seq: numeric-string}}>  $writes
     * @return list<string>
     */
    private function candidateWindows(PostgresConnection $db, string $space, string $series, array $writes): array
    {
        $bound = $this->streams->table($db, 'trf_window_series', $space)->where('series_ref', $series)->select('window_id');
        $changedKeys = array_map(static fn (array $write): string => $write[0]->sampleKey, $writes);
        $ids = [];
        foreach ($writes as [$sample, $row]) {
            $at = CatalogStore::timestamp($sample->eventAt);
            /** @var string|null $next */
            $next = $this->heads($db, $space, $series)->where('state', GaugeSampleState::Active->value)->whereNotIn('sample_key', $changedKeys)
                ->whereRowValues(['event_at', 'observation_seq', 'input_partition'], '>', [$at, $row['observation_seq'], $sample->position->partition])
                ->orderBy('event_at')->value('event_at');
            foreach ($writes as [$other]) {
                if ($other->state === GaugeSampleState::Active && $other->eventAt > $sample->eventAt
                    && ($next === null || $other->eventAt < new DateTimeImmutable($next))) {
                    $next = CatalogStore::timestamp($other->eventAt);
                }
            }
            $windows = $this->streams->table($db, 'trf_stream_windows', $space)->whereIn('id', $bound)->where('ends_at', '>', $at);
            if ($next !== null) {
                // A shadowed observation can still appear in the timeline of the window containing it.
                $windows->where('starts_at', new DateTimeImmutable($next) == $sample->eventAt ? '<=' : '<', $next);
            }
            /** @var list<string> $overlapping */
            $overlapping = $windows->pluck('id')->all();
            $ids = [...$ids, ...$overlapping];
        }

        return array_values(array_unique($ids));
    }

    /** @param Window $bounds */
    private function aggregateLocked(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, stdClass $bounds, Ref $series,
        PreapprovedBasis $basis, string $factId, int $epoch, ?BillingRouteProof $capability,
    ): CommandEffect {
        $space = $identity->space->externalId;
        $key = $series->key();
        $binding = $this->binding($db, $space, $bounds->id, $key) ?? throw new LogicException('A registered gauge lost its series.');
        $timeline = $this->timeline($db, $space, $key, $bounds);
        /** @var list<string> $pending */
        $pending = json_decode($binding->pending_input_windows, flags: JSON_THROW_ON_ERROR);
        /** @var list<string> $observed */
        $observed = $this->streams->table($db, 'trf_window_sources', $space)
            ->whereIn('input_partition', array_unique(array_column($timeline, 'input_partition')))->pluck('window_id')->all();
        // A missing input between the opening sample and this window can change the carried level.
        $seriesWindows = $this->streams->table($db, 'trf_window_series', $space)->where('series_ref', $key)->select('window_id');
        $carry = $this->streams->table($db, 'trf_stream_windows', $space)->whereIn('id', $seriesWindows)->where('starts_at', '<', $bounds->ends_at);
        $opening = $timeline[0] ?? null;
        if ($opening !== null && $opening->state === GaugeSampleState::Active->value
            && new DateTimeImmutable($opening->event_at) <= new DateTimeImmutable($bounds->starts_at)) {
            $carry->where('ends_at', '>', $opening->event_at);
        }
        /** @var list<string> $carryWindows */
        $carryWindows = $carry->pluck('id')->all();
        $windows = $this->streams->lockWindows($db, $space, array_values(array_unique([$bounds->id, ...$pending, ...$observed, ...$carryWindows])));
        foreach ($windows as $window) {
            $generation = $window->sealed_out_through === null ? 1 : $window->generation + (int) ($window->status !== 'sealed');
            $confirmed = $this->streams->confirmedInputs($db, $space, $window, $generation);
            if ($confirmed instanceof WindowSealResult) {
                throw new CatalogRejection($confirmed->reason ?? 'source_input_unconfirmed');
            }
        }
        $from = new DateTimeImmutable($bounds->starts_at);
        $until = new DateTimeImmutable($bounds->ends_at);
        $measurement = self::measure($timeline, $from, $until);
        $head = $this->revisions->revision($db, $space, $identity->source, $factId);
        $result = $this->writeFact($db, $space, $identity->source, $query, $series, $binding, $windows[$bounds->id], $basis,
            $factId, $epoch, $capability, $measurement, $head);
        if ($result->code !== CommandResultCode::Succeeded) {
            return $result;
        }
        $this->links($db, $space, $bounds->id, $key)->update([
            'dirty' => false, 'pending_input_windows' => '[]', 'revision_digest' => self::timelineDigest($timeline),
        ]);
        $this->streams->refreshWindowSeries($db, $space, $bounds->id);

        return new CommandEffect($result->code, $result->ref, $result->body + $measurement, $result->policyEpoch, $result->recordedAt);
    }

    /**
     * @param  Binding  $binding
     * @param  Window  $window
     * @param  Measurement  $measurement
     * @param  Revision|null  $head
     */
    private function writeFact(
        PostgresConnection $db, string $space, Ref $source, AccessQuery $query, Ref $series, object $binding, stdClass $window,
        PreapprovedBasis $basis, string $factId, int $epoch, ?BillingRouteProof $capability, array $measurement, ?stdClass $head,
    ): CommandEffect {
        $fact = new UsageFact(
            $source, $factId, null, $binding->meter_id, 'byte', $measurement[$binding->metric],
            new DateTimeImmutable($window->starts_at), new DateTimeImmutable($window->ends_at), $series, $measurement,
            revision: ($head->revision ?? 0) + 1, predecessorDigest: $head->digest ?? null, snapshotId: $head->snapshot_id ?? null,
        );
        if ($head === null) {
            return $this->settle->recordLocked($db, $space, $query, $basis, $fact, $epoch, $capability, $window, Ref::fromKey($binding->basis_ref));
        }
        $snapshot = $this->usage->snapshotById($db, $space, $head->snapshot_id);
        if (! UsageStore::sameSubject($query, $snapshot) || $snapshot->original_basis_ref !== $binding->basis_ref
            || ! $this->revisions->isGaugeRevision($db, $space, $source, $head)) {
            return UsageStore::reject('fact_unavailable');
        }
        /** @var string $previous */
        $previous = $this->revisions->chain($db, $space, $source, $factId)->where('id', $head->id)->value('physical_breakdown');
        if (CanonicalJson::encodeStoredObject(CanonicalJson::decodeStoredObject($previous)) === CanonicalJson::encodeStoredObject((object) $measurement)) {
            return UsageRevisions::replay($head, $head->digest);
        }

        return $this->correct->correctLocked($db, $space, $query, $fact, $series, $window);
    }

    /** @return Binding|null */
    private function binding(PostgresConnection $db, string $space, string $window, string $series): ?object
    {
        /** @var Binding|null */
        return $this->links($db, $space, $window, $series)->first();
    }

    private function links(PostgresConnection $db, string $space, string $window, string $series): Builder
    {
        return $this->streams->table($db, 'trf_window_series', $space)->where(['window_id' => $window, 'series_ref' => $series]);
    }

    private function samples(PostgresConnection $db, string $space, string $series): Builder
    {
        return $this->streams->table($db, 'trf_gauge_samples', $space)->where('series_ref', $series);
    }

    private function heads(PostgresConnection $db, string $space, string $series): Builder
    {
        return $this->samples($db, $space, $series)->whereNotExists(
            static fn (Builder $child) => $child->from('trf_gauge_samples as successor')
                ->whereColumn('successor.space_id', 'trf_gauge_samples.space_id')
                ->whereColumn('successor.predecessor_id', 'trf_gauge_samples.id'),
        );
    }

    /**
     * @param  Window  $window
     * @return list<Sample>
     */
    private function timeline(PostgresConnection $db, string $space, string $series, stdClass $window): array
    {
        $heads = $this->heads($db, $space, $series);
        /** @var Sample|null $opening */
        $opening = (clone $heads)->where('state', GaugeSampleState::Active->value)->where('event_at', '<=', $window->starts_at)
            ->orderByDesc('event_at')->orderByDesc('observation_seq')->orderByDesc('input_partition')->first();
        /** @var list<Sample> $transitions */
        $transitions = $heads->where('event_at', '<', $window->ends_at)
            ->where(function (Builder $inside) use ($window, $opening): void {
                $inside->where('event_at', '>', $window->starts_at);
                if ($opening !== null) {
                    // Confirm retractions that could have supplied the opening level if still active.
                    $inside->orWhere(static fn (Builder $retracted) => $retracted
                        ->where('state', GaugeSampleState::Retracted->value)
                        ->whereRowValues(['event_at', 'observation_seq', 'input_partition'], '>',
                            [$opening->event_at, $opening->observation_seq, $opening->input_partition]));
                }
            })
            ->orderBy('event_at')->orderBy('observation_seq')->orderBy('input_partition')->get()->all();

        return $opening === null ? $transitions : [$opening, ...$transitions];
    }

    /** @param list<Sample> $timeline */
    private static function timelineDigest(array $timeline): string
    {
        return CanonicalJson::commandDigest(array_column($timeline, 'digest'));
    }

    /**
     * Pure interval volume calculation over storage gauge samples for window [$from, $until).
     *
     * Sorts samples deterministically by (event_at, observation_seq, input_partition, sample_key) so
     * delivery order never alters the result, keeps the latest revision per sample_key, ignores
     * retracted rows and samples at or after $until, and reports completeness separately without
     * assuming zero when the opening level is missing.
     *
     * @param  list<Sample|array{
     *     event_at: DateTimeImmutable|string,
     *     state?: string,
     *     byte_level: ?string,
     *     sample_key?: string,
     *     revision?: int,
     *     observation_seq?: string|int,
     *     input_partition?: string
     * }>  $samples
     * @return array{
     *     complete: bool,
     *     reason: ?string,
     *     byte_seconds: ?numeric-string,
     *     time_weighted_avg: ?numeric-string,
     *     peak: ?numeric-string,
     *     latest: ?numeric-string,
     *     segments: list<array{from_micros: numeric-string, until_micros: numeric-string, byte_level: numeric-string}>
     * }
     */
    public static function measurePure(array $samples, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $fromMicros = self::micros($from);
        $endMicros = self::micros($until);
        if (bccomp($endMicros, $fromMicros, 0) <= 0) {
            throw new InvalidArgumentException('Gauge measurement window requires until > from.');
        }

        // Collapse multiple revisions of the same sample_key to the highest revision (keeping input immutable).
        /** @var array<string, array{event_micros: numeric-string, obs_seq: numeric-string, partition: string, sample_key: string, revision: int, state: string, byte_level: ?numeric-string}> $latestByKey */
        $latestByKey = [];
        $unkeyed = [];
        foreach ($samples as $index => $raw) {
            $eventAtRaw = is_array($raw) ? $raw['event_at'] : $raw->event_at;
            $eventAt = $eventAtRaw instanceof DateTimeImmutable ? $eventAtRaw : new DateTimeImmutable($eventAtRaw);
            $eventMicros = self::micros($eventAt);
            if (bccomp($eventMicros, $endMicros, 0) >= 0) {
                continue;
            }

            $state = is_array($raw) ? ($raw['state'] ?? GaugeSampleState::Active->value) : $raw->state;
            $rawLevel = is_array($raw) ? ($raw['byte_level'] ?? null) : $raw->byte_level;
            $level = null;
            if ($state === GaugeSampleState::Active->value) {
                if (! is_string($rawLevel) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $rawLevel) !== 1) {
                    throw new InvalidArgumentException('Active gauge sample requires a canonical non-negative integer string [byte_level].');
                }
                $level = $rawLevel;
            } elseif ($state !== GaugeSampleState::Retracted->value) {
                throw new InvalidArgumentException("Unsupported gauge sample state [$state].");
            }

            $obsRaw = is_array($raw) ? ($raw['observation_seq'] ?? '0') : $raw->observation_seq;
            $obsSeq = (string) $obsRaw;
            if (! is_numeric($obsSeq) || preg_match('/\A(?:0|[1-9][0-9]*)\z/', $obsSeq) !== 1) {
                throw new InvalidArgumentException('Gauge sample [observation_seq] must be a non-negative integer string.');
            }
            /** @var numeric-string $obsSeq */
            $partition = is_array($raw) ? ($raw['input_partition'] ?? '') : $raw->input_partition;
            $sampleKey = is_array($raw) ? ($raw['sample_key'] ?? null) : $raw->sample_key;
            $revision = is_array($raw) ? ($raw['revision'] ?? 1) : $raw->revision;

            $entry = [
                'event_micros' => $eventMicros,
                'obs_seq' => $obsSeq,
                'partition' => $partition,
                'sample_key' => $sampleKey ?? '__idx_'.$index,
                'revision' => $revision,
                'state' => $state,
                'byte_level' => $level,
            ];

            if ($sampleKey !== null && $sampleKey !== '') {
                if (! array_key_exists($sampleKey, $latestByKey) || $entry['revision'] > $latestByKey[$sampleKey]['revision']) {
                    $latestByKey[$sampleKey] = $entry;
                }
            } else {
                $unkeyed[] = $entry;
            }
        }

        $active = [];
        foreach ([...array_values($latestByKey), ...$unkeyed] as $entry) {
            if ($entry['state'] === GaugeSampleState::Active->value && $entry['byte_level'] !== null) {
                $active[] = $entry;
            }
        }

        usort($active, static function (array $a, array $b): int {
            $cmp = bccomp($a['event_micros'], $b['event_micros'], 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = bccomp($a['obs_seq'], $b['obs_seq'], 0);
            if ($cmp !== 0) {
                return $cmp;
            }
            $cmp = strcmp($a['partition'], $b['partition']);
            if ($cmp !== 0) {
                return $cmp;
            }

            return strcmp($a['sample_key'], $b['sample_key']);
        });

        $opening = null;
        $transitions = [];
        /** @var numeric-string|null $observedPeak */
        $observedPeak = null;
        /** @var numeric-string|null $observedLatest */
        $observedLatest = null;
        foreach ($active as $entry) {
            /** @var numeric-string $entryLevel */
            $entryLevel = $entry['byte_level'];
            $observedPeak = $observedPeak === null || bccomp($entryLevel, $observedPeak, 0) > 0 ? $entryLevel : $observedPeak;
            $observedLatest = $entryLevel;
            if (bccomp($entry['event_micros'], $fromMicros, 0) <= 0) {
                $opening = $entry;
            } else {
                $transitions[] = $entry;
            }
        }

        if ($opening === null) {
            return [
                'complete' => false,
                'reason' => 'gauge_opening_level_missing',
                'byte_seconds' => null,
                'time_weighted_avg' => null,
                'peak' => $observedPeak,
                'latest' => $observedLatest,
                'segments' => [],
            ];
        }

        /** @var numeric-string $level */
        $level = $opening['byte_level'];
        $peak = '0';
        $integral = '0';
        $cursor = $fromMicros;
        $segments = [];

        foreach ($transitions as $sample) {
            $instant = $sample['event_micros'];
            if (bccomp($instant, $cursor, 0) > 0) {
                $integral = bcadd($integral, bcmul($level, bcsub($instant, $cursor, 0), 0), 0);
                $peak = bccomp($level, $peak, 0) > 0 ? $level : $peak;
                $segments[] = [
                    'from_micros' => $cursor,
                    'until_micros' => $instant,
                    'byte_level' => $level,
                ];
            }
            /** @var numeric-string $level */
            $level = $sample['byte_level'];
            $cursor = $instant;
        }

        $integral = bcadd($integral, bcmul($level, bcsub($endMicros, $cursor, 0), 0), 0);
        $peak = bccomp($level, $peak, 0) > 0 ? $level : $peak;
        $segments[] = [
            'from_micros' => $cursor,
            'until_micros' => $endMicros,
            'byte_level' => $level,
        ];

        return [
            'complete' => true,
            'reason' => null,
            'byte_seconds' => bcdiv($integral, '1000000', 6),
            // Division at scale zero rounds the nonnegative average down to whole bytes.
            'time_weighted_avg' => bcdiv($integral, bcsub($endMicros, $fromMicros, 0), 0),
            'peak' => $peak,
            'latest' => $level,
            'segments' => $segments,
        ];
    }

    /**
     * @param  list<Sample>  $timeline
     * @return Measurement
     */
    private static function measure(array $timeline, DateTimeImmutable $from, DateTimeImmutable $until): array
    {
        $result = self::measurePure($timeline, $from, $until);
        if (! $result['complete'] || $result['byte_seconds'] === null || $result['time_weighted_avg'] === null || $result['peak'] === null || $result['latest'] === null) {
            throw new CatalogRejection($result['reason'] ?? 'gauge_opening_level_missing');
        }

        return [
            'byte_seconds' => $result['byte_seconds'],
            'time_weighted_avg' => $result['time_weighted_avg'],
            'peak' => $result['peak'],
            'latest' => $result['latest'],
        ];
    }

    /** @return numeric-string */
    private static function micros(DateTimeImmutable $at): string
    {
        return bcadd(bcmul($at->format('U'), '1000000', 0), $at->format('u'), 0);
    }
}
