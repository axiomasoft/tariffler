<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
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
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Tests\Delivery\FixtureAcknowledgements;
use Tariffler\Quotas\Usage\ReadUsage;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';
require_once __DIR__.'/../Delivery/DeliveryCases.php';

final class StorageGaugeQ08PostgresTest extends TestCase
{
    private const string WINDOW_1 = '00000000-0000-4000-8000-000000000801';

    private const string WINDOW_2 = '00000000-0000-4000-8000-000000000802';

    private const string WINDOW_3 = '00000000-0000-4000-8000-000000000803';

    private PostgresConnection $db;

    private Fixture $fixture;

    private string $schema;

    private FundingCalendar $calendar;

    private string $meterId;

    private DateTimeImmutable $start;

    private DateTimeImmutable $gaugeStart;

    private PreapprovedBasis $gaugeApproval;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'trf_q08_'.bin2hex(random_bytes(8));
        $this->fixture = Fixture::configure($this->app, $this->schema);
        $this->db = CentralConnection::database();
        $this->db->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->db->statement("CREATE SCHEMA {$this->schema}");
        $this->db->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        CentralConnection::database(direct: true)->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => $this->db->getName(), '--force' => true]), Artisan::output());

        $this->start = CommandJournal::now($this->db)->modify('-1 day');
        $this->calendar = new FundingCalendar(Fixture::ref('calendar', 'utc'), 'v1', 'UTC');
        $this->seedCatalogAndCalendar();
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->schema)) {
                $this->db->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_q08_e42_two_windows_late_edit_repeat_idempotency_and_read_usage_rollback(): void
    {
        $this->prepareGauge([10, 10, 10]);

        $opening = $this->sample(0, 'opening', '1', 0, '10');
        $next = $this->sample(1, 'next', '1', 15, '20');
        self::assertTrue($this->recordSample($opening));
        self::assertTrue($this->recordSample($next));
        $this->attestGauge(0, 1, $opening);
        $this->attestGauge(1, 1, $next);
        $this->attestGauge(2, 1);

        $orig1 = $this->aggregateGauge(0, 'orig-w1');
        $orig2 = $this->aggregateGauge(1, 'orig-w2');
        $orig3 = $this->aggregateGauge(2, 'orig-w3');
        self::assertSame(['10', '15', '20'], [$orig1->billable, $orig2->billable, $orig3->billable]);
        self::assertSame('100.000000', $orig1->command->resultBody['byte_seconds']);
        self::assertSame('150.000000', $orig2->command->resultBody['byte_seconds']);
        self::assertSame('200.000000', $orig3->command->resultBody['byte_seconds']);

        $sealed1 = $this->sealGauge(0);
        $sealed2 = $this->sealGauge(1);
        $sealed3 = $this->sealGauge(2);

        // Late sample of 30 at second 5 affects both W1 [0,10) and W2 [10,20), leaving W3 [20,30) sealed.
        $late = $this->sample(0, 'late', '2', 5, '30');
        self::assertTrue($this->recordSample($late));
        self::assertSame(2, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_1)->value('status'));
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_2)->value('status'));
        self::assertSame('sealed', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_3)->value('status'));
        self::assertSame($sealed3->digest, $this->sealGauge(2)->digest);

        $this->attestGauge(0, 2, $opening, $late);
        $this->attestGauge(1, 2, $next);

        $recalc1 = $this->aggregateGauge(0, 'late-w1');
        $recalc2 = $this->aggregateGauge(1, 'late-w2');
        self::assertSame(CommandResultCode::Succeeded, $recalc1->command->resultCode);
        self::assertSame(CommandResultCode::Succeeded, $recalc2->command->resultCode);
        // Independent manual calculation:
        // W1: 10*5 + 30*5 = 200 -> avg 20, peak 30, latest 30
        // W2: 30*5 + 20*5 = 250 -> avg 25, peak 30, latest 20
        self::assertSame('200.000000', $recalc1->command->resultBody['byte_seconds']);
        self::assertSame('20', $recalc1->command->resultBody['time_weighted_avg']);
        self::assertSame('30', $recalc1->command->resultBody['peak']);
        self::assertSame('30', $recalc1->command->resultBody['latest']);
        self::assertSame('20', $recalc1->billable);

        self::assertSame('250.000000', $recalc2->command->resultBody['byte_seconds']);
        self::assertSame('25', $recalc2->command->resultBody['time_weighted_avg']);
        self::assertSame('30', $recalc2->command->resultBody['peak']);
        self::assertSame('20', $recalc2->command->resultBody['latest']);
        self::assertSame('25', $recalc2->billable);

        self::assertSame($orig1->factId, $recalc1->factId);
        self::assertSame($orig1->snapshotId, $recalc1->snapshotId);
        self::assertSame($orig2->factId, $recalc2->factId);
        self::assertSame($orig2->snapshotId, $recalc2->snapshotId);

        $resealed1 = $this->sealGauge(0);
        $resealed2 = $this->sealGauge(1);
        self::assertSame(2, $resealed1->generation);
        self::assertSame(2, $resealed2->generation);
        self::assertSame($sealed1->digest, $resealed1->priorDigest);
        self::assertSame($sealed2->digest, $resealed2->priorDigest);

        $revisionsAfterEdit = $this->db->table('trf_usage_revisions')->count();
        $outboxAfterEdit = $this->db->table('trf_outbox')->count();
        self::assertSame(5, $revisionsAfterEdit);
        self::assertSame(5, $outboxAfterEdit);

        // Repeat of the same edit returns false (exact replay), does not dirty windows, and adds no revisions.
        self::assertFalse($this->recordSample($late));
        self::assertSame(0, $this->db->table('trf_stream_windows')->where('dirty', true)->count());

        // Repeat aggregation with same and new keys produces identical totals without new revisions.
        $sameKey1 = $this->aggregateGauge(0, 'late-w1');
        $newKey1 = $this->aggregateGauge(0, 'late-w1-repeat');
        $newKey2 = $this->aggregateGauge(1, 'late-w2-repeat');
        self::assertTrue($sameKey1->replayed);
        self::assertTrue($newKey1->replayed);
        self::assertTrue($newKey2->replayed);
        self::assertSame($recalc1->revisionId, $newKey1->revisionId);
        self::assertSame($recalc2->revisionId, $newKey2->revisionId);
        self::assertSame($revisionsAfterEdit, $this->db->table('trf_usage_revisions')->count());
        self::assertSame($outboxAfterEdit, $this->db->table('trf_outbox')->count());

        // Rollback / return check via ReadUsage::explain: verify rev 1 and rev 2 for both windows.
        $reader = $this->app->make(ReadUsage::class);
        $fact1 = new UsageFact(
            Fixture::ref('source', 'worker'), (string) $orig1->factId, null, $this->meterId, 'byte', '20',
            $this->gaugeStart, $this->gaugeStart->modify('+10 seconds'), Fixture::ref('series', 'storage'),
        );
        $fact2 = new UsageFact(
            Fixture::ref('source', 'worker'), (string) $orig2->factId, null, $this->meterId, 'byte', '25',
            $this->gaugeStart->modify('+10 seconds'), $this->gaugeStart->modify('+20 seconds'), Fixture::ref('series', 'storage'),
        );
        $explain1Rev1 = $reader->explain($fact1, 1, Fixture::query('A'));
        $explain1Rev2 = $reader->explain($fact1, 2, Fixture::query('A'));
        $explain2Rev1 = $reader->explain($fact2, 1, Fixture::query('A'));
        $explain2Rev2 = $reader->explain($fact2, 2, Fixture::query('A'));

        self::assertSame(['10', false], [$explain1Rev1['quantity'], $explain1Rev1['current']]);
        self::assertSame(['20', true], [$explain1Rev2['quantity'], $explain1Rev2['current']]);
        self::assertSame(['15', false], [$explain2Rev1['quantity'], $explain2Rev1['current']]);
        self::assertSame(['25', true], [$explain2Rev2['quantity'], $explain2Rev2['current']]);
        self::assertSame($explain1Rev1['snapshot_id'], $explain1Rev2['snapshot_id']);
        self::assertSame($explain2Rev1['snapshot_id'], $explain2Rev2['snapshot_id']);

        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_q08_retract_opening_level_keeps_both_windows_open_and_restore_creates_no_extra_revision(): void
    {
        $this->prepareGauge([10, 10]);

        $opening = $this->sample(0, 'opening', '1', 0, '10');
        $next = $this->sample(1, 'next', '1', 15, '20');
        self::assertTrue($this->recordSample($opening));
        self::assertTrue($this->recordSample($next));
        $this->attestGauge(0, 1, $opening);
        $this->attestGauge(1, 1, $next);

        $orig1 = $this->aggregateGauge(0, 'orig-w1');
        $orig2 = $this->aggregateGauge(1, 'orig-w2');
        self::assertSame(['10', '15'], [$orig1->billable, $orig2->billable]);
        $sealed1 = $this->sealGauge(0);
        $sealed2 = $this->sealGauge(1);

        $revisionsBefore = $this->db->table('trf_usage_revisions')->count();
        $outboxBefore = $this->db->table('trf_outbox')->count();
        self::assertSame(2, $revisionsBefore);
        self::assertSame(2, $outboxBefore);

        // Delete (retract) the opening level -> both W1 and W2 lose their opening level and reopen.
        $retracted = $this->sample(0, 'opening', '2', 0, null, $opening);
        self::assertTrue($this->recordSample($retracted));
        self::assertSame(2, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_1)->value('status'));
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_2)->value('status'));

        $this->attestGauge(0, 2, $opening, $retracted);
        $this->attestGauge(1, 2, $next);

        $failed1 = $this->aggregateGauge(0, 'recalc-after-retract-w1');
        $failed2 = $this->aggregateGauge(1, 'recalc-after-retract-w2');
        self::assertSame(CommandResultCode::Rejected, $failed1->command->resultCode);
        self::assertSame('gauge_opening_level_missing', $failed1->reason);
        self::assertSame(CommandResultCode::Rejected, $failed2->command->resultCode);
        self::assertSame('gauge_opening_level_missing', $failed2->reason);

        // Incomplete windows remain open and cannot be sealed.
        $sealFail1 = $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_1);
        $sealFail2 = $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_2);
        self::assertNull($sealFail1->manifest);
        self::assertSame('window_dirty', $sealFail1->reason);
        self::assertNull($sealFail2->manifest);
        self::assertSame('window_dirty', $sealFail2->reason);
        self::assertSame($revisionsBefore, $this->db->table('trf_usage_revisions')->count());
        self::assertSame($outboxBefore, $this->db->table('trf_outbox')->count());

        // Restore the opening level (same value 10) -> re-attest and recalculate both windows with the same keys.
        $restored = $this->sample(0, 'opening', '3', 0, '10', $retracted);
        self::assertTrue($this->recordSample($restored));
        $this->attestGauge(0, 2, $opening, $retracted, $restored);

        $recovered1 = $this->aggregateGauge(0, 'recalc-after-retract-w1');
        $recovered2 = $this->aggregateGauge(1, 'recalc-after-retract-w2');
        self::assertSame(CommandResultCode::Succeeded, $recovered1->command->resultCode);
        self::assertSame(CommandResultCode::Succeeded, $recovered2->command->resultCode);
        self::assertTrue($recovered1->replayed);
        self::assertTrue($recovered2->replayed);
        self::assertSame($orig1->revisionId, $recovered1->revisionId);
        self::assertSame($orig2->revisionId, $recovered2->revisionId);
        self::assertSame('10', $recovered1->billable);
        self::assertSame('15', $recovered2->billable);
        self::assertSame('100.000000', $recovered1->command->resultBody['byte_seconds']);
        self::assertSame('150.000000', $recovered2->command->resultBody['byte_seconds']);

        // No extra revision or outbox row created on restore to original level!
        self::assertSame($revisionsBefore, $this->db->table('trf_usage_revisions')->count());
        self::assertSame($outboxBefore, $this->db->table('trf_outbox')->count());

        // Both windows now clear dirty and seal cleanly as generation 2.
        self::assertSame(0, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        $resealed1 = $this->sealGauge(0);
        $resealed2 = $this->sealGauge(1);
        self::assertSame(2, $resealed1->generation);
        self::assertSame(2, $resealed2->generation);
        self::assertSame($sealed1->digest, $resealed1->priorDigest);
        self::assertSame($sealed2->digest, $resealed2->priorDigest);

        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_q08_missing_baseline_vs_confirmed_zero_and_three_levels_e42(): void
    {
        $this->prepareGauge([10, 10]);

        // Only a transition at t=15 in W2, no opening level at all (E4.2/missing-baseline).
        $next = $this->sample(1, 'next', '1', 15, '20');
        self::assertTrue($this->recordSample($next));
        $this->attestGauge(0, 1);
        $this->attestGauge(1, 1, $next);

        self::assertSame('gauge_opening_level_missing', $this->aggregateGauge(0, 'missing-baseline-w1')->reason);
        self::assertSame('gauge_opening_level_missing', $this->aggregateGauge(1, 'missing-baseline-w2')->reason);
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_1)->reason);
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_2)->reason);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());

        // Supply confirmed zero opening level -> W1 avg 0 (zeroBillable=true), W2: 0*5 + 20*5 = 100 -> avg 10.
        $zero = $this->sample(0, 'opening-zero', '1', 0, '0');
        self::assertTrue($this->recordSample($zero));
        $this->attestGauge(0, 1, $zero);

        $res1 = $this->aggregateGauge(0, 'missing-baseline-w1');
        $res2 = $this->aggregateGauge(1, 'missing-baseline-w2');
        self::assertSame('0', $res1->billable);
        self::assertSame('0.000000', $res1->command->resultBody['byte_seconds']);
        self::assertSame('10', $res2->billable);
        self::assertSame('100.000000', $res2->command->resultBody['byte_seconds']);

        self::assertTrue($this->sealGauge(0)->zeroBillable);
        self::assertFalse($this->sealGauge(1)->zeroBillable);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_q08_access_boundaries_foreign_source_foreign_subject_case_variant_uuids_and_conflicts(): void
    {
        $this->prepareGauge([10, 10]);

        $opening = $this->sample(0, 'opening', '1', 0, '10');
        $foreignSource = Fixture::ref('source', 'foreign-worker');

        // Foreign source cannot record a gauge sample.
        $this->assertGaugeRejected('gauge_series_unavailable', fn () => $this->app->make(StorageGauge::class)->recordGauge(
            Fixture::SPACE, $foreignSource, $opening,
        ));
        self::assertSame(0, $this->db->table('trf_gauge_samples')->count());

        // Sample at event_at == window.ends_at is rejected (half-open [start, end)).
        $outside = $this->sample(0, 'outside', '1', 10, '10');
        $this->assertGaugeRejected('gauge_sample_outside_window', fn () => $this->recordSample($outside));
        self::assertSame(0, $this->db->table('trf_gauge_samples')->count());

        // Uppercase space/window UUIDs are normalized cleanly on recordGauge & aggregate.
        self::assertTrue($this->app->make(StorageGauge::class)->recordGauge(
            strtoupper(Fixture::SPACE), Fixture::ref('source', 'worker'), $opening,
        ));

        // Out-of-order revision (rev 3 before rev 2) and conflicting digest on rev 1 are rejected with 0 side effects.
        $rev2 = $this->sample(0, 'opening', '2', 0, '12', $opening);
        $rev3 = $this->sample(0, 'opening', '3', 0, '14', $rev2);
        $this->assertGaugeRejected('predecessor_expected', fn () => $this->recordSample($rev3));
        $conflictingRev1 = $this->sample(0, 'opening', '1', 0, '99');
        $this->assertGaugeRejected('gauge_sample_conflict', fn () => $this->recordSample($conflictingRev1));
        self::assertSame(1, $this->db->table('trf_gauge_samples')->count());

        $this->attestGauge(0, 1, $opening);

        // Foreign source cannot aggregate.
        $queryA = Fixture::query('A');
        $series = Fixture::ref('series', 'storage');
        $foreignIdentity = CommandIdentity::fromPayload(
            $queryA->space, $foreignSource, StorageGauge::AGGREGATE, 'foreign-agg',
            StorageGauge::aggregateInput($queryA, self::WINDOW_1, $series, $this->gaugeApproval),
        );
        $this->fixture->digest = $foreignIdentity->inputDigest;
        $foreignAgg = $this->app->make(StorageGauge::class)->aggregate($foreignIdentity, $queryA, self::WINDOW_1, $series, $this->gaugeApproval);
        self::assertSame(CommandResultCode::Rejected, $foreignAgg->command->resultCode);
        self::assertSame('gauge_series_unavailable', $foreignAgg->reason);
        self::assertSame(0, $this->db->table('trf_usage_revisions')->count());

        // Uppercase window UUID succeeds for authorized source.
        $upperIdentity = $this->fixture->identity(
            $queryA, StorageGauge::AGGREGATE, 'upper-agg', StorageGauge::aggregateInput($queryA, strtoupper(self::WINDOW_1), $series, $this->gaugeApproval),
        );
        $agg = $this->app->make(StorageGauge::class)->aggregate($upperIdentity, $queryA, strtoupper(self::WINDOW_1), $series, $this->gaugeApproval);
        self::assertSame(CommandResultCode::Succeeded, $agg->command->resultCode);
        self::assertSame('10', $agg->billable);

        // Foreign subject (B) cannot read A's gauge fact via ReadUsage::explain.
        $fact = new UsageFact(
            Fixture::ref('source', 'worker'), (string) $agg->factId, null, $this->meterId, 'byte', '10',
            $this->gaugeStart, $this->gaugeStart->modify('+10 seconds'), $series,
        );
        self::assertSame(['reason' => 'fact_unavailable'], $this->app->make(ReadUsage::class)->explain($fact, 1, Fixture::query('B')));

        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_q08_e42_three_levels_10_30_5_gib_on_postgres(): void
    {
        $this->prepareGauge([180], GaugeMetric::TimeWeightedAverage);

        $s1 = $this->sample(0, 'l1', '1', 0, '10737418240');
        $s2 = $this->sample(0, 'l2', '2', 60, '32212254720');
        $s3 = $this->sample(0, 'l3', '3', 120, '5368709120');
        self::assertTrue($this->recordSample($s1));
        self::assertTrue($this->recordSample($s2));
        self::assertTrue($this->recordSample($s3));
        $this->attestGauge(0, 1, $s1, $s2, $s3);

        $res = $this->aggregateGauge(0, 'three-levels');
        self::assertSame(CommandResultCode::Succeeded, $res->command->resultCode);
        self::assertSame('2899102924800.000000', $res->command->resultBody['byte_seconds']);
        self::assertSame('16106127360', $res->command->resultBody['time_weighted_avg']);
        self::assertSame('32212254720', $res->command->resultBody['peak']);
        self::assertSame('5368709120', $res->command->resultBody['latest']);
        self::assertSame('16106127360', $res->billable);

        $manifest = $this->sealGauge(0);
        self::assertSame(1, $manifest->generation);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    public function test_q08_retracting_opening_when_late_sample_exists_only_invalidates_first_window(): void
    {
        $this->prepareGauge([10, 10]);

        $opening = $this->sample(0, 'opening', '1', 0, '10');
        $late = $this->sample(0, 'late', '2', 5, '30');
        $next = $this->sample(1, 'next', '1', 15, '20');
        self::assertTrue($this->recordSample($opening));
        self::assertTrue($this->recordSample($late));
        self::assertTrue($this->recordSample($next));
        $this->attestGauge(0, 1, $opening, $late);
        $this->attestGauge(1, 1, $next);

        $orig1 = $this->aggregateGauge(0, 'orig-w1');
        $orig2 = $this->aggregateGauge(1, 'orig-w2');
        self::assertSame(['20', '25'], [$orig1->billable, $orig2->billable]);
        $this->sealGauge(0);
        $sealed2 = $this->sealGauge(1);

        $revisionsBefore = $this->db->table('trf_usage_revisions')->count();

        // Retract opening at t=0: only W1 [0,10) loses its opening level; W2 [10,20) still carries level 30 from t=5!
        $retracted = $this->sample(0, 'opening', '3', 0, null, $opening);
        self::assertTrue($this->recordSample($retracted));
        self::assertSame(1, $this->db->table('trf_stream_windows')->where('dirty', true)->count());
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_1)->value('status'));
        self::assertSame('sealed', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_2)->value('status'));
        self::assertSame($sealed2->digest, $this->sealGauge(1)->digest);

        $this->attestGauge(0, 2, $opening, $late, $retracted);
        $failed1 = $this->aggregateGauge(0, 'w1-missing-after-retract');
        self::assertSame(CommandResultCode::Rejected, $failed1->command->resultCode);
        self::assertSame('gauge_opening_level_missing', $failed1->reason);
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_1)->reason);

        // Restore opening level 10 -> W1 recalculates to avg 20 with NO extra revision and seals cleanly.
        $restored = $this->sample(0, 'opening', '4', 0, '10', $retracted);
        self::assertTrue($this->recordSample($restored));
        $this->attestGauge(0, 2, $opening, $late, $retracted, $restored);

        $recovered1 = $this->aggregateGauge(0, 'w1-missing-after-retract');
        self::assertSame(CommandResultCode::Succeeded, $recovered1->command->resultCode);
        self::assertTrue($recovered1->replayed);
        self::assertSame($orig1->revisionId, $recovered1->revisionId);
        self::assertSame('20', $recovered1->billable);
        self::assertSame($revisionsBefore, $this->db->table('trf_usage_revisions')->count());
        self::assertSame(2, $this->sealGauge(0)->generation);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    private function seedCatalogAndCalendar(): void
    {
        $this->db->table('trf_spaces')->insert([
            'id' => Fixture::SPACE, 'seller_namespace' => 'fixture', 'seller_type' => 'seller',
            'seller_external_id' => 'seller', 'environment' => 'test', 'namespace' => 'fixture', 'space_key' => 'quotas',
        ]);
        $plan = (string) Str::uuid();
        $feature = (string) Str::uuid();
        $this->db->table('trf_plans')->insert([
            'space_id' => Fixture::SPACE, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Storage',
        ]);
        $this->db->table('trf_features')->insert([
            'space_id' => Fixture::SPACE, 'id' => $feature, 'feature_key' => 'tokens', 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => false, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => Fixture::ref('schema', 'builtin')->key(), 'config_schema_version' => '1',
        ]);
        $draft = $this->app->make(CatalogStore::class)->createDraft(Fixture::SPACE, $plan, 1, terms: [
            'tokens' => ['featureId' => $feature, 'ruleState' => RuleState::Unlimited, 'overridePolicy' => OverridePolicy::Forbidden],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $published = $publisher->publish(
            Fixture::SPACE,
            $draft,
            2,
            'publish',
            $this->proof(PublishPlanVersion::ACTION, $draft, 'publish', $publisher->input(Fixture::SPACE, $draft), 2),
        );
        self::assertNull($published->rejection);

        $basis = Fixture::ref('basis', 'storage-M1');
        $payer = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'storage-agreement');
        foreach (['A', 'B'] as $school) {
            $subject = Fixture::query($school)->beneficiary;
            $assignInput = AssignPlan::input(
                $draft, $subject, $this->start, null, $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer,
            );
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE, $school, $draft, $subject, $this->start, null, 0, 'assign-'.$school,
                $this->proof(AssignPlan::ACTION, $school, 'assign-'.$school, $assignInput),
                $evidence, slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basis, overageBasis: $basis, payer: $payer,
            );
            self::assertNull($assigned->rejection);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);
    }

    private function seedHead(string $kind, string $key): void
    {
        $this->db->table('trf_authority_heads')->insert([
            'space_id' => Fixture::SPACE, 'authority_ref' => Fixture::ref('authority', 'identity')->key(),
            'stream_scope_ref' => Fixture::ref('stream', 'schools')->key(), 'head_kind' => $kind, 'scope_key' => $key,
            'epoch' => 1, 'observed_through' => 1, 'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
        ]);
    }

    /** @param list<int> $durations */
    private function prepareGauge(array $durations, GaugeMetric $metric = GaugeMetric::TimeWeightedAverage): void
    {
        $this->meterId = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $this->meterId,
            'meter_key' => 'byte',
            'version' => 'v1',
            'unit' => 'byte',
            'scale' => 0,
            'aggregation' => MeterAggregation::StorageGauge->value,
            'dimension_schema' => '{}',
            'handler_id' => 'byte',
            'handler_version' => 'v1',
            'digest' => str_repeat('b', 64),
        ]);

        $basis = Fixture::ref('basis', 'storage-M1');
        $payer = Fixture::ref('payer', 'M1');
        $cap = '99999999999999999999999999999999999999';
        $consent = [
            'storage-bucket', $basis, $payer, $payer, Fixture::ref('agreement', 'storage'), '1',
            Fixture::ref('component', 'storage'), $this->meterId, 'byte', $cap, $this->calendar,
            'postpaid', Fixture::ref('evidence', 'storage'), str_repeat('c', 64),
            $this->start, null, Fixture::ref('price', 'byte-v1'), 'v1',
        ];
        $approval = $this->app->make(ConfigureFunding::class)->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'storage', 'storage-consent', ConfigureFunding::consentInput(...$consent)),
            0, ...$consent,
        );
        self::assertSame(CommandResultCode::Succeeded, $approval->resultCode);
        self::assertNotNull($approval->resultRef);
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
            $series = new GaugeSeries(Fixture::ref('series', 'storage'), $this->meterId, $source, $basis, $metric);
            $inputs->registerWindow(
                Fixture::SPACE, self::windowId($index), 'storage', 'storage-'.$index, $from, $end,
                [$basis], ['input-'.$index => $source], gaugeSeries: [$series],
            );
            $from = $end;
        }
    }

    private static function windowId(int $index): string
    {
        return [self::WINDOW_1, self::WINDOW_2, self::WINDOW_3][$index];
    }

    private function sample(
        int $index,
        string $key,
        string $seq,
        int $offset,
        ?string $bytes,
        ?GaugeSample $prior = null,
        ?Ref $correction = null,
    ): GaugeSample {
        return new GaugeSample(
            Fixture::ref('series', 'storage'),
            $key,
            ($prior?->revision ?? 0) + 1,
            $this->gaugeStart->modify(sprintf('%+d seconds', $offset)),
            $bytes === null ? GaugeSampleState::Retracted : GaugeSampleState::Active,
            $bytes,
            self::windowId($index),
            'input-'.$index,
            $seq,
            $prior?->position->digest,
            $correction,
        );
    }

    private function recordSample(GaugeSample $sample, ?GaugeSample $replacement = null): bool
    {
        return $this->app->make(StorageGauge::class)->recordGauge(
            Fixture::SPACE, Fixture::ref('source', 'worker'), $sample, $replacement,
        );
    }

    private function attestGauge(int $index, int $generation, GaugeSample ...$samples): void
    {
        $pairs = array_map(static fn (GaugeSample $sample): array => [$sample->position->sequence, $sample->position->digest], $samples);
        $this->app->make(RecordSourceInput::class)->attest(
            Fixture::SPACE,
            self::windowId($index),
            'input-'.$index,
            Fixture::ref('source', 'worker'),
            $generation,
            $pairs[0][0] ?? null,
            $pairs === [] ? null : $pairs[array_key_last($pairs)][0],
            (string) count($pairs),
            DeliveryDigest::pairs($pairs),
            $this->gaugeStart->modify('+1 hour'),
        );
    }

    private function aggregateGauge(int $index, string $operation): AllocationResult
    {
        $query = Fixture::query('A');
        $window = self::windowId($index);
        $series = Fixture::ref('series', 'storage');
        $identity = $this->fixture->identity(
            $query, StorageGauge::AGGREGATE, $operation, StorageGauge::aggregateInput($query, $window, $series, $this->gaugeApproval),
        );

        return $this->app->make(StorageGauge::class)->aggregate($identity, $query, $window, $series, $this->gaugeApproval);
    }

    private function sealGauge(int $index): WindowManifest
    {
        $window = self::windowId($index);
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

    /** @param array<string, mixed> $payload */
    private function proof(string $kind, string $target, string $key, array $payload, int $expected = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $source = Fixture::ref('source', 'admin');
        $digest = AdminProof::digest($actor, $source, Fixture::SPACE, $kind, $target, $key, $expected, $payload);

        return new AdminProof($actor, $source, Fixture::SPACE, $kind, $target, $key, $digest, $this->start->modify('+30 days'));
    }
}
