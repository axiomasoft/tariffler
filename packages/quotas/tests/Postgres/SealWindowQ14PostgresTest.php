<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\BillingRouteSupport;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Enums\GaugeMetric;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\ConfigureFunding;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Testkit\Barrier;
use Throwable;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class SealWindowQ14PostgresTest extends TestCase
{
    private const string WINDOW_MAIN = '00000000-0000-4000-8000-000000001401';

    private const string WINDOW_EMPTY = '00000000-0000-4000-8000-000000001402';

    private const string WINDOW_COVERED = '00000000-0000-4000-8000-000000001403';

    private const string WINDOW_REVERSED = '00000000-0000-4000-8000-000000001404';

    private const string WINDOW_GAUGE = '00000000-0000-4000-8000-000000001405';

    private const string FOREIGN_SPACE = '00000000-0000-4000-8000-000000009999';

    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

    private FundingCalendar $calendar;

    private DateTimeImmutable $periodStart;

    private DateTimeImmutable $periodEnd;

    private DateTimeImmutable $factTime;

    private Ref $seller;

    private Ref $billiumSource;

    private Ref $workerSource;

    private FeedScope $scope;

    /** @var list<Process> */
    private array $workers = [];

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q14_'.bin2hex(random_bytes(6));
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        $this->fixture = Fixture::configure($this->app, $this->schema);
        $this->db = CentralConnection::database();
        $this->direct = CentralConnection::database(direct: true);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());

        $this->calendar = new FundingCalendar(Fixture::ref('calendar', 'utc'), 'v1', 'UTC');
        $this->seller = Fixture::ref('seller', 'seller');
        $this->billiumSource = Fixture::ref('source', 'billium');
        $this->workerSource = Fixture::ref('source', 'worker');
        $this->scope = new FeedScope(Fixture::SPACE, 'flex-q14-inst', $this->seller, 'test', $this->billiumSource);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->direct)) {
                while ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
                }
                foreach ($this->workers as $worker) {
                    $worker->stop(0);
                }
                DB::purge('pgsql::direct');
                if ($this->db->table('trf_pools')->where('mode', PoolMode::Capacity->value)->exists()) {
                    $this->db->statement("DROP SCHEMA $this->schema CASCADE");
                } else {
                    self::assertSame(0, Artisan::call('migrate:reset', ['--database' => 'pgsql', '--force' => true]), Artisan::output());
                    $this->db->getSchemaBuilder()->dropIfExists('migrations');
                    $this->db->statement("DROP SCHEMA $this->schema");
                }
                DB::purge('pgsql');
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * Z9 + E3.4/gap + E3.4/ack-missing + E3.4/reverse-to-zero + E4.4/late:
     * - Producer attests 1..3; only 1 (paid -> out_seq=1) and 3 (paid -> out_seq=2) arrive; input 2 is missing.
     * - SealWindow blocks with source_input_gap (0 manifests, generation unchanged).
     * - Restore input 2 via recordNoUsage (idempotent repeat + conflict check).
     * - Using real DatabaseDeliveryEvidence + BillableFeedV2::acknowledge (trf_delivery_receipts):
     *   ACK only out_seq=1 -> missing ACK 2 blocks with delivery_ack_missing (0 manifests).
     * - Deliver ACK 2 -> SealWindow produces single g1 manifest (input_count=3, out_through=2, bills_count=2).
     * - Late correction (reverse-to-zero 300 -> 0 on fact 1, source_seq=4) emits out_seq=3 (export_revision=2, qty=0),
     *   reopens window; seal blocks on source_attestation_missing, then delivery_ack_missing, keeping g1 intact.
     * - Deliver ACK 3 -> SealWindow produces g2 with priorDigest === g1->digest, LockOrder windows -> outbox_sequences.
     */
    public function test_z9_e34_gap_ack_missing_reverse_to_zero_and_g2_links_immutable_g1(): void
    {
        $this->seedFunding('600', '1000', self::WINDOW_MAIN);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $feed = $this->app->make(BillableFeedV2::class);
        $seal = $this->app->make(SealWindow::class);

        $p1 = $this->pos(self::WINDOW_MAIN, '1', 'paid-1');
        $p2 = $this->pos(self::WINDOW_MAIN, '2', 'no-usage-2');
        $p3 = $this->pos(self::WINDOW_MAIN, '3', 'paid-3');
        $p4 = $this->pos(self::WINDOW_MAIN, '4', 'reverse-to-zero-4');

        // Producer attests 1..3.
        $g1Pairs = [[$p1->sequence, $p1->digest], [$p2->sequence, $p2->digest], [$p3->sequence, $p3->digest]];
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '3',
            '3',
            DeliveryDigest::pairs($g1Pairs),
            $this->periodEnd,
            Fixture::ref('repair', 'z9-restore-2'),
        ));

        // Only inputs 1 and 3 arrive:
        // Fact 1 (A): 1300 total -> 1000 included + 300 billable -> out_seq=1
        $hold1 = $this->reserve('A', 'work-1', '1300', ['1000', '300']);
        $fact1 = $this->fact('fact-1', '1300', 'work-1', $hold1, [$p1]);
        $settled1 = $this->settle('A', $hold1, $fact1, 'settle-1');
        self::assertSame(['1000', '300', '0'], [$settled1->included, $settled1->billable, $settled1->unresolved], $settled1->reason ?? json_encode($settled1->command->resultBody));

        // Fact 3 (B): 200 total -> 0 included + 200 billable -> out_seq=2
        $hold3 = $this->reserve('B', 'work-3', '200', ['0', '200']);
        $fact3 = $this->fact('fact-3', '200', 'work-3', $hold3, [$p3]);
        $settled3 = $this->settle('B', $hold3, $fact3, 'settle-3');
        self::assertSame(['0', '200', '0'], [$settled3->included, $settled3->billable, $settled3->unresolved], $settled3->reason ?? json_encode($settled3->command->resultBody));

        // Gap check (E3.4/gap & Z9): without input 2, seal is blocked even before ACK check.
        $blockedGap = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN);
        self::assertNull($blockedGap->manifest);
        self::assertSame('source_input_gap', $blockedGap->reason);
        self::assertSame('worker/period', $blockedGap->partition);
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Restore input 2 under the same sequence key.
        self::assertTrue($inputs->recordNoUsage(Fixture::SPACE, $this->workerSource, $p2, 'provider-no-effect'));
        self::assertFalse($inputs->recordNoUsage(Fixture::SPACE, $this->workerSource, $p2, 'provider-no-effect'));
        try {
            $inputs->recordNoUsage(Fixture::SPACE, $this->workerSource, $this->pos(self::WINDOW_MAIN, '2', 'other-digest'), 'provider-no-effect');
            self::fail('Conflicting digest on source_seq=2 must be rejected.');
        } catch (CatalogRejection $e) {
            self::assertSame('source_position_conflict', $e->getMessage());
        }

        // Read boundary and lines via BillableFeedV2.
        $boundary = $feed->openWindow($this->scope, self::WINDOW_MAIN);
        self::assertSame('2', $boundary->outThrough);
        $lines = $feed->readPage($this->scope, $boundary, '0', 10)->lines;
        self::assertCount(2, $lines);
        [$line1, $line2] = $lines;
        self::assertSame(['1', '1', '300'], [$line1->outSeq, $line1->exportRevision, $line1->quantity]);
        self::assertSame(['2', '1', '200'], [$line2->outSeq, $line2->exportRevision, $line2->quantity]);

        // E3.4/ack-missing: acknowledge only out_seq=1, leave ACK 2 missing.
        $ack1 = $feed->acknowledge($this->scope, $boundary, new FeedAcknowledgementRequest(
            $line1->outboxId,
            $line1->outSeq,
            $line1->digest,
            'billium-rcpt-1',
        ));
        self::assertSame(FeedAckOutcome::Recorded, $ack1->outcome);

        $blockedAck = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN);
        self::assertNull($blockedAck->manifest);
        self::assertSame('delivery_ack_missing', $blockedAck->reason);
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Deliver ACK 2 via BillableFeedV2 -> seal produces single g1 manifest.
        $ack2 = $feed->acknowledge($this->scope, $boundary, new FeedAcknowledgementRequest(
            $line2->outboxId,
            $line2->outSeq,
            $line2->digest,
            'billium-rcpt-2',
        ));
        self::assertSame(FeedAckOutcome::Recorded, $ack2->outcome);

        $g1 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($g1);
        self::assertSame([1, null, false, '2', '2'], [
            $g1->generation,
            $g1->priorDigest,
            $g1->zeroBillable,
            $g1->billsCount,
            $g1->outThrough,
        ]);
        $g1Body = json_decode($g1->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame('3', $g1Body['input_count']);
        self::assertSame('3', $g1Body['inputs'][0]['count']);
        self::assertSame('z9-restore-2', $g1Body['inputs'][0]['repair_ref']['external_id']);
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Late correction (E3.4/reverse-to-zero + E4.4/late): fact 1 corrected 1300 -> 900 (900 included, 0 billable).
        $rev2Fact = $this->fact('fact-1', '900', 'work-1', $hold1, [$p4], revision: 2, supersedes: $settled1->digest);
        $corrected = $this->correct('A', $rev2Fact, 'correct-fact-1-to-zero');
        self::assertSame(['900', '0', '0'], [$corrected->included, $corrected->billable, $corrected->unresolved]);
        // Repeat correction is idempotent (no duplicate outbox row).
        self::assertTrue($this->correct('A', $rev2Fact, 'repeat-correct-fact-1-to-zero')->replayed);

        // Window reopened with out_through=3, line 3 is explicit zero revision for line1->factId.
        $reopened = $feed->openWindow($this->scope, self::WINDOW_MAIN);
        self::assertSame(['open', 1, '3'], [$reopened->window->status, $reopened->window->generation, $reopened->outThrough]);
        $newLines = $feed->readPage($this->scope, $reopened, '2', 10)->lines;
        self::assertCount(1, $newLines);
        [$line3] = $newLines;
        self::assertSame([$line1->factId, '3', '2', '0'], [$line3->factId, $line3->outSeq, $line3->exportRevision, $line3->quantity]);

        // Without g2 attestation, seal blocks with source_attestation_missing.
        self::assertSame('source_attestation_missing', $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->reason);
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Attest g2 (1..4) -> without ACK 3, seal blocks with delivery_ack_missing.
        $g2Pairs = [...$g1Pairs, [$p4->sequence, $p4->digest]];
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            2,
            '1',
            '4',
            '4',
            DeliveryDigest::pairs($g2Pairs),
            $this->periodEnd,
        ));
        self::assertSame('delivery_ack_missing', $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->reason);
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Deliver ACK 3 -> seal produces g2 linking immutable g1 and verifies LockOrder.
        $ack3 = $feed->acknowledge($this->scope, $reopened, new FeedAcknowledgementRequest(
            $line3->outboxId,
            $line3->outSeq,
            $line3->digest,
            'billium-rcpt-3',
        ));
        self::assertSame(FeedAckOutcome::Recorded, $ack3->outcome);

        $this->direct->enableQueryLog();
        $g2 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        $locks = array_values(array_filter(
            array_column($this->direct->getQueryLog(), 'query'),
            static fn (string $sql): bool => str_contains($sql, 'for no key update'),
        ));
        $this->direct->disableQueryLog();

        self::assertNotNull($g2);
        $this->assertLockOrder($locks, ['trf_stream_windows', 'trf_outbox_sequences']);
        self::assertSame([2, $g1->digest, false, '2', '3'], [
            $g2->generation,
            $g2->priorDigest,
            $g2->zeroBillable,
            $g2->billsCount,
            $g2->outThrough,
        ]);
        $g2Body = json_decode($g2->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame('4', $g2Body['input_count']);
        self::assertSame(2, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    /**
     * E3.4/empty vs E4.4/covered vs E3.4/reverse-to-zero:
     * - Empty window: input_count=0, zero_billable=true, bills_count=0, out_through=0, visible in listWindows.
     * - Covered window: input_count=1 (800 included, 0 billable), zero_billable=true, bills_count=0, out_through=0.
     * - Reverse-to-zero window: input_count=2 (300->0), zero_billable=false, bills_count=1, out_through=2, explicit rev2=0.
     */
    public function test_e34_empty_vs_e44_covered_vs_reverse_to_zero_distinguishable_manifests(): void
    {
        $this->seedFunding('300', '1000', self::WINDOW_COVERED);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $feedV1 = $this->app->make(BillableFeed::class);
        $feedV2 = $this->app->make(BillableFeedV2::class);
        $seal = $this->app->make(SealWindow::class);

        // 1. Register and seal EMPTY window (E3.4/empty, E4.4/empty).
        $inputs->registerWindow(
            Fixture::SPACE,
            self::WINDOW_EMPTY,
            'M-empty',
            '2026-11-empty',
            $this->periodStart,
            $this->periodEnd,
            [Fixture::ref('basis', 'M-empty')],
            ['worker/empty' => $this->workerSource],
            seller: $this->seller,
            environment: 'test',
            billiumSource: $this->billiumSource,
        );
        self::assertSame('source_attestation_missing', $seal->seal(Fixture::SPACE, self::WINDOW_EMPTY)->reason);
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_EMPTY,
            'worker/empty',
            $this->workerSource,
            1,
            null,
            null,
            '0',
            DeliveryDigest::pairs([]),
            $this->periodEnd,
        ));
        $emptyManifest = $seal->seal(Fixture::SPACE, self::WINDOW_EMPTY)->manifest;
        self::assertNotNull($emptyManifest);
        $emptyBody = json_decode($emptyManifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame([1, true, '0', '0', '0'], [
            $emptyManifest->generation,
            $emptyManifest->zeroBillable,
            $emptyManifest->billsCount,
            $emptyManifest->outThrough,
            $emptyBody['input_count'],
        ]);
        self::assertContains(self::WINDOW_EMPTY, array_column($feedV1->listWindows(Fixture::SPACE), 'id'));

        // 2. Covered window (E4.4/covered): 1 input, physical=800, included=800, billable=0.
        $pCov = $this->pos(self::WINDOW_COVERED, '1', 'covered-800');
        $holdCov = $this->reserve('A', 'cov-work', '800');
        $factCov = $this->fact('cov-fact', '800', 'cov-work', $holdCov, [$pCov]);
        $settledCov = $this->settle('A', $holdCov, $factCov, 'settle-cov');
        self::assertSame(['800', '0', '0'], [$settledCov->included, $settledCov->billable, $settledCov->unresolved]);
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_COVERED,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '1',
            '1',
            DeliveryDigest::pairs([[$pCov->sequence, $pCov->digest]]),
            $this->periodEnd,
        ));
        $coveredManifest = $seal->seal(Fixture::SPACE, self::WINDOW_COVERED)->manifest;
        self::assertNotNull($coveredManifest);
        $coveredBody = json_decode($coveredManifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame([1, true, '0', '0', '1'], [
            $coveredManifest->generation,
            $coveredManifest->zeroBillable,
            $coveredManifest->billsCount,
            $coveredManifest->outThrough,
            $coveredBody['input_count'],
        ]);

        // Empty vs covered differ by input_count (0 vs 1) and digest despite both having zero_billable=true, out_through=0.
        self::assertNotSame($emptyBody['input_count'], $coveredBody['input_count']);
        self::assertNotSame($emptyManifest->digest, $coveredManifest->digest);

        // 3. Reverse-to-zero window (E3.4/reverse-to-zero): 500 -> 200+300 (out_seq=1), then corrected to 150 -> 150+0 (out_seq=2, rev2, qty=0).
        $this->seedReverseToZeroWindow(self::WINDOW_REVERSED);

        $boundaryRev = $feedV2->openWindow($this->scope, self::WINDOW_REVERSED);
        self::assertSame('2', $boundaryRev->outThrough);
        $revLines = $feedV2->readPage($this->scope, $boundaryRev, '0', 10)->lines;
        self::assertCount(2, $revLines);
        self::assertSame(['1', '1', '300'], [$revLines[0]->outSeq, $revLines[0]->exportRevision, $revLines[0]->quantity]);
        self::assertSame(['2', '2', '0'], [$revLines[1]->outSeq, $revLines[1]->exportRevision, $revLines[1]->quantity]);
        foreach ($revLines as $idx => $line) {
            self::assertSame(FeedAckOutcome::Recorded, $feedV2->acknowledge($this->scope, $boundaryRev, new FeedAcknowledgementRequest(
                $line->outboxId,
                $line->outSeq,
                $line->digest,
                'billium-rev-rcpt-'.($idx + 1),
            ))->outcome);
        }
        $reversedManifest = $seal->seal(Fixture::SPACE, self::WINDOW_REVERSED)->manifest;
        self::assertNotNull($reversedManifest);
        $reversedBody = json_decode($reversedManifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame([1, false, '1', '2', '2'], [
            $reversedManifest->generation,
            $reversedManifest->zeroBillable,
            $reversedManifest->billsCount,
            $reversedManifest->outThrough,
            $reversedBody['input_count'],
        ]);
    }

    /**
     * Separate runs for each blocker required by Q14:
     * 1. Unfinished attempt (Held / PendingReconciliation) -> open_window_work -> settle & seal -> g1.
     * 2. Disputed 40 (540 over 200+300) -> unresolved_allocation -> resolve & seal -> g1.
     * 3. Dirty gauge window (Q08 StorageGauge integration) -> window_dirty -> aggregate & seal -> g1 with series_revision_digest.
     */
    public function test_separate_blockers_open_work_unresolved_40_and_dirty_gauge_q08(): void
    {
        $this->seedFunding('300', '200', self::WINDOW_MAIN);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $feed = $this->app->make(BillableFeedV2::class);
        $seal = $this->app->make(SealWindow::class);

        // Blocker 1: Unfinished attempt escalated to PendingReconciliation.
        $hold = $this->reserve('A', 'pending-work', '500', ['200', '300']);
        $this->db->table('trf_reservations')->where('id', $hold->reservationId)
            ->update(['lease_until' => CatalogStore::timestamp($this->periodStart->modify('-1 minute'))]);
        [$swept] = ($this->app->make(SweepReservations::class))();
        self::assertSame(ReservationState::PendingReconciliation, $swept->state);

        $blockedWork = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN);
        self::assertNull($blockedWork->manifest);
        self::assertSame('open_window_work', $blockedWork->reason);
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Blocker 2: Settle 540 against 200+300 -> disputed 40 (unresolved_allocation).
        $p1 = $this->pos(self::WINDOW_MAIN, '1', 'disputed-540');
        $fact = $this->fact('disputed-fact', '540', 'pending-work', $hold, [$p1]);
        $settled = $this->settle('A', $hold, $fact, 'settle-disputed-540');
        self::assertSame(['200', '300', '40'], [$settled->included, $settled->billable, $settled->unresolved]);
        self::assertNotNull($settled->unresolvedAllocationId);

        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '1',
            '1',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest]]),
            $this->periodEnd,
        ));
        $boundary = $feed->openWindow($this->scope, self::WINDOW_MAIN);
        [$line] = $feed->readPage($this->scope, $boundary, '0', 10)->lines;
        self::assertSame(FeedAckOutcome::Recorded, $feed->acknowledge($this->scope, $boundary, new FeedAcknowledgementRequest(
            $line->outboxId,
            $line->outSeq,
            $line->digest,
            'billium-disputed-rcpt-1',
        ))->outcome);

        $blockedUnresolved = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN);
        self::assertNull($blockedUnresolved->manifest);
        self::assertSame('unresolved_allocation', $blockedUnresolved->reason);
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Resolve disputed 40 -> now unblocked -> seal succeeds with g1.
        $evidence = new ResolutionEvidence(
            Fixture::query('A'),
            Fixture::ref('evidence', 'verified-40'),
            hash('sha256', 'resolution-40'),
            Fixture::ref('reason', 'absorbed'),
        );
        $resolve = $this->app->make(ResolveAllocation::class);
        $identity = $this->fixture->identity(
            $evidence->controller,
            ResolveAllocation::ACTION,
            'resolve-40',
            ResolveAllocation::input($settled->unresolvedAllocationId, $settled->digest, ResolutionDisposition::PlatformAbsorbed, $evidence),
        );
        $resolved = $resolve->resolveAllocation(
            $identity,
            $settled->unresolvedAllocationId,
            $settled->digest,
            ResolutionDisposition::PlatformAbsorbed,
            $evidence,
        );
        self::assertSame(CommandResultCode::Succeeded, $resolved->command->resultCode);
        self::assertSame('40', $resolved->quantity);

        $g1 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($g1);
        self::assertSame([1, '1', '1'], [$g1->generation, $g1->billsCount, $g1->outThrough]);

        // Blocker 3: Dirty gauge window (Q08 StorageGauge integration).
        $this->seedDirtyGaugeWindowAndVerifySeal();
    }

    /**
     * Transaction abort before commit, lost response after commit (idempotent replay),
     * and 2-process concurrent SealWindow::seal() race on PG19.
     */
    public function test_seal_transaction_pre_commit_abort_post_commit_replay_and_two_process_race(): void
    {
        $this->seedFunding('300', '1000', self::WINDOW_MAIN);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $seal = $this->app->make(SealWindow::class);

        // Prepare covered window ready to seal (1 input, 0 billable).
        $p1 = $this->pos(self::WINDOW_MAIN, '1', 'tx-test-covered');
        $hold = $this->reserve('A', 'tx-work', '400');
        $fact = $this->fact('tx-fact', '400', 'tx-work', $hold, [$p1]);
        $this->settle('A', $hold, $fact, 'settle-tx');
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '1',
            '1',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest]]),
            $this->periodEnd,
        ));

        // 1. Pre-commit crash: abort right after INSERT into trf_window_manifests inside the transaction.
        $injectCrash = true;
        $this->direct->listen(static function (QueryExecuted $query) use (&$injectCrash): void {
            if ($injectCrash && str_starts_with($query->sql, 'insert into "'.Fixture::PREFIX.'trf_window_manifests"')) {
                $injectCrash = false;
                throw new RuntimeException('simulated crash before commit');
            }
        });
        try {
            $seal->seal(Fixture::SPACE, self::WINDOW_MAIN);
            self::fail('Expected pre-commit crash to roll back.');
        } catch (RuntimeException $e) {
            self::assertSame('simulated crash before commit', $e->getMessage());
        }
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());
        self::assertSame('open', $this->db->table('trf_stream_windows')->where('id', self::WINDOW_MAIN)->value('status'));

        // 2. 2-process concurrent race on the same open window -> both return identical g1, 1 manifest row total.
        [$w1, $in1] = $this->spawnSealWorker(self::WINDOW_MAIN);
        [$w2, $in2] = $this->spawnSealWorker(self::WINDOW_MAIN);
        $in1->write("run\n");
        $in2->write("run\n");
        $in1->close();
        $in2->close();
        $r1 = $this->readWorkerJson($w1);
        $r2 = $this->readWorkerJson($w2);

        self::assertNull($r1['reason']);
        self::assertNull($r2['reason']);
        self::assertSame(1, $r1['generation']);
        self::assertSame(1, $r2['generation']);
        self::assertSame($r1['digest'], $r2['digest']);
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // 3. Post-commit lost response / idempotent repeat: calling seal() again returns identical g1 without creating g2.
        $replayed = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($replayed);
        self::assertSame(1, $replayed->generation);
        self::assertSame($r1['digest'], $replayed->digest);
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());
    }

    /**
     * Rollback check ("Проверка возврата"), observe/checkpoint crash recovery,
     * exact-generation manifest reads, immutability guard, and access boundaries.
     */
    public function test_rollback_and_observe_checkpoint_recovery_exact_generation_reads_and_access_boundaries(): void
    {
        $this->seedFunding('300', '200', self::WINDOW_MAIN);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $seal = $this->app->make(SealWindow::class);

        $authorizer = new class($this->scope) implements FeedScopeAuthorizer
        {
            public function __construct(private readonly FeedScope $allowed) {}

            public function authorize(FeedScope $scope): void
            {
                if ($scope->digest() !== $this->allowed->digest()) {
                    throw new FeedAccessDenied('unauthorized_scope');
                }
            }
        };
        $feed = new DatabaseBillableFeed(
            $this->app->make(StreamStore::class),
            $authorizer,
            new DatabaseDeliveryEvidence($this->app->make(StreamStore::class), $this->scope),
        );

        // Seal g1 with 1 paid line (300).
        $p1 = $this->pos(self::WINDOW_MAIN, '1', 'obs-g1');
        $hold = $this->reserve('A', 'obs-work', '500', ['200', '300']);
        $fact1 = $this->fact('obs-fact', '500', 'obs-work', $hold, [$p1]);
        $settled1 = $this->settle('A', $hold, $fact1, 'settle-obs-1');
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '1',
            '1',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest]]),
            $this->periodEnd,
        ));
        $b1 = $feed->openWindow($this->scope, self::WINDOW_MAIN);
        [$line1] = $feed->readPage($this->scope, $b1, '0', 10)->lines;
        self::assertSame(FeedAckOutcome::Recorded, $feed->acknowledge($this->scope, $b1, new FeedAcknowledgementRequest(
            $line1->outboxId,
            $line1->outSeq,
            $line1->digest,
            'billium-obs-1',
        ))->outcome);
        $g1 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($g1);

        // Simulate crash between observe(g1) and local checkpoint save, while late correction already produces g2.
        $p2 = $this->pos(self::WINDOW_MAIN, '2', 'obs-g2');
        $fact2 = $this->fact('obs-fact', '450', 'obs-work', $hold, [$p2], revision: 2, supersedes: $settled1->digest);
        $this->correct('A', $fact2, 'correct-obs-2');
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            2,
            '1',
            '2',
            '2',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest], [$p2->sequence, $p2->digest]]),
            $this->periodEnd,
        ));
        $b2 = $feed->openWindow($this->scope, self::WINDOW_MAIN);
        [$line2] = $feed->readPage($this->scope, $b2, '1', 10)->lines;
        self::assertSame(FeedAckOutcome::Recorded, $feed->acknowledge($this->scope, $b2, new FeedAcknowledgementRequest(
            $line2->outboxId,
            $line2->outSeq,
            $line2->digest,
            'billium-obs-2',
        ))->outcome);
        $g2 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($g2);

        // Recovery & Rollback check: stop publication, re-read BOTH g1 and g2 by exact generation.
        $readG1 = $feed->manifest($this->scope, self::WINDOW_MAIN, 1);
        $readG2 = $feed->manifest($this->scope, self::WINDOW_MAIN, 2);
        $readMissing = $feed->manifest($this->scope, self::WINDOW_MAIN, 3);

        self::assertEquals($g1, $readG1);
        self::assertEquals($g2, $readG2);
        self::assertNull($readMissing);
        self::assertSame($g1->digest, $readG2->priorDigest);
        self::assertSame('1', $readG1->outThrough);
        self::assertSame('2', $readG2->outThrough);

        // Re-sealing does NOT create g3 or close under a new key.
        $repeatSeal = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertEquals($g2, $repeatSeal);
        self::assertSame(2, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());

        // Immutability guard on trf_window_manifests (SQLSTATE 55000).
        $this->assertSqlState('55000', fn () => $this->db->table('trf_window_manifests')
            ->where('window_id', self::WINDOW_MAIN)->where('generation', 1)->update(['zero_billable' => true]));
        $this->assertSqlState('55000', fn () => $this->db->table('trf_window_manifests')
            ->where('window_id', self::WINDOW_MAIN)->where('generation', 1)->delete());

        // Access boundaries: foreign space on SealWindow returns window_unavailable; unauthorized scope on manifest throws FeedAccessDenied.
        $foreignSeal = $seal->seal(self::FOREIGN_SPACE, self::WINDOW_MAIN);
        self::assertNull($foreignSeal->manifest);
        self::assertSame('window_unavailable', $foreignSeal->reason);

        $rogueScope = new FeedScope(Fixture::SPACE, 'rogue-inst', $this->seller, 'test', $this->billiumSource);
        try {
            $feed->manifest($rogueScope, self::WINDOW_MAIN, 1);
            self::fail('Unauthorized scope must be rejected.');
        } catch (FeedAccessDenied $e) {
            self::assertSame('unauthorized_scope', $e->getMessage());
        }
    }

    private function bindRealDeliveryEvidence(): void
    {
        $this->app->instance(
            DeliveryEvidence::class,
            new DatabaseDeliveryEvidence($this->app->make(StreamStore::class), $this->scope),
        );
    }

    /**
     * @param  numeric-string  $cap
     * @param  numeric-string  $grantMinor
     */
    private function seedFunding(string $cap, string $grantMinor, string $windowId): void
    {
        $now = CommandJournal::now($this->db);
        $this->periodStart = $now->modify('-1 hour');
        $this->periodEnd = $now->modify('+2 hours');
        $this->factTime = $now;

        $this->db->table('trf_spaces')->insert([
            'id' => Fixture::SPACE, 'seller_namespace' => 'fixture', 'seller_type' => 'seller',
            'seller_external_id' => 'seller', 'environment' => 'test', 'namespace' => 'fixture', 'space_key' => 'quotas',
        ]);
        $plan = (string) Str::uuid();
        $feature = (string) Str::uuid();
        $this->db->table('trf_plans')->insert([
            'space_id' => Fixture::SPACE, 'id' => $plan, 'plan_key' => 'school', 'family_key' => 'test', 'title' => 'Tokens',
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

        $this->meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $this->meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);

        $owner = Fixture::ref('owner', 'M1');
        $funding = $this->app->make(ConfigureFunding::class);
        $poolArgs = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-M1', 'pool-M1', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = (string) $poolReceipt->resultRef;

        $grantArgs = ['lot-1', $owner, '1', $grantMinor, $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-1')];
        $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-1', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);

        $basisM1 = Fixture::ref('basis', 'M1');
        $payerM1 = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'M1-agreement');

        foreach (['A', 'B'] as $school) {
            $subject = Fixture::query($school)->beneficiary;
            $assignInput = AssignPlan::input($draft, $subject, $this->periodStart, null, $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1);
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE, $school, $draft, $subject, $this->periodStart, null, 0, 'assign-'.$school,
                $this->proof(AssignPlan::ACTION, $school, 'assign-'.$school, $assignInput), $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1,
            );
            self::assertNull($assigned->rejection);

            $bindArgs = [$assigned->resultRef, $basisM1, 'direct', $subject, $this->meter, $this->pool, $this->periodStart, null, $school, '1300', $this->calendar];
            $bindReceipt = $funding->bindPool(
                $this->proof(ConfigureFunding::BIND_POOL, 'bind-'.$school, 'bind-'.$school, ConfigureFunding::bindingInput(...$bindArgs)),
                0, ...$bindArgs,
            );
            self::assertSame(CommandResultCode::Succeeded, $bindReceipt->resultCode);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consentArgs = ['M1-bucket', $basisM1, $payerM1, $payerM1, Fixture::ref('agreement', 'M1'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', $cap, $this->calendar, 'postpaid',
            $evidence, str_repeat('a', 64), $this->periodStart, null, Fixture::ref('price', 'token-v1'), 'v1'];
        $consentReceipt = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent-M1', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentReceipt->resultCode);

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $windowId,
            'export_partition' => 'M1',
            'period_ref' => 'period-1',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode([$basisM1]),
            'required_inputs' => CanonicalJson::encode((object) ['worker/period' => $this->workerSource]),
            'seller_ref' => $this->seller->key(),
            'environment' => 'test',
            'billium_source_ref' => $this->billiumSource->key(),
        ]);
        $this->db->table('trf_window_sources')->insert([
            'space_id' => Fixture::SPACE,
            'window_id' => $windowId,
            'input_partition' => 'worker/period',
            'source_ref' => $this->workerSource->key(),
        ]);
    }

    private function seedReverseToZeroWindow(string $windowId): void
    {
        $basisRev = Fixture::ref('basis', 'M-rev');
        $payerRev = Fixture::ref('payer', 'M-rev');
        $ownerRev = Fixture::ref('owner', 'M-rev');
        $evidence = Fixture::ref('evidence', 'M-rev-agreement');
        $funding = $this->app->make(ConfigureFunding::class);

        $poolArgs = [$ownerRev, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-M-rev', 'pool-M-rev', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $poolId = (string) $poolReceipt->resultRef;

        $grantArgs = ['lot-rev', $ownerRev, '1', '200', $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-rev')];
        $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $poolId, 'grant-rev', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);

        $versionId = (string) $this->db->table('trf_plan_versions')->sole()->id;
        $subject = Fixture::query('C')->beneficiary;
        $assignInput = AssignPlan::input($versionId, $subject, $this->periodStart, null, $evidence,
            slot: 'C', fundingMode: FundingMode::Direct, includedBasis: $basisRev, overageBasis: $basisRev, payer: $payerRev);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'C', $versionId, $subject, $this->periodStart, null, 0, 'assign-C',
            $this->proof(AssignPlan::ACTION, 'C', 'assign-C', $assignInput), $evidence,
            slot: 'C', fundingMode: FundingMode::Direct, includedBasis: $basisRev, overageBasis: $basisRev, payer: $payerRev,
        );
        self::assertNull($assigned->rejection);

        $bindArgs = [$assigned->resultRef, $basisRev, 'direct', $subject, $this->meter, $poolId, $this->periodStart, null, 'C', '500', $this->calendar];
        $bindReceipt = $funding->bindPool(
            $this->proof(ConfigureFunding::BIND_POOL, 'bind-C', 'bind-C', ConfigureFunding::bindingInput(...$bindArgs)),
            0, ...$bindArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $bindReceipt->resultCode);
        $this->seedHead('subject', $subject->key());

        $consentArgs = ['M-rev-bucket', $basisRev, $payerRev, $payerRev, Fixture::ref('agreement', 'M-rev'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '300', $this->calendar, 'postpaid',
            $evidence, str_repeat('b', 64), $this->periodStart, null, Fixture::ref('price', 'token-v1'), 'v1'];
        $consentReceipt = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M-rev', 'consent-M-rev', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentReceipt->resultCode);

        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $windowId,
            'export_partition' => 'M-rev',
            'period_ref' => 'period-rev',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode([$basisRev]),
            'required_inputs' => CanonicalJson::encode((object) ['worker/rev' => $this->workerSource]),
            'seller_ref' => $this->seller->key(),
            'environment' => 'test',
            'billium_source_ref' => $this->billiumSource->key(),
        ]);
        $this->db->table('trf_window_sources')->insert([
            'space_id' => Fixture::SPACE,
            'window_id' => $windowId,
            'input_partition' => 'worker/rev',
            'source_ref' => $this->workerSource->key(),
        ]);

        $hold = $this->reserve('C', 'rev-work', '500', ['200', '300']);
        $p1 = new SourcePosition($windowId, 'worker/rev', '1', hash('sha256', 'rev-p1'));
        $p2 = new SourcePosition($windowId, 'worker/rev', '2', hash('sha256', 'rev-p2'));
        $fact1 = $this->fact('rev-fact', '500', 'rev-work', $hold, [$p1]);
        $settled = $this->settle('C', $hold, $fact1, 'rev-settle');
        self::assertSame(['200', '300', '0'], [$settled->included, $settled->billable, $settled->unresolved]);

        $fact2 = $this->fact('rev-fact', '150', 'rev-work', $hold, [$p2], revision: 2, supersedes: $settled->digest);
        $corrected = $this->correct('C', $fact2, 'rev-correct');
        self::assertSame(['150', '0', '0'], [$corrected->included, $corrected->billable, $corrected->unresolved]);

        self::assertTrue($this->app->make(RecordSourceInput::class)->attest(
            Fixture::SPACE,
            $windowId,
            'worker/rev',
            $this->workerSource,
            1,
            '1',
            '2',
            '2',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest], [$p2->sequence, $p2->digest]]),
            $this->periodEnd,
        ));
    }

    private function seedDirtyGaugeWindowAndVerifySeal(): void
    {
        $gaugeMeterId = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $gaugeMeterId, 'meter_key' => 'storage', 'version' => 'v1', 'unit' => 'byte',
            'scale' => 0, 'aggregation' => MeterAggregation::StorageGauge->value, 'dimension_schema' => '{}', 'handler_id' => 'storage',
            'handler_version' => 'v1', 'digest' => str_repeat('g', 64),
        ]);

        $basisGauge = Fixture::ref('basis', 'M1');
        $payerGauge = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'M-gauge-agreement');
        $funding = $this->app->make(ConfigureFunding::class);
        $consentArgs = ['M-gauge-bucket', $basisGauge, $payerGauge, $payerGauge, Fixture::ref('agreement', 'M-gauge'), '1',
            Fixture::ref('component', 'storage'), $gaugeMeterId, 'byte', '100', $this->calendar, 'postpaid',
            $evidence, str_repeat('d', 64), $this->periodStart, null, Fixture::ref('price', 'byte-v1'), 'v1'];
        $approval = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M-gauge', 'consent-M-gauge', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $approval->resultCode);
        self::assertNotNull($approval->resultRef);
        $gaugeApproval = new PreapprovedBasis($approval->resultRef, '100', true, false);

        $this->app->instance(BillingRouteSupport::class, new class implements BillingRouteSupport
        {
            public function qualify(Ref $basis, string $meter, string $unit, Ref $priceRef): ?BillingRouteProof
            {
                return new BillingRouteProof('v1', new DateTimeImmutable('+5 minutes'), ['mappingRef' => 'storage-M1']);
            }
        });
        $this->app->forgetInstance(SettleUsage::class);
        $this->app->forgetInstance(CorrectUsage::class);

        $gaugeStart = $this->periodStart;
        $gaugeEnd = $gaugeStart->modify('+10 seconds');
        $series = new GaugeSeries(Fixture::ref('series', 'storage-q14'), $gaugeMeterId, $this->workerSource, $basisGauge, GaugeMetric::TimeWeightedAverage);
        $inputs = $this->app->make(RecordSourceInput::class);
        $inputs->registerWindow(
            Fixture::SPACE,
            self::WINDOW_GAUGE,
            'storage-q14',
            'storage-q14-0',
            $gaugeStart,
            $gaugeEnd,
            [$basisGauge],
            ['gauge/0' => $this->workerSource],
            gaugeSeries: [$series],
            seller: $this->seller,
            environment: 'test',
            billiumSource: $this->billiumSource,
        );

        $opening = new GaugeSample(
            Fixture::ref('series', 'storage-q14'),
            'opening',
            1,
            $gaugeStart,
            GaugeSampleState::Active,
            '0',
            self::WINDOW_GAUGE,
            'gauge/0',
            '1',
        );
        $gauge = $this->app->make(StorageGauge::class);
        self::assertTrue($gauge->recordGauge(Fixture::SPACE, $this->workerSource, $opening));
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_GAUGE,
            'gauge/0',
            $this->workerSource,
            1,
            '1',
            '1',
            '1',
            DeliveryDigest::pairs([[$opening->position->sequence, $opening->position->digest]]),
            $gaugeEnd,
        ));

        // Window is dirty until StorageGauge::aggregate runs -> SealWindow blocks with window_dirty.
        $seal = $this->app->make(SealWindow::class);
        $dirtyRes = $seal->seal(Fixture::SPACE, self::WINDOW_GAUGE);
        self::assertNull($dirtyRes->manifest);
        self::assertSame('window_dirty', $dirtyRes->reason);
        self::assertSame(0, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_GAUGE)->count());

        $query = Fixture::query('A');
        $aggId = $this->fixture->identity(
            $query,
            StorageGauge::AGGREGATE,
            'agg-q14',
            StorageGauge::aggregateInput($query, self::WINDOW_GAUGE, Fixture::ref('series', 'storage-q14'), $gaugeApproval),
        );
        $aggregated = $gauge->aggregate($aggId, $query, self::WINDOW_GAUGE, Fixture::ref('series', 'storage-q14'), $gaugeApproval);
        self::assertSame(CommandResultCode::Succeeded, $aggregated->command->resultCode, $aggregated->reason ?? json_encode($aggregated->command->resultBody));

        $gaugeManifest = $seal->seal(Fixture::SPACE, self::WINDOW_GAUGE)->manifest;
        self::assertNotNull($gaugeManifest);
        $gaugeBody = json_decode($gaugeManifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertArrayHasKey('series_revision_digest', $gaugeBody);
        self::assertNotEmpty($gaugeBody['series_revision_digest']);
        self::assertSame('1', $gaugeBody['input_count']);
        self::assertTrue($gaugeManifest->zeroBillable);
    }

    private function seedHead(string $kind, string $key): void
    {
        $this->db->table('trf_authority_heads')->insert([
            'space_id' => Fixture::SPACE, 'authority_ref' => Fixture::ref('authority', 'identity')->key(),
            'stream_scope_ref' => Fixture::ref('stream', 'schools')->key(), 'head_kind' => $kind, 'scope_key' => $key,
            'epoch' => 1, 'observed_through' => 1, 'proof_policy_version' => '1', 'blocked' => false, 'stream_gap' => false,
        ]);
    }

    /**
     * @param  numeric-string  $quantity
     * @param  array{numeric-string, numeric-string}|null  $split
     */
    private function reserve(string $school, string $work, string $quantity, ?array $split = null): ReservationReceipt
    {
        $query = Fixture::query($school);
        $reserve = $this->app->make(ReserveUsage::class);
        $id = $this->fixture->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $this->meter, $quantity));
        $hold = $reserve->reserve($id, $query, $this->meter, $quantity);
        self::assertNotNull($hold->reservationId);
        self::assertNotNull($hold->stateVersion);
        self::assertNotNull($hold->fence);
        if ($split !== null) {
            self::assertSame($split, [$hold->includedMax, $hold->billableMax]);
        }

        $dispatch = $this->app->make(DispatchReservation::class);
        $dispId = $this->fixture->identity(
            $query,
            DispatchReservation::AUTHORIZE,
            'disp-'.$work,
            DispatchReservation::input($query, $hold->reservationId, $hold->stateVersion, $hold->fence, $work),
        );
        $dispatched = $dispatch->authorizeDispatch($dispId, $query, $hold->reservationId, $hold->stateVersion, $hold->fence, $work);
        self::assertTrue($dispatched->dispatchAuthorized);

        return $dispatched;
    }

    /**
     * @param  numeric-string  $quantity
     * @param  list<SourcePosition>  $positions
     */
    private function fact(
        string $factId,
        string $quantity,
        string $work,
        ReservationReceipt $hold,
        array $positions,
        int $revision = 1,
        ?string $supersedes = null,
    ): UsageFact {
        return new UsageFact(
            $this->workerSource,
            $factId,
            $work,
            $this->meter,
            'token',
            $quantity,
            $this->factTime,
            $this->factTime->modify('+1 second'),
            Fixture::ref('evidence', $factId.'-r'.$revision),
            workRef: $work,
            revision: $revision,
            predecessorDigest: $supersedes,
            snapshotId: $hold->snapshotId,
            positions: $positions,
        );
    }

    private function settle(string $school, ReservationReceipt $hold, UsageFact $fact, string $key): AllocationResult
    {
        self::assertNotNull($hold->reservationId);
        $query = Fixture::query($school);
        $settle = $this->app->make(SettleUsage::class);
        $id = $this->fixture->identity($query, SettleUsage::SETTLE, $key, SettleUsage::settleInput($query, $hold->reservationId, $fact));

        return $settle->settle($id, $query, $hold->reservationId, $fact);
    }

    private function correct(string $school, UsageFact $fact, string $key): AllocationResult
    {
        $query = Fixture::query($school);
        $reason = Fixture::ref('reason', 'supplier-replacement');
        $correct = $this->app->make(CorrectUsage::class);
        $id = $this->fixture->identity($query, CorrectUsage::ACTION, $key, CorrectUsage::input($query, $fact, $reason));

        return $correct->correct($id, $query, $fact, $reason);
    }

    /** @param numeric-string $seq */
    private function pos(string $windowId, string $seq, string $label): SourcePosition
    {
        return new SourcePosition($windowId, 'worker/period', $seq, hash('sha256', $label));
    }

    /** @param array<string, mixed> $payload */
    private function proof(string $kind, string $target, string $key, array $payload, int $expected = 0): AdminProof
    {
        $actor = Fixture::ref('actor', 'admin');
        $source = Fixture::ref('source', 'admin');
        $digest = AdminProof::digest($actor, $source, Fixture::SPACE, $kind, $target, $key, $expected, $payload);

        return new AdminProof($actor, $source, Fixture::SPACE, $kind, $target, $key, $digest, $this->periodEnd);
    }

    /** @return array{Process, InputStream} */
    private function spawnSealWorker(string $windowId): array
    {
        $input = new InputStream;
        $worker = new Process(
            [
                PHP_BINARY,
                __DIR__.'/../Concurrency/q14-seal-worker.php',
                $this->schema,
                $windowId,
                $this->scope->recipientRef,
                $this->seller->key(),
                $this->scope->environment,
                $this->billiumSource->key(),
            ],
            dirname(__DIR__, 4),
            $_ENV + $_SERVER,
        );
        $worker->setInput($input);
        $worker->setTimeout(60);
        $worker->start();
        $this->workers[] = $worker;
        (new Barrier($worker, 30.0))->awaitLine('/^\d+$/');

        return [$worker, $input];
    }

    /** @return array<string, mixed> */
    private function readWorkerJson(Process $worker): array
    {
        $worker->wait();
        self::assertSame(0, $worker->getExitCode(), $worker->getErrorOutput().$worker->getOutput());
        $lines = array_values(array_filter(array_map('trim', explode("\n", trim($worker->getOutput())))));
        $last = $lines[count($lines) - 1] ?? '';

        /** @var array<string, mixed> */
        return json_decode($last, true, flags: JSON_THROW_ON_ERROR);
    }

    /** @param list<string> $locks @param list<string> $expectedTables */
    private function assertLockOrder(array $locks, array $expectedTables): void
    {
        $positions = [];
        foreach ($expectedTables as $table) {
            $pos = null;
            foreach ($locks as $idx => $sql) {
                if (str_contains($sql, $table)) {
                    $pos = $idx;
                    break;
                }
            }
            self::assertNotNull($pos, "Expected FOR NO KEY UPDATE lock on {$table}.");
            $positions[] = $pos;
        }
        $sorted = $positions;
        sort($sorted);
        self::assertSame($sorted, $positions, 'Lock order violated: '.implode(' -> ', $expectedTables));
    }

    private function assertSqlState(string $state, callable $action): void
    {
        try {
            $action();
            self::fail("Expected SQLSTATE {$state}.");
        } catch (Throwable $e) {
            self::assertTrue(CommandJournal::hasSqlState($e, $state), $e->getMessage());
        }
    }
}
