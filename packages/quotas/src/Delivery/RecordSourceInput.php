<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Delivery;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;

/**
 * The host authenticates the supplier and verifies its proof before invoking this service.
 */
final readonly class RecordSourceInput
{
    public function __construct(private StreamStore $store) {}

    /**
     * Register the immutable window and its required sources before work is admitted.
     *
     * @param  list<Ref>  $bases
     * @param  array<string, Ref>  $requiredInputs  Partition keys are unique within the space, including across windows.
     */
    public function registerWindow(
        string $space, string $window, string $exportPartition, string $periodRef, DateTimeImmutable $startsAt, DateTimeImmutable $endsAt,
        array $bases, array $requiredInputs, ?Ref $seller = null, ?string $environment = null, ?Ref $billiumSource = null,
        ?DateTimeImmutable $minimumWatermark = null,
    ): void {
        $space = UsageStore::uuid($space);
        $window = UsageStore::uuid($window);
        $minimumWatermark ??= $endsAt;
        if ($exportPartition === '' || $periodRef === '' || $requiredInputs === []
            || $startsAt >= $endsAt || $minimumWatermark < $endsAt) {
            throw new InvalidArgumentException('Window registration requires a partition, inputs, period and valid time bounds.');
        }
        $sources = [];
        foreach ($requiredInputs as $partition => $source) {
            $partition = Ref::normalizeId($partition);
            if ($partition === '' || isset($sources[$partition])) {
                throw new InvalidArgumentException('Required input partitions must have distinct names.');
            }
            $sources[$partition] = $source;
        }
        $basisKeys = array_values(array_unique(array_map(static fn (Ref $basis): string => $basis->key(), $bases)));
        sort($basisKeys, SORT_STRING);
        ksort($sources, SORT_STRING);
        $row = [
            'space_id' => $space, 'id' => $window, 'export_partition' => $exportPartition, 'period_ref' => $periodRef,
            'starts_at' => CatalogStore::timestamp($startsAt), 'ends_at' => CatalogStore::timestamp($endsAt),
            'basis_refs' => CanonicalJson::encode($basisKeys), 'required_inputs' => CanonicalJson::encode((object) $sources),
            'seller_ref' => $seller?->key(), 'environment' => $environment, 'billium_source_ref' => $billiumSource?->key(),
            'input_watermark_at' => CatalogStore::timestamp($minimumWatermark),
        ];

        $this->store->transaction(function (PostgresConnection $db) use ($space, $window, $row, $sources): void {
            if ($db->table('trf_stream_windows')->insertOrIgnore($row) === 0) {
                $query = $this->store->table($db, 'trf_stream_windows', $space);
                // PostgreSQL compares timestamps and JSONB by value.
                if (! $query->where($row)->exists()) {
                    throw new CatalogRejection('window_registration_conflict');
                }

                return;
            }
            foreach ($sources as $partition => $source) {
                if ($db->table('trf_window_sources')->insertOrIgnore([
                    'space_id' => $space, 'window_id' => $window, 'input_partition' => $partition, 'source_ref' => $source->key(),
                ]) !== 1) {
                    throw new CatalogRejection('input_partition_already_registered');
                }
            }
        });
    }

    /** A terminal input with a documented no-usage outcome. Usage positions are written by settle/record/correct. */
    public function recordNoUsage(string $space, Ref $source, SourcePosition $position, string $reason): bool
    {
        $space = UsageStore::uuid($space);
        if ($reason === '') {
            throw new InvalidArgumentException('A no-usage input needs a reason.');
        }

        return $this->store->transaction(function (PostgresConnection $db) use ($space, $source, $position, $reason): bool {
            $window = $this->store->lockWindow($db, $space, $position->windowId) ?? throw new CatalogRejection('window_unavailable');
            $recorded = $this->store->recordInput($db, $space, $window, $source, $position, 'no_usage:'.$reason);
            if ($recorded) {
                $this->store->table($db, 'trf_stream_windows', $space)->where('id', $window->id)->update(['status' => 'open']);
            }

            return $recorded;
        });
    }

    /**
     * Store the supplier's complete range for one generation. An empty range has null bounds and the digest of [].
     * Later generations attest the full observed range, including previously sealed positions.
     */
    public function attest(
        string $space, string $window, string $partition, Ref $source, int $generation, ?string $firstSeq, ?string $lastSeq,
        string $count, string $digest, DateTimeImmutable $watermark, ?Ref $repair = null,
    ): bool {
        $space = UsageStore::uuid($space);
        $window = UsageStore::uuid($window);
        $partition = Ref::normalizeId($partition);
        $count = MinorUnits::validate($count);
        $firstSeq = $firstSeq === null ? null : MinorUnits::validate($firstSeq);
        $lastSeq = $lastSeq === null ? null : MinorUnits::validate($lastSeq);
        $validRange = $count === '0'
            ? $firstSeq === null && $lastSeq === null
            : $firstSeq !== null && $lastSeq !== null && $firstSeq !== '0' && $count === bcadd(bcsub($lastSeq, $firstSeq, 0), '1', 0);
        if ($generation < 1 || ! $validRange || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('Attestation requires a generation, matching range and count, and SHA-256 digest.');
        }
        $key = ['window_id' => $window, 'input_partition' => $partition, 'generation' => $generation];
        $row = [
            'source_ref' => $source->key(), 'first_seq' => $firstSeq, 'last_seq' => $lastSeq, 'count' => $count,
            'digest' => $digest, 'watermark' => CatalogStore::timestamp($watermark), 'repair_ref' => $repair?->key(),
        ];

        return $this->store->transaction(function (PostgresConnection $db) use ($space, $window, $partition, $source, $generation, $key, $row, $watermark): bool {
            $gate = $this->store->lockWindow($db, $space, $window) ?? throw new CatalogRejection('window_unavailable');
            StreamStore::requireSource($gate, $partition, $source);
            if ($watermark < new DateTimeImmutable($gate->input_watermark_at ?? $gate->ends_at)) {
                throw new CatalogRejection('input_watermark_incomplete');
            }
            $query = $this->store->table($db, 'trf_source_attestations', $space)->where($key);
            if ((clone $query)->where($row)->exists()) {
                return false;
            }
            if ($query->exists()) {
                throw new CatalogRejection('source_attestation_conflict');
            }
            if ($generation !== ($gate->sealed_out_through === null ? 1 : $gate->generation + 1)) {
                throw new CatalogRejection('source_attestation_generation');
            }
            $db->table('trf_source_attestations')->insert(['space_id' => $space] + $key + $row);

            return true;
        });
    }
}
