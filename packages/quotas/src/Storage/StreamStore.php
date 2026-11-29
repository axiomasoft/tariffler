<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use Closure;
use DateTimeImmutable;
use Generator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Facades\Config;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Data\WindowSealResult;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Funding\MinorUnits;
use Throwable;

/**
 * @internal
 *
 * @phpstan-import-type Snapshot from UsageStore
 * @phpstan-import-type Window from UsageStore
 *
 * @phpstan-type InputRange array{input_partition: string, source_ref: Ref, first_seq: ?numeric-string,
 *     last_seq: ?numeric-string, count: numeric-string, digest: string, watermark: string, repair_ref: ?Ref}
 * @phpstan-type LineRow stdClass&object{space_id: string, id: string, window_id: string, out_seq: numeric-string,
 *     line_key: string, source_ref: string, fact_id: string, export_revision: numeric-string, mapping_ref: string,
 *     quantity: numeric-string, payload: string, digest: string, usage_revision_id: string}
 * @phpstan-type ManifestRow stdClass&object{space_id: string, window_id: string, generation: int, prior_digest: ?string,
 *     zero_billable: bool, bills_count: numeric-string, out_through: numeric-string, effective_revisions_digest: string,
 *     payload: string, digest: string}
 */
final readonly class StreamStore
{
    public function __construct(private UsageStore $usage) {}

    public function primary(): PostgresConnection
    {
        return $this->usage->outsideTransaction();
    }

    /**
     * @template T
     *
     * @param  Closure(PostgresConnection): T  $write
     * @return T
     */
    public function transaction(Closure $write): mixed
    {
        $db = $this->primary();
        $timeout = Config::integer('tariffler.lock_timeout_ms', 2000);
        $attempts = Config::integer('tariffler.retry.max_attempts', 3);
        $backoff = Config::integer('tariffler.retry.backoff_ms', 25);
        if ($timeout < 1 || $attempts < 1 || $backoff < 0) {
            throw new InvalidArgumentException('Tariffler delivery requires valid lock timeout and retry settings.');
        }
        for ($attempt = 1; ; $attempt++) {
            try {
                return $db->transaction(static function () use ($db, $write, $timeout) {
                    $db->statement('SET TRANSACTION ISOLATION LEVEL READ COMMITTED');
                    $db->selectOne("SELECT set_config('lock_timeout', ?, true)", [$timeout.'ms'], false);

                    return $write($db);
                });
            } catch (Throwable $exception) {
                if (! CommandJournal::hasSqlState($exception, '40P01', '55P03')) {
                    throw $exception;
                }
                if ($attempt === $attempts) {
                    throw new CatalogRejection('busy');
                }
                usleep($backoff * 1000);
            }
        }
    }

    public function table(PostgresConnection $db, string $table, string $space): Builder
    {
        return $this->usage->table($db, $table, $space);
    }

    /** @return Window|null */
    public function lockWindow(PostgresConnection $db, string $space, string $window): ?stdClass
    {
        /** @var Window|null */
        return $this->table($db, 'trf_stream_windows', $space)->where('id', $window)->lock('for no key update')->first();
    }

    /** @return list<string> */
    public function windowSeriesKeys(PostgresConnection $db, string $space, string $window): array
    {
        /** @var list<string> */
        return $this->table($db, 'trf_window_series', $space)->where('window_id', $window)->orderBy('series_ref')->pluck('series_ref')->all();
    }

    /** @param list<string> $series */
    public function lockSeries(PostgresConnection $db, string $space, array $series): void
    {
        sort($series, SORT_STRING);
        foreach ($series as $key) {
            $db->selectOne('SELECT pg_advisory_xact_lock(hashtextextended(?, 0))', [
                CanonicalJson::encode(['storage_gauge', $space, $key]),
            ], false);
        }
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, Window>
     */
    public function lockWindows(PostgresConnection $db, string $space, array $ids): array
    {
        /** @var array<string, Window> */
        return $this->table($db, 'trf_stream_windows', $space)->whereIn('id', $ids)
            ->orderBy('id')->lock('for no key update')->get()->keyBy('id')->all();
    }

    /** The window gate is held while a series updates its digest or clears its dirty flag. */
    public function refreshWindowSeries(PostgresConnection $db, string $space, string $window): void
    {
        /** @var list<object{series_ref: string, revision_digest: ?string, dirty: bool}> $series */
        $series = $this->table($db, 'trf_window_series', $space)->where('window_id', $window)->orderBy('series_ref')->get()->all();
        $this->table($db, 'trf_stream_windows', $space)->where('id', $window)->update([
            'dirty' => in_array(true, array_column($series, 'dirty'), true),
            'series_revision_digest' => CanonicalJson::commandDigest(array_map(
                static fn (object $row): array => [$row->series_ref, $row->revision_digest], $series,
            )),
        ]);
    }

    /**
     * @param  Window  $window
     * @return non-empty-list<InputRange>|WindowSealResult
     */
    public function confirmedInputs(PostgresConnection $db, string $space, stdClass $window, int $generation): array|WindowSealResult
    {
        $required = self::requiredInputs($window->required_inputs);
        if ($required === []) {
            return new WindowSealResult(reason: 'required_inputs_unregistered');
        }
        $ranges = [];
        foreach ($required as $partition => $source) {
            $partition = (string) $partition;
            $key = ['window_id' => $window->id, 'input_partition' => $partition];
            /** @var object{source_ref: string, first_seq: ?numeric-string, last_seq: ?numeric-string, count: numeric-string,
             *     digest: string, watermark: string, repair_ref: ?string}|null $attestation
             */
            $attestation = $this->table($db, 'trf_source_attestations', $space)->where($key)->where('generation', $generation)->first();
            if ($attestation === null) {
                return new WindowSealResult(reason: 'source_attestation_missing', partition: $partition);
            }
            if (Ref::fromKey($attestation->source_ref)?->key() !== $source->key()) {
                throw new LogicException('The source attestation does not match the registered source.');
            }
            $watermark = new DateTimeImmutable($attestation->watermark);
            if ($watermark < new DateTimeImmutable($window->input_watermark_at ?? $window->ends_at)) {
                return new WindowSealResult(reason: 'input_watermark_incomplete', partition: $partition);
            }
            /** @var iterable<object{source_seq: numeric-string, input_digest: string}> $rows */
            $rows = $this->table($db, 'trf_source_inputs', $space)->where($key)->orderBy('source_seq')->cursor();
            $expected = $attestation->first_seq;
            $count = '0';
            $continuous = true;
            $digest = DeliveryDigest::pairs((static function () use ($rows, &$expected, &$count, &$continuous): Generator {
                foreach ($rows as $row) {
                    if ($row->source_seq !== $expected) {
                        $continuous = false;
                    }
                    $expected = bcadd($row->source_seq, '1', 0);
                    $count = bcadd($count, '1', 0);
                    yield [$row->source_seq, $row->input_digest];
                }
            })());
            if (! $continuous || $count !== $attestation->count
                || ($attestation->last_seq !== null && $expected !== bcadd($attestation->last_seq, '1', 0))) {
                return new WindowSealResult(reason: 'source_input_gap', partition: $partition);
            }
            if (! hash_equals($attestation->digest, $digest)) {
                return new WindowSealResult(reason: 'source_input_digest_mismatch', partition: $partition);
            }
            $ranges[] = [
                'input_partition' => $partition, 'source_ref' => $source, 'first_seq' => $attestation->first_seq,
                'last_seq' => $attestation->last_seq, 'count' => $count, 'digest' => $digest,
                'watermark' => CatalogStore::timestamp($watermark), 'repair_ref' => Ref::fromKey($attestation->repair_ref),
            ];
        }

        return $ranges;
    }

    /** @return array<string, Ref> */
    public static function requiredInputs(string $json): array
    {
        $inputs = json_decode($json, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        if ($inputs === []) {
            return [];
        }
        if (! $inputs instanceof stdClass) {
            throw new LogicException('Required inputs must map each partition to its trusted source.');
        }
        $required = [];
        foreach (get_object_vars($inputs) as $partition => $source) {
            $required[(string) $partition] = Ref::fromKey(CanonicalJson::encode($source))
                ?? throw new LogicException('A required partition has no source.');
        }
        ksort($required, SORT_STRING);

        return $required;
    }

    /** @param Window $window */
    public static function requireSource(stdClass $window, string $partition, Ref $source): void
    {
        $expected = self::requiredInputs($window->required_inputs)[$partition] ?? null;
        if ($expected?->key() !== $source->key()) {
            throw new CatalogRejection('unknown_input_source');
        }
    }

    /**
     * Returns false on a byte-equivalent retry. The window gate must already be held.
     *
     * @param  Window  $window
     */
    public function recordInput(
        PostgresConnection $db, string $space, stdClass $window, Ref $source, SourcePosition $position, string $outcome,
        ?string $revision = null, ?string $sample = null,
    ): bool {
        self::requireSource($window, $position->partition, $source);
        $key = ['input_partition' => $position->partition, 'source_seq' => $position->sequence];
        $input = ['window_id' => $window->id, 'source_ref' => $source->key(), 'input_digest' => $position->digest,
            'fact_revision_id' => $revision, 'gauge_sample_id' => $sample, 'outcome' => $outcome];
        if ($db->table('trf_source_inputs')->insertOrIgnore(['space_id' => $space] + $key + $input) === 1) {
            if ($window->sealed_out_through !== null) {
                /** @var numeric-string|null $last */
                $last = $this->table($db, 'trf_source_attestations', $space)->where([
                    'window_id' => $window->id, 'input_partition' => $position->partition, 'generation' => $window->generation,
                ])->value('last_seq');
                if ($last !== null && bccomp($position->sequence, $last, 0) <= 0) {
                    throw new CatalogRejection('source_position_before_seal');
                }
            }

            return true;
        }
        /** @var object{window_id: string, source_ref: string, input_digest: string, fact_revision_id: ?string, gauge_sample_id: ?string, outcome: string}|null $existing */
        $existing = $this->table($db, 'trf_source_inputs', $space)->where($key)->first();
        if ($existing === null || $existing->window_id !== $window->id || Ref::fromKey($existing->source_ref)?->key() !== $source->key()
            || $existing->fact_revision_id !== $revision || $existing->gauge_sample_id !== $sample || $existing->outcome !== $outcome
            || ! hash_equals($existing->input_digest, $position->digest)) {
            throw new CatalogRejection('source_position_conflict');
        }

        return false;
    }

    /**
     * All affected window gates and quota locks are already held. The outbox counter is locked last.
     *
     * @param  list<Window>  $windows
     * @param  Snapshot  $snapshot
     */
    public function recordRevision(
        PostgresConnection $db, string $space, array $windows, UsageFact $fact, stdClass $snapshot, CommandEffect $result,
        ?string $predecessor = null,
    ): void {
        $revision = $result->ref ?? throw new LogicException('A recorded fact has no revision ID.');
        $positions = array_column($fact->positions, null, 'windowId');
        foreach ($windows as $window) {
            $position = $positions[$window->id] ?? null;
            if ($position !== null) {
                if ($predecessor !== null) {
                    /** @var object{input_partition: string, source_seq: numeric-string}|null $prior */
                    $prior = $this->table($db, 'trf_source_inputs', $space)
                        ->where(['window_id' => $window->id, 'fact_revision_id' => $predecessor])->first();
                    if ($prior !== null && ($prior->input_partition !== $position->partition || bccomp($position->sequence, $prior->source_seq, 0) <= 0)) {
                        throw new CatalogRejection('source_position_predecessor');
                    }
                }
                $this->recordInput($db, $space, $window, $fact->source, $position, 'usage', $revision);
                unset($positions[$window->id]);
            } elseif (self::requiredInputs($window->required_inputs) !== []) {
                throw new CatalogRejection('source_position_required');
            }
        }
        if ($positions !== []) {
            throw new CatalogRejection('source_position_window_mismatch');
        }
        $this->publishRevision($db, $space, $windows, $fact, $snapshot, $result);
    }

    /**
     * Writes delivery for a fact after the input positions have been recorded or confirmed.
     *
     * @param  list<Window>  $windows
     * @param  Snapshot  $snapshot
     */
    public function publishRevision(
        PostgresConnection $db, string $space, array $windows, UsageFact $fact, stdClass $snapshot, CommandEffect $result,
    ): void {
        $revision = $result->ref ?? throw new LogicException('A recorded fact has no revision ID.');
        $this->usage->reopenWindows($db, $space, $windows);
        $quantity = $result->body['billable'] ?? null;
        assert(is_string($quantity));
        $this->writeLine($db, $space, $windows, $fact, $snapshot, $revision, MinorUnits::validate($quantity));
    }

    /**
     * @param  list<Window>  $windows
     * @param  Snapshot  $snapshot
     * @param  numeric-string  $quantity
     */
    private function writeLine(
        PostgresConnection $db, string $space, array $windows, UsageFact $fact, stdClass $snapshot, string $revision, string $quantity,
    ): void {
        $mapping = $snapshot->commercial_mapping ?? null;
        if ($mapping === null && $quantity === '0') {
            return;
        }
        $basis = Ref::fromKey($snapshot->original_basis_ref);
        if ($mapping === null || $basis === null) {
            throw new LogicException('A billable fact requires its original commercial mapping.');
        }
        $windowId = $snapshot->commercial_window_id
            ?? (UsageStore::workWindows($windows, $basis, null)[0]->id ?? throw new LogicException('Missing original commercial window.'));
        $identity = [
            'space' => UsageStore::uuid($space), 'source' => $fact->source, 'operation' => $fact->workRef ?? $fact->factId,
            'meter' => $fact->meter, 'category' => $mapping->componentRef ?? 'usage', 'commercial_basis' => $basis,
        ];
        $key = CanonicalJson::commandDigest($identity);
        /** @var LineRow|null $previous */
        $previous = $this->table($db, 'trf_outbox', $space)->where('source_ref', $fact->source->key())->where('fact_id', $key)
            ->orderByDesc('export_revision')->first();
        $interval = ['from' => CatalogStore::timestamp($fact->from), 'until' => CatalogStore::timestamp($fact->until)];
        if ($previous === null && $quantity === '0') {
            return;
        }
        if ($previous !== null) {
            /** @var stdClass&object{usage_fact_id: string, from: string, until: string} $prior */
            $prior = CanonicalJson::decodeStoredObject($previous->payload);
            if ($prior->usage_fact_id !== $fact->factId || $previous->window_id !== $windowId) {
                throw new CatalogRejection('billable_line_conflict');
            }
            if ($previous->quantity === $quantity && $prior->from === $interval['from'] && $prior->until === $interval['until']) {
                return;
            }
        }
        $exportRevision = bcadd($previous->export_revision ?? '0', '1', 0);
        $mappingRef = match (true) {
            is_string($mapping->mappingRef ?? null) => Ref::normalizeId($mapping->mappingRef),
            ($mapping->mappingRef ?? null) instanceof stdClass => CanonicalJson::encode($mapping->mappingRef),
            default => CanonicalJson::commandDigest($mapping),
        };
        $through = $this->lockSequence($db, $space, $windowId);
        $position = bcadd($through, '1', 0);
        $body = [
            'schema' => 'tariffler.billable-line.v1', 'window_id' => $windowId, 'out_seq' => $position, 'line_key' => $key,
            'fact_id' => $key, 'export_revision' => $exportRevision, 'usage_fact_id' => $fact->factId, 'usage_revision_id' => $revision,
            'mapping_ref' => $mappingRef, 'quantity' => $quantity, 'unit' => $fact->unit, 'commercial_mapping' => $mapping,
            'evidence_ref' => $fact->evidence, 'predecessor_digest' => $previous->digest ?? null,
        ] + $identity + $interval;
        $payload = CanonicalJson::encodeCommandResult($body);
        $row = QuotaStore::row($space, [
            'window_id' => $windowId, 'out_seq' => $position, 'line_key' => $key, 'source_ref' => $fact->source->key(),
            'fact_id' => $key, 'export_revision' => $exportRevision, 'usage_revision_id' => $revision,
            'mapping_ref' => $mappingRef, 'quantity' => $quantity, 'payload' => $payload, 'digest' => CanonicalJson::commandDigest((object) $body),
        ]);
        if ($db->table('trf_outbox')->insertOrIgnore($row) !== 1) {
            throw new CatalogRejection('billable_line_conflict');
        }
        $this->table($db, 'trf_outbox_sequences', $space)->where('window_id', $windowId)->update(['out_through' => $position]);
    }

    /** @return numeric-string */
    public function lockSequence(PostgresConnection $db, string $space, string $window): string
    {
        $db->table('trf_outbox_sequences')->insertOrIgnore(['space_id' => $space, 'window_id' => $window]);
        /** @var object{out_through: numeric-string} $row */
        $row = $this->table($db, 'trf_outbox_sequences', $space)->where('window_id', $window)->lock('for no key update')->sole();

        return $row->out_through;
    }

    /**
     * @param  Window  $row
     * @param  numeric-string  $through
     */
    public static function window(stdClass $row, string $through): BillableWindow
    {
        return new BillableWindow(
            $row->space_id, $row->id, $row->export_partition, $row->period_ref, new DateTimeImmutable($row->starts_at),
            new DateTimeImmutable($row->ends_at), $row->status, $row->sealed_out_through === null ? 0 : $row->generation,
            $through, Ref::fromKey($row->seller_ref), $row->environment, Ref::fromKey($row->billium_source_ref),
        );
    }

    /** @param LineRow $row */
    public static function line(stdClass $row): BillableLine
    {
        return new BillableLine(
            $row->space_id, $row->id, $row->window_id, $row->out_seq, $row->line_key,
            Ref::fromKey($row->source_ref) ?? throw new LogicException('An outbox row requires a source.'),
            $row->fact_id, $row->export_revision, $row->mapping_ref, $row->quantity,
            CanonicalJson::encode(CanonicalJson::decodeStoredObject($row->payload)), $row->digest,
        );
    }

    /** @param ManifestRow $row */
    public static function manifest(stdClass $row): WindowManifest
    {
        return new WindowManifest(
            $row->space_id, $row->window_id, $row->generation, $row->prior_digest, $row->zero_billable,
            $row->bills_count, $row->out_through, $row->effective_revisions_digest,
            CanonicalJson::encode(CanonicalJson::decodeStoredObject($row->payload)), $row->digest,
        );
    }
}
