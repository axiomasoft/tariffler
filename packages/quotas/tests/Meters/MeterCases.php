<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use DateTimeImmutable;
use Illuminate\Support\Str;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\GaugeMetric;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Tests\Delivery\FixtureAcknowledgements;
use Tariffler\Quotas\Usage\SettleUsage;

require_once __DIR__.'/Barrier.php';

trait MeterCases
{
    private const string GAUGE_FIRST = '00000000-0000-4000-8000-000000000402';

    private const string GAUGE_SECOND = '00000000-0000-4000-8000-000000000401';

    private const string GAUGE_THIRD = '00000000-0000-4000-8000-000000000403';

    private DateTimeImmutable $gaugeStart;

    private PreapprovedBasis $gaugeApproval;

    public function test_meters_two_processes_compete_for_the_last_seat_and_release_one_ownership(): void
    {
        $this->seedFunding('0', '0');
        $meter = $this->meterForTest('seat', MeterAggregation::SeatOccupancy);
        $args = [Fixture::ref('owner', 'seats'), $meter, PoolMode::Seats, $this->calendar, '50'];
        $pool = $this->app->make(ConfigureFunding::class)->registerPool($this->proof(
            ConfigureFunding::REGISTER_POOL, 'seats', 'seats', ConfigureFunding::poolInput(...$args),
        ), ...$args)->resultRef;
        self::assertNotNull($pool);
        $service = $this->app->make(SeatOccupancy::class);
        $acquire = function (AccessQuery $query, string $key, string $pool) use ($service) {
            return $service->acquireSeat($this->fixture->identity($query, SeatOccupancy::ACQUIRE, $key, SeatOccupancy::input($query, $pool)), $query, $pool);
        };
        $actor = Fixture::query('A');
        self::assertSame('seat_pool_unavailable', $acquire($actor, 'wrong-mode', $this->poolA)->resultBody['reason']);
        for ($i = 1; $i <= 49; $i++) {
            $holder = new AccessQuery($actor->space, $actor->actor, Fixture::ref('member', (string) $i), $actor->featureKey);
            self::assertSame(CommandResultCode::Succeeded, $acquire($holder, 'member-'.$i, $pool)->resultCode);
        }
        $balance = $this->db->table('trf_pool_balances')->where('pool_id', $pool);
        self::assertSame('49', $balance->value('used'));
        $this->direct->beginTransaction();
        try {
            $this->direct->table('trf_pool_balances')->where('pool_id', $pool)->lock('for no key update')->sole();
            $a = $this->meterWorker('acquire', $pool, 'A');
            $b = $this->meterWorker('acquire', $pool, 'B');
            $a->signal('run');
            $b->signal('run');
            $a->awaitLock($this->db, 'trf_pool_balances');
            $b->awaitLock($this->db, 'trf_pool_balances');
        } finally {
            $this->direct->rollBack();
        }
        $results = [$a->result(), $b->result()];
        $codes = array_column($results, 'code');
        sort($codes);
        self::assertSame(['rejected', 'succeeded'], $codes);
        [$winner, $loser] = $results[0]['code'] === 'succeeded' ? $results : array_reverse($results);
        self::assertSame('seat_capacity_exhausted', $loser['body']['reason']);
        self::assertSame('50', $balance->value('used'));
        $query = Fixture::query($winner['holder']);
        $nextMonth = new AccessQuery($query->space, $query->actor, $query->beneficiary, $query->featureKey,
            effectiveAt: $this->start->modify('first day of next month'));
        self::assertSame($winner['id'], $acquire($nextMonth, 'same-seat-next-period', $pool)->resultRef);
        $release = fn (string $key) => $service->releaseSeat($this->fixture->identity(
            $query, SeatOccupancy::RELEASE, $key, SeatOccupancy::input($query, $pool, $winner['id']),
        ), $query, strtoupper($pool), strtoupper($winner['id']));
        $released = $release('release');
        self::assertSame($released->resultBody, $release('release-again')->resultBody);
        self::assertTrue($release('release')->replayed);
        self::assertSame('49', $balance->value('used'));
        $new = $acquire($query, 'reacquire', $pool);
        self::assertNotSame($winner['id'], $new->resultRef);
        self::assertSame($winner['id'], $release('release-old-id')->resultRef);
        self::assertSame('50', $balance->value('used'));
        self::assertSame(1, $this->db->table('trf_movements')->where('kind', SeatOccupancy::RELEASE)->count());
        self::assertSame(51, $this->db->table('trf_movements')->where('kind', SeatOccupancy::ACQUIRE)->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_meters_gauge_integrates_15_30_5_gib_and_refuses_a_gap(): void
    {
        $this->prepareGauge([180, 60], GaugeMetric::Peak);
        $first = $this->sample(0, 'opening', '1', -1, '10737418240');
        $middle = $this->sample(0, 'middle', '2', 60, '32212254720');
        $last = $this->sample(0, 'last', '3', 120, '5368709120');
        $boundary = $this->sample(1, 'boundary', '1', 180, '0');
        $this->recordSample($first);
        $this->recordSample($last);
        $this->recordSample($boundary);
        $this->attestGauge(0, 1, $first, $middle, $last);
        self::assertSame('source_input_gap', $this->aggregateGauge(0, 'first')->reason);
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::GAUGE_FIRST)->reason);
        $this->recordSample($middle);
        $result = $this->aggregateGauge(0, 'first');
        self::assertSame('2899102924800.000000', $result->command->resultBody['byte_seconds']);
        self::assertSame('16106127360', $result->command->resultBody['time_weighted_avg']);
        self::assertSame('32212254720', $result->command->resultBody['peak']);
        self::assertSame('5368709120', $result->command->resultBody['latest']);
        self::assertSame('32212254720', $result->billable);
        self::assertSame($result->revisionId, $this->aggregateGauge(0, 'first')->revisionId);
        self::assertTrue($this->aggregateGauge(0, 'no-change')->replayed);
        $this->attestGauge(1, 1, $boundary);
        self::assertSame('0', $this->aggregateGauge(1, 'at-the-boundary')->command->resultBody['latest']);
        self::assertSame(1, $this->db->table('trf_outbox')->count());
        $sealed = $this->sealGauge(0);
        $unchanged = $this->sample(0, 'middle', '4', 60, '32212254720', $middle);
        $this->recordSample($unchanged);
        $this->attestGauge(0, 2, $first, $middle, $last, $unchanged);
        self::assertSame($result->revisionId, $this->aggregateGauge(0, 'identical-level')->revisionId);
        $resealed = $this->sealGauge(0);
        self::assertNotSame(json_decode($sealed->payload, true)['series_revision_digest'], json_decode($resealed->payload, true)['series_revision_digest']);
        self::assertSame(1, $this->db->table('trf_outbox')->count());
    }

    public function test_meters_gauge_rounds_only_after_integrating_fractional_seconds_at_numeric_limit(): void
    {
        $this->prepareGauge([1], GaugeMetric::Latest);
        $maximum = '99999999999999999999999999999999999999';
        $lower = '99999999999999999999999999999999999998';
        $first = $this->sample(0, 'opening', '1', 0, $maximum);
        $middle = new GaugeSample($first->series, 'middle', 1, $this->gaugeStart->modify('+500000 microseconds'), GaugeSampleState::Active,
            $lower, self::GAUGE_FIRST, 'input-0', '2');
        $this->recordSample($first);
        $this->recordSample($middle);
        $this->attestGauge(0, 1, $first, $middle);
        $result = $this->aggregateGauge(0, 'fractional');
        self::assertSame($lower.'.500000', $result->command->resultBody['byte_seconds']);
        self::assertSame($lower, $result->command->resultBody['time_weighted_avg']);
        self::assertSame($maximum, $result->command->resultBody['peak']);
        self::assertSame($lower, $result->command->resultBody['latest']);
        self::assertSame($lower, $result->billable);
    }

    public function test_meters_gauge_requires_complete_inputs_between_the_opening_sample_and_the_target_window(): void
    {
        $this->prepareGauge([10, 10, 10]);
        $opening = $this->sample(0, 'opening', '1', 0, '10');
        $missing = $this->sample(1, 'missing', '1', 15, '30');
        $this->recordSample($opening);
        $this->attestGauge(0, 1, $opening);
        $this->attestGauge(1, 1, $missing);
        $this->attestGauge(2, 1);

        self::assertSame('source_input_gap', $this->aggregateGauge(2, 'carry-gap')->reason);
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::GAUGE_THIRD)->reason);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());

        $this->recordSample($missing);
        self::assertSame('30', $this->aggregateGauge(2, 'carry-gap')->billable);
        self::assertSame(1, $this->sealGauge(2)->generation);
    }

    public function test_meters_gauge_preserves_a_sealed_window_when_a_same_time_sample_still_wins(): void
    {
        $this->prepareGauge([10, 10]);
        $earlier = $this->sample(0, 'earlier', '1', 0, '10');
        $winner = $this->sample(0, 'winner', '2', 0, '30');
        $this->recordSample($earlier);
        $this->recordSample($winner);
        $this->attestGauge(0, 1, $earlier, $winner);
        $this->attestGauge(1, 1);
        self::assertSame('30', $this->aggregateGauge(0, 'first-A')->billable);
        self::assertSame('30', $this->aggregateGauge(1, 'first-B')->billable);
        $first = $this->sealGauge(0);
        $second = $this->sealGauge(1);

        $revision = $this->sample(0, 'earlier', '3', 0, '15', $earlier);
        $this->recordSample($revision);
        $window = $this->db->table('trf_stream_windows')->where('id', self::GAUGE_SECOND)->sole();
        self::assertSame('sealed', $window->status);
        self::assertFalse($window->dirty);
        self::assertSame($second->digest, $this->sealGauge(1)->digest);

        $this->attestGauge(0, 2, $earlier, $winner, $revision);
        self::assertSame($first->digest, $this->sealGauge(0)->priorDigest);
        self::assertSame(2, $this->db->table('trf_usage_revisions')->count());
    }

    public function test_meters_gauge_revisions_can_only_be_written_by_aggregation(): void
    {
        $this->prepareGauge([10]);
        $sample = $this->sample(0, 'opening', '1', 0, '10');
        $this->recordSample($sample);
        $this->attestGauge(0, 1, $sample);
        $original = $this->aggregateGauge(0, 'first');
        self::assertSame('10', $original->billable);

        $query = Fixture::query('A');
        $args = [
            Fixture::ref('source', 'worker'), $original->factId, null,
            $this->db->table('trf_window_series')->value('meter_id'), 'byte', '10',
            $this->gaugeStart, $this->gaugeStart->modify('+10 seconds'), $sample->series,
            ['byte_seconds' => '100.000000', 'time_weighted_avg' => '10', 'peak' => '10', 'latest' => '10'],
        ];
        $fact = new UsageFact(...$args);
        $identity = $this->fixture->identity($query, SettleUsage::RECORD, 'direct-record', SettleUsage::recordInput($query, $this->gaugeApproval, $fact));
        $service = $this->app->make(SettleUsage::class);
        self::assertSame('conflict', $service->record($identity, $query, $this->gaugeApproval, $fact)->reason);

        $replacement = new UsageFact(...$args, revision: 2, predecessorDigest: $original->digest, snapshotId: $original->snapshotId);
        self::assertSame('conflict', $this->revisionCorrect('A', $replacement, 'direct-correct')->reason);

        $args[1] = UsageFact::GAUGE_PREFIX.str_repeat('a', 64);
        $unclaimed = new UsageFact(...$args);
        $identity = $this->fixture->identity($query, SettleUsage::RECORD, 'direct-create', SettleUsage::recordInput($query, $this->gaugeApproval, $unclaimed));
        self::assertSame('conflict', $service->record($identity, $query, $this->gaugeApproval, $unclaimed)->reason);
        self::assertSame(1, $this->db->table('trf_usage_revisions')->count());
    }

    public function test_meters_gauge_revises_only_affected_facts_and_reseals_with_original_attribution(): void
    {
        $this->prepareGauge([10, 10, 10]);
        $opening = $this->sample(0, 'opening', '1', -1, '10');
        $next = $this->sample(1, 'next', '1', 15, '20');
        $this->recordSample($opening);
        $this->recordSample($next);
        $this->attestGauge(0, 1, $opening);
        $this->attestGauge(1, 1, $next);
        $this->attestGauge(2, 1);
        $originalA = $this->aggregateGauge(0, 'original-A');
        $originalB = $this->aggregateGauge(1, 'original-B');
        self::assertSame(['10', '15', '20'], [$originalA->billable, $originalB->billable, $this->aggregateGauge(2, 'original-C')->billable]);
        $sealedA = $this->sealGauge(0);
        $sealedB = $this->sealGauge(1);
        $sealedC = $this->sealGauge(2);

        $late = $this->sample(0, 'late', '2', 5, '30');
        $rev2 = $this->sample(0, 'late', '3', 5, '30', $late);
        $rev3 = $this->sample(0, 'late', '4', 5, '30', $rev2);
        $this->recordSample($late);
        $this->assertGaugeRejected('predecessor_expected', fn () => $this->recordSample($rev3));
        $this->assertGaugeRejected('gauge_sample_predecessor', fn () => $this->recordSample($this->sample(0, 'late', '3', 6, '30', $late)));
        $this->recordSample($rev2);
        $this->recordSample($rev3);
        self::assertFalse($this->recordSample($late));
        self::assertSame(2, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        self::assertSame($sealedC->digest, $this->sealGauge(2)->digest);
        $this->attestGauge(1, 2, $next);
        self::assertSame('source_attestation_missing', $this->aggregateGauge(1, 'second-B')->reason);
        $this->attestGauge(0, 2, $opening, $late, $rev2, $rev3);
        $changedA = $this->aggregateGauge(0, 'second-A');
        $changedB = $this->aggregateGauge(1, 'second-B');
        self::assertSame(['20', '25'], [$changedA->billable, $changedB->billable]);
        self::assertSame([$originalA->factId, $originalA->snapshotId, $originalB->factId, $originalB->snapshotId],
            [$changedA->factId, $changedA->snapshotId, $changedB->factId, $changedB->snapshotId]);
        self::assertSame($originalB->commercialMapping, $changedB->commercialMapping);
        self::assertSame($sealedA->digest, $this->sealGauge(0)->priorDigest);
        self::assertSame($sealedB->digest, $this->sealGauge(1)->priorDigest);

        $correction = Fixture::ref('correction', 'wrong-instant');
        $retraction = $this->sample(0, 'late', '5', 5, null, $rev3, $correction);
        $conflictingReplacement = $this->sample(1, 'moved', '1', 12, '30', correction: $correction);
        $this->assertGaugeRejected('source_position_conflict', fn () => $this->recordSample($retraction, $conflictingReplacement));
        self::assertSame(0, $this->db->table('trf_gauge_samples')->where('state', 'retracted')->count());
        self::assertSame(0, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        $replacement = $this->sample(1, 'moved', '2', 12, '30', correction: $correction);
        self::assertTrue($this->recordSample($retraction, $replacement));
        self::assertFalse($this->recordSample($retraction, $replacement));
        $this->attestGauge(0, 3, $opening, $late, $rev2, $rev3, $retraction);
        $this->attestGauge(1, 3, $next, $replacement);
        self::assertSame(['10', '21'], [$this->aggregateGauge(0, 'moved-A')->billable, $this->aggregateGauge(1, 'moved-B')->billable]);
        self::assertSame(3, $this->sealGauge(0)->generation);
        self::assertSame(3, $this->sealGauge(1)->generation);
        self::assertSame(7, $this->db->table('trf_outbox')->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_meters_seal_waits_for_the_series_and_distinguishes_unknown_from_zero(): void
    {
        $this->prepareGauge([10]);
        $this->attestGauge(0, 1);
        self::assertSame('gauge_opening_level_missing', $this->aggregateGauge(0, 'zero')->reason);
        self::assertNull($this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::GAUGE_FIRST)->manifest);
        $zero = $this->sample(0, 'opening', '1', 0, '0');
        $this->recordSample($zero);
        $this->attestGauge(0, 1, $zero);
        self::assertSame('0', $this->aggregateGauge(0, 'zero')->billable);
        self::assertTrue($this->sealGauge(0)->zeroBillable);

        $writer = $this->meterWorker('sample', self::GAUGE_FIRST, CatalogStore::timestamp($this->gaugeStart->modify('+5 seconds')));
        $writer->signal('run');
        $writer->await('written');
        $seal = $this->meterWorker('seal', self::GAUGE_FIRST);
        $seal->signal('run');
        $seal->awaitLock($this->db, 'pg_advisory_xact_lock');
        $writer->signal('commit');
        self::assertSame(['recorded' => true], $writer->result());
        self::assertSame(['reason' => 'window_dirty'], $seal->result());
        self::assertSame(1, $this->db->table('trf_window_manifests')->count());
    }

    public function test_meters_gauge_requires_both_sides_of_the_source_sample_link_at_commit(): void
    {
        $this->prepareGauge([10]);
        $sample = $this->sample(0, 'opening', '1', 0, '0');
        $this->recordSample($sample);
        $stored = (array) $this->db->table('trf_gauge_samples')->sole();
        $input = (array) $this->db->table('trf_source_inputs')->sole();
        $this->assertUsageSqlState('23503', fn () => $this->db->table('trf_gauge_samples')->insert(array_replace($stored, [
            'id' => (string) Str::uuid(), 'revision' => 2, 'source_seq' => '2', 'predecessor_id' => $stored['id'],
            'predecessor_digest' => $stored['digest'], 'event_at' => CatalogStore::timestamp($this->gaugeStart->modify('+1 second')),
        ])));
        $this->assertUsageSqlState('23503', function () use ($stored): void {
            $this->db->transaction(function () use ($stored): void {
                $this->db->table('trf_gauge_samples')->insert(array_replace($stored, [
                    'id' => (string) Str::uuid(), 'sample_key' => 'orphan', 'source_seq' => '2',
                ]));
                self::assertSame(2, $this->db->table('trf_gauge_samples')->count());
            });
        });
        $this->assertUsageSqlState('23503', function () use ($input): void {
            $this->db->transaction(function () use ($input): void {
                $this->db->table('trf_source_inputs')->insert(array_replace($input, ['source_seq' => '2']));
                self::assertSame(2, $this->db->table('trf_source_inputs')->count());
            });
        });
    }

    private function meterWorker(string ...$args): Barrier
    {
        $worker = new Barrier($this->schema, ...$args);
        $this->workers[] = $worker->process;

        return $worker;
    }

    private function meterForTest(string $unit, MeterAggregation $aggregation): string
    {
        $id = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $id, 'meter_key' => $unit, 'version' => 'v1', 'unit' => $unit,
            'scale' => 0, 'aggregation' => $aggregation->value, 'dimension_schema' => '{}', 'handler_id' => $unit,
            'handler_version' => 'v1', 'digest' => str_repeat('b', 64),
        ]);

        return $id;
    }

    /** @param list<int> $durations */
    private function prepareGauge(array $durations, GaugeMetric $metric = GaugeMetric::TimeWeightedAverage): void
    {
        $this->seedFunding('0', '0');
        $meter = $this->meterForTest('byte', MeterAggregation::StorageGauge);
        $basis = Fixture::ref('basis', 'storage-M1');
        $payer = Fixture::ref('payer', 'M1');
        $cap = '99999999999999999999999999999999999999';
        $consent = ['storage-bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'storage'), '1', Fixture::ref('component', 'storage'),
            $meter, 'byte', $cap, $this->calendar, 'postpaid', Fixture::ref('evidence', 'storage'), str_repeat('c', 64), $this->start, null,
            Fixture::ref('price', 'byte-v1'), 'v1'];
        $approval = $this->app->make(ConfigureFunding::class)->setConsent($this->proof(
            ConfigureFunding::SET_CONSENT, 'storage', 'storage-consent', ConfigureFunding::consentInput(...$consent),
        ), 0, ...$consent);
        self::assertSame(CommandResultCode::Succeeded, $approval->resultCode);
        $this->gaugeApproval = new PreapprovedBasis($approval->resultRef, $cap, true, false);
        $this->app->instance(BillingRouteSupport::class, new class implements BillingRouteSupport
        {
            public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
            {
                return new BillingRouteProof('v1', new DateTimeImmutable('+5 minutes'), ['mappingRef' => 'storage-M1']);
            }
        });
        $from = $this->gaugeStart = $this->start->modify('+1 day');
        $inputs = $this->app->make(RecordSourceInput::class);
        $source = Fixture::ref('source', 'worker');
        foreach ($durations as $index => $duration) {
            $end = $from->modify('+'.$duration.' seconds');
            $series = new GaugeSeries(Fixture::ref('series', 'storage'), $meter, $source, $basis, $metric);
            $args = [Fixture::SPACE, self::gaugeWindow($index), 'storage', 'storage-'.$index, $from, $end, [$basis], ['input-'.$index => $source]];
            $inputs->registerWindow(...$args, gaugeSeries: [$series]);
            $inputs->registerWindow(...$args, gaugeSeries: [$series]);
            $from = $end;
        }
    }

    private static function gaugeWindow(int $index): string
    {
        return [self::GAUGE_FIRST, self::GAUGE_SECOND, self::GAUGE_THIRD][$index];
    }

    private function sample(int $index, string $key, string $seq, int $offset, ?string $bytes, ?GaugeSample $prior = null, ?Ref $correction = null): GaugeSample
    {
        return new GaugeSample(
            Fixture::ref('series', 'storage'), $key, ($prior?->revision ?? 0) + 1, $this->gaugeStart->modify(sprintf('%+d seconds', $offset)),
            $bytes === null ? GaugeSampleState::Retracted : GaugeSampleState::Active, $bytes, self::gaugeWindow($index), 'input-'.$index, $seq,
            $prior?->position->digest, $correction,
        );
    }

    private function recordSample(GaugeSample $sample, ?GaugeSample $replacement = null): bool
    {
        return $this->app->make(StorageGauge::class)->recordGauge(Fixture::SPACE, Fixture::ref('source', 'worker'), $sample, $replacement);
    }

    private function attestGauge(int $index, int $generation, GaugeSample ...$samples): void
    {
        $pairs = array_map(static fn (GaugeSample $sample): array => [$sample->position->sequence, $sample->position->digest], $samples);
        $this->app->make(RecordSourceInput::class)->attest(
            Fixture::SPACE, self::gaugeWindow($index), 'input-'.$index, Fixture::ref('source', 'worker'), $generation,
            $pairs[0][0] ?? null, $pairs === [] ? null : $pairs[array_key_last($pairs)][0],
            (string) count($pairs), DeliveryDigest::pairs($pairs), $this->gaugeStart->modify('+1 hour'),
        );
    }

    private function aggregateGauge(int $index, string $operation): AllocationResult
    {
        $query = Fixture::query('A');
        $window = self::gaugeWindow($index);
        $series = Fixture::ref('series', 'storage');
        $identity = $this->fixture->identity($query, StorageGauge::AGGREGATE, $operation, StorageGauge::aggregateInput($query, $window, $series, $this->gaugeApproval));

        return $this->app->make(StorageGauge::class)->aggregate($identity, $query, $window, $series, $this->gaugeApproval);
    }

    private function sealGauge(int $index): WindowManifest
    {
        $window = self::gaugeWindow($index);
        $acks = new FixtureAcknowledgements;
        $acks->positions = $this->db->table('trf_outbox')->where('window_id', $window)->orderBy('out_seq')->get()
            ->map(static fn (object $row): array => [$row->out_seq, $row->digest])->all();
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class)->seal(Fixture::SPACE, $window);
        self::assertNotNull($seal->manifest, $seal->reason ?? '');

        return $seal->manifest;
    }

    private function assertGaugeRejected(string $reason, callable $write): void
    {
        try {
            $write();
            self::fail('Expected '.$reason);
        } catch (CatalogRejection $rejection) {
            self::assertSame($reason, $rejection->getMessage());
        }
    }
}
