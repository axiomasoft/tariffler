<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use DateTimeImmutable;
use Generator;
use Illuminate\Database\PostgresConnection;
use LogicException;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Data\WindowSealResult;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * @phpstan-import-type Window from UsageStore
 * @phpstan-import-type LineRow from StreamStore
 * @phpstan-import-type ManifestRow from StreamStore
 *
 * @phpstan-type InputRange array{input_partition: string, source_ref: Ref, first_seq: ?numeric-string,
 *     last_seq: ?numeric-string, count: numeric-string, digest: string, watermark: string, repair_ref: ?Ref}
 */
final readonly class SealWindow
{
    public function __construct(private StreamStore $store, private ?DeliveryEvidence $evidence = null) {}

    public function seal(string $space, string $window): WindowSealResult
    {
        $space = UsageStore::uuid($space);
        $window = UsageStore::uuid($window);

        try {
            return $this->store->transaction(fn (PostgresConnection $db): WindowSealResult => $this->sealLocked($db, $space, $window));
        } catch (CatalogRejection $rejection) {
            if ($rejection->getMessage() !== 'busy') {
                throw $rejection;
            }

            return new WindowSealResult(reason: 'busy');
        }
    }

    private function sealLocked(PostgresConnection $db, string $space, string $id): WindowSealResult
    {
        $window = $this->store->lockWindow($db, $space, $id);
        if ($window === null) {
            return new WindowSealResult(reason: 'window_unavailable');
        }
        if ($window->dirty) {
            return new WindowSealResult(reason: 'window_dirty');
        }
        $manifests = $this->store->table($db, 'trf_window_manifests', $space)->where('window_id', $id);
        /** @var ManifestRow|null $prior */
        $prior = (clone $manifests)->orderByDesc('generation')->first();
        if ($prior !== null && $window->status === 'sealed') {
            return new WindowSealResult(StreamStore::manifest($prior));
        }
        $work = $this->store->table($db, 'trf_window_work', $space)->where('stream_window_id', $id)->select('reservation_id');
        if ($this->store->table($db, 'trf_reservations', $space)->whereIn('id', $work)
            ->whereNotIn('state', [ReservationState::Settled->value, ReservationState::Released->value, ReservationState::Expired->value])->exists()) {
            return new WindowSealResult(reason: 'open_window_work');
        }
        if ($this->hasUnresolved($db, $space, $id)) {
            return new WindowSealResult(reason: 'unresolved_allocation');
        }
        $generation = $prior === null ? 1 : $prior->generation + 1;
        $inputs = $this->inputs($db, $space, $window, $generation);
        if ($inputs instanceof WindowSealResult) {
            return $inputs;
        }

        $through = $this->store->lockSequence($db, $space, $id);
        $outbox = $this->store->table($db, 'trf_outbox', $space)->where('window_id', $id);
        $observed = '0';
        $continuous = true;
        /** @var iterable<LineRow> $lines */
        $lines = (clone $outbox)->orderBy('out_seq')->cursor();
        $outboxDigest = DeliveryDigest::pairs((static function () use ($lines, &$observed, &$continuous): Generator {
            foreach ($lines as $line) {
                $observed = bcadd($observed, '1', 0);
                if ($line->out_seq !== $observed || ! hash_equals($line->digest, hash('sha256', StreamStore::line($line)->payload))) {
                    $continuous = false;
                }
                yield [$line->out_seq, $line->digest];
            }
        })());
        if (! $continuous || $observed !== $through) {
            return new WindowSealResult(reason: 'outbox_gap_or_digest');
        }
        $feedWindow = StreamStore::window($window, $through);
        if ($through !== '0') {
            $ack = $this->evidence?->acknowledged($feedWindow, $through);
            if ($ack?->hasConflicts === true) {
                return new WindowSealResult(reason: 'delivery_conflict');
            }
            if ($ack === null || $ack->count !== $through || $ack->digest === null) {
                return new WindowSealResult(reason: 'delivery_ack_missing');
            }
            if (! hash_equals($outboxDigest, $ack->digest)) {
                return new WindowSealResult(reason: 'delivery_ack_digest_mismatch');
            }
        }
        /** @var iterable<object{line_key: string, digest: string}> $heads */
        $heads = $outbox->select('line_key', 'digest')->distinct('line_key')->orderBy('line_key')->orderByDesc('export_revision')->cursor();
        $bills = '0';
        $effectiveDigest = DeliveryDigest::pairs((static function () use ($heads, &$bills): Generator {
            foreach ($heads as $head) {
                $bills = bcadd($bills, '1', 0);
                yield [$head->line_key, $head->digest];
            }
        })());

        $body = [
            'window_id' => $id, 'generation' => $generation, 'prior_digest' => $prior->digest ?? null,
            'zero_billable' => $through === '0', 'bills_count' => $bills, 'out_through' => $through,
            'effective_revisions_digest' => $effectiveDigest,
        ];
        $payload = CanonicalJson::encode((object) ($body + [
            'space_id' => $space, 'export_partition' => $window->export_partition, 'period_ref' => $window->period_ref,
            'window_start' => CatalogStore::timestamp($feedWindow->startsAt), 'window_end' => CatalogStore::timestamp($feedWindow->endsAt),
            'seller_ref' => $feedWindow->seller, 'environment' => $feedWindow->environment, 'billium_source_ref' => $feedWindow->billiumSource,
            'schema' => 'tariffler.window-manifest.v1', 'inputs' => $inputs, 'outbox_digest' => $outboxDigest,
            'input_count' => array_reduce($inputs, static fn (string $count, array $input): string => bcadd($count, $input['count'], 0), '0'),
            'watermark' => min(array_column($inputs, 'watermark')),
        ]));
        $digest = hash('sha256', $payload);
        $db->table('trf_window_manifests')->insert(['space_id' => $space, 'payload' => $payload, 'digest' => $digest] + $body);
        $this->store->table($db, 'trf_stream_windows', $space)->where('id', $id)
            ->update(['status' => 'sealed', 'generation' => $generation, 'sealed_out_through' => $through]);

        return new WindowSealResult(new WindowManifest(
            $space, $id, $generation, $prior?->digest, $through === '0', $bills, $through, $effectiveDigest, $payload, $digest,
        ));
    }

    private function hasUnresolved(PostgresConnection $db, string $space, string $id): bool
    {
        $snapshots = $this->store->table($db, 'trf_decision_snapshots', $space)
            ->whereJsonContains('body->windows', [['id' => $id]])->select('id');
        $effective = $this->store->table($db, 'trf_usage_revisions', $space)->whereIn('snapshot_id', $snapshots)
            ->select('id')->distinct('source_ref', 'fact_id')->orderBy('source_ref')->orderBy('fact_id')->orderByDesc('revision');
        $resolved = $this->store->table($db, 'trf_resolutions', $space)->select('allocation_id');

        return $this->store->table($db, 'trf_usage_allocations', $space)->where('kind', AllocationKind::Unresolved->value)
            ->whereIn('usage_revision_id', $effective)->whereNotIn('id', $resolved)->exists();
    }

    /**
     * @param  Window  $window
     * @return non-empty-list<InputRange>|WindowSealResult
     */
    private function inputs(PostgresConnection $db, string $space, stdClass $window, int $generation): array|WindowSealResult
    {
        $required = StreamStore::requiredInputs($window->required_inputs);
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
            $attestation = $this->store->table($db, 'trf_source_attestations', $space)->where($key)->where('generation', $generation)->first();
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
            $rows = $this->store->table($db, 'trf_source_inputs', $space)->where($key)->orderBy('source_seq')->cursor();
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
}
