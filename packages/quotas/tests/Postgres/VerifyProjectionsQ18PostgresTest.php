<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\ReservationReceipt;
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
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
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
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Sponsorship\SponsorshipServiceProvider;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

/**
 * Q18 rehearsal tests covering Z12, E3.5/rebuild, E3.5/core-quotas, E3.5/foreign-key,
 * +1/-1 binding swap detection, cross-process restart on an open window,
 * old/new BillableFeed adapter parity, rollback, and Q08 StorageGauge compatibility.
 */
final class VerifyProjectionsQ18PostgresTest extends TestCase
{
    private const string WINDOW_MAIN = '00000000-0000-4000-8000-000000001801';

    private const string WINDOW_SELF_PAY = '00000000-0000-4000-8000-000000001802';

    private const string WINDOW_GAUGE = '00000000-0000-4000-8000-000000001803';

    private const string WINDOW_M2 = '00000000-0000-4000-8000-000000001804';

    private const string FOREIGN_SPACE = '00000000-0000-4000-8000-000000009899';

    private PostgresConnection $db;

    private PostgresConnection $direct;

    private Fixture $fixture;

    private string $schema;

    private string $meter;

    private string $pool;

    private string $grantId;

    private string $planVersionId;

    private FundingCalendar $calendar;

    private DateTimeImmutable $periodStart;

    private DateTimeImmutable $periodEnd;

    private DateTimeImmutable $factTime;

    private Ref $seller;

    private Ref $billiumSource;

    private Ref $workerSource;

    private FeedScope $scope;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q18_'.bin2hex(random_bytes(6));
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
        $this->scope = new FeedScope(Fixture::SPACE, 'flex-q18-inst', $this->seller, 'test', $this->billiumSource);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->direct)) {
                while ($this->db->transactionLevel() > 0) {
                    $this->db->rollBack();
                }
                DB::purge('pgsql::direct');
                self::assertSame(0, Artisan::call('migrate:reset', ['--database' => 'pgsql', '--force' => true]), Artisan::output());
                $this->db->getSchemaBuilder()->dropIfExists('migrations');
                $this->db->statement("DROP SCHEMA $this->schema");
                DB::purge('pgsql');
            }
        } finally {
            parent::tearDown();
        }
    }

    /**
     * E3.5/rebuild + Z12:
     * - Pool issued=1000, A_used=800 (limit 800), B_included=200 (limit 500), B_billable=300 (consent cap 300).
     * - 300 consent is NOT added to 1000 pool/grant used.
     * - Mutating bindings A (+1 -> 801) and B (-1 -> 199) preserves aggregate total (1000 === 1000),
     *   yet VerifyProjections detects BOTH row drifts.
     * - Zeroing all 4 projection tables and rebuilding strictly from trf_movements restores exact E3.5 state
     *   with 0 differences across all keys and columns.
     */
    public function test_z12_e35_rebuild_detects_plus_minus_one_binding_swap_and_rebuilds_from_movements_without_adding_consent(): void
    {
        $this->seedSharedE35Scenario(self::WINDOW_MAIN);

        $holdA = $this->reserve('A', 'work-A', '800', ['800', '0']);
        $factA = $this->fact('fact-A', '800', 'work-A', $holdA, [$this->pos(self::WINDOW_MAIN, '1', 'A-800')]);
        $settledA = $this->settle('A', $holdA, $factA, 'settle-A');
        self::assertSame(['800', '0', '0'], [$settledA->included, $settledA->billable, $settledA->unresolved]);

        $holdB = $this->reserve('B', 'work-B', '500', ['200', '300']);
        $factB = $this->fact('fact-B', '500', 'work-B', $holdB, [$this->pos(self::WINDOW_MAIN, '2', 'B-500')]);
        $settledB = $this->settle('B', $holdB, $factB, 'settle-B');
        self::assertSame(['200', '300', '0'], [$settledB->included, $settledB->billable, $settledB->unresolved]);

        $verify = $this->app->make(VerifyProjections::class);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        // Verify exact E3.5 figures before mutation (300 consent NOT added to 1000 pool/grant used).
        $poolRow = $this->db->table('trf_pool_balances')->where('space_id', Fixture::SPACE)->where('pool_id', $this->pool)->sole();
        $grantRow = $this->db->table('trf_grants')->where('space_id', Fixture::SPACE)->where('id', $this->grantId)->sole();
        $bindingA = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('sublimit_key', 'A')->sole();
        $bindingB = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('sublimit_key', 'B')->sole();
        $consentRow = $this->db->table('trf_consent_windows')->where('space_id', Fixture::SPACE)->sole();

        self::assertSame(['1000', '0', '1000', '0', '0'], [$poolRow->granted, $poolRow->held, $poolRow->used, $poolRow->expired, $poolRow->frozen]);
        self::assertSame(['1000', '0', '1000', '0', '0'], [$grantRow->granted, $grantRow->held, $grantRow->used, $grantRow->expired, $grantRow->frozen]);
        self::assertSame(['800', '0', '800'], [$bindingA->limit_minor, $bindingA->held, $bindingA->used]);
        self::assertSame(['500', '0', '200'], [$bindingB->limit_minor, $bindingB->held, $bindingB->used]);
        self::assertSame(['300', '0', '300'], [$consentRow->cap_minor, $consentRow->held, $consentRow->used]);

        // Guard check: PostgreSQL itself rejects exceeding binding limit_minor (800 -> 801 fails CHECK constraint 23514).
        try {
            $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('id', $bindingA->id)->update(['used' => '801']);
            self::fail('Expected CHECK violation (23514) when binding used exceeds limit_minor.');
        } catch (QueryException $error) {
            self::assertSame('23514', $error->errorInfo[0]);
        }

        // Valid-range ownership swap (-1 / +1) keeping the aggregate binding total unchanged (799 + 201 === 1000).
        $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('id', $bindingA->id)->update(['used' => '799']);
        $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('id', $bindingB->id)->update(['used' => '201']);

        $aggregateBefore = bcadd($bindingA->used, $bindingB->used, 0);
        $aggregateAfter = (string) $this->db->table('trf_binding_windows')
            ->where('space_id', Fixture::SPACE)
            ->selectRaw('SUM(used)::text AS total')
            ->value('total');
        self::assertSame('1000', $aggregateBefore);
        self::assertSame('1000', $aggregateAfter);

        // Zero aggregate difference MUST NOT hide row-level ownership swaps.
        $swapDiff = $verify->verify(Fixture::SPACE);
        self::assertCount(2, $swapDiff);
        $expectedSwap = [
            ['table' => 'trf_binding_windows', 'id' => $bindingA->id, 'column' => 'used', 'expected' => '800', 'actual' => '799'],
            ['table' => 'trf_binding_windows', 'id' => $bindingB->id, 'column' => 'used', 'expected' => '200', 'actual' => '201'],
        ];
        usort($expectedSwap, static fn (array $x, array $y): int => strcmp($x['id'], $y['id']));
        usort($swapDiff, static fn (array $x, array $y): int => strcmp($x['id'], $y['id']));
        self::assertSame($expectedSwap, $swapDiff);

        // Zero ALL 4 projection tables on the isolated copy (simulating empty projections for E3.5/rebuild).
        $this->db->table('trf_pool_balances')->where('space_id', Fixture::SPACE)->update([
            'granted' => '0', 'held' => '0', 'used' => '0', 'expired' => '0', 'frozen' => '0',
        ]);
        $this->db->table('trf_grants')->where('space_id', Fixture::SPACE)->update([
            'granted' => '0', 'held' => '0', 'used' => '0', 'expired' => '0', 'frozen' => '0',
        ]);
        $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->update(['held' => '0', 'used' => '0']);
        $this->db->table('trf_consent_windows')->where('space_id', Fixture::SPACE)->update(['held' => '0', 'used' => '0']);
        self::assertNotEmpty($verify->verify(Fixture::SPACE));

        // Rebuild all 4 projection tables strictly from trf_movements facts.
        $rebuilt = $this->rebuildProjectionsFromMovements(Fixture::SPACE);
        self::assertSame([], $verify->verify(Fixture::SPACE));

        $poolAfter = $this->db->table('trf_pool_balances')->where('space_id', Fixture::SPACE)->where('pool_id', $this->pool)->sole();
        $grantAfter = $this->db->table('trf_grants')->where('space_id', Fixture::SPACE)->where('id', $this->grantId)->sole();
        $bindingAAfter = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('id', $bindingA->id)->sole();
        $bindingBAfter = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('id', $bindingB->id)->sole();
        $consentAfter = $this->db->table('trf_consent_windows')->where('space_id', Fixture::SPACE)->where('id', $consentRow->id)->sole();

        self::assertSame(['1000', '0', '1000', '0', '0'], [$poolAfter->granted, $poolAfter->held, $poolAfter->used, $poolAfter->expired, $poolAfter->frozen]);
        self::assertSame(['1000', '0', '1000', '0', '0'], [$grantAfter->granted, $grantAfter->held, $grantAfter->used, $grantAfter->expired, $grantAfter->frozen]);
        self::assertSame(['800', '0', '800'], [$bindingAAfter->limit_minor, $bindingAAfter->held, $bindingAAfter->used]);
        self::assertSame(['500', '0', '200'], [$bindingBAfter->limit_minor, $bindingBAfter->held, $bindingBAfter->used]);
        self::assertSame(['300', '0', '300'], [$consentAfter->cap_minor, $consentAfter->held, $consentAfter->used]);
        self::assertNotSame('1300', $poolAfter->used);
        self::assertGreaterThan(0, $rebuilt['movement_rows']);
    }

    /**
     * Z12:
     * - Open/reopened window with active reservation (pending_reconciliation, held=10 on second grant),
     *   sealed g1 manifest, late correction r2 (500->450 preserving M1 basis/payer, leaving M2 consent unused,
     *   reopening window with out_seq=2 unsealed).
     * - Stop and restart handler via a separate OS PHP process (distinct pg_backend_pid) + connection purge.
     * - Reconcile keys, state_version, fence, held, corrections, manifest generation, out_seq/source_seq positions.
     * - Verify old BillableFeed and new BillableFeedV2 read identical bytes on the same window,
     *   and rollback (disabling BillableFeedV2) preserves facts and returns identical reads via BillableFeed.
     */
    public function test_z12_open_window_restart_preserves_state_and_old_new_adapters_match_on_rollback(): void
    {
        $this->seedSharedE35Scenario(self::WINDOW_MAIN);
        $this->bindRealDeliveryEvidence();

        $inputs = $this->app->make(RecordSourceInput::class);
        $feedV2 = $this->app->make(BillableFeedV2::class);
        $seal = $this->app->make(SealWindow::class);

        $p1 = $this->pos(self::WINDOW_MAIN, '1', 'A-800');
        $p2 = $this->pos(self::WINDOW_MAIN, '2', 'B-500');
        $p3 = $this->pos(self::WINDOW_MAIN, '3', 'B-450');

        $holdA = $this->reserve('A', 'work-A', '800', ['800', '0']);
        $factA = $this->fact('fact-A', '800', 'work-A', $holdA, [$p1]);
        $settledA = $this->settle('A', $holdA, $factA, 'settle-A');
        self::assertSame(['800', '0', '0'], [$settledA->included, $settledA->billable, $settledA->unresolved]);
        $settledAReplay = $this->settle('A', $holdA, $factA, 'settle-A-replay');
        self::assertTrue($settledAReplay->replayed);
        self::assertSame(['800', '0', '0'], [$settledAReplay->included, $settledAReplay->billable, $settledAReplay->unresolved]);

        $holdB = $this->reserve('B', 'work-B', '500', ['200', '300']);
        $factB = $this->fact('fact-B', '500', 'work-B', $holdB, [$p2]);
        $settledB = $this->settle('B', $holdB, $factB, 'settle-B');
        self::assertSame(['200', '300', '0'], [$settledB->included, $settledB->billable, $settledB->unresolved]);

        // Seal g1 on positions 1..2 with out_seq=1 acknowledged via trf_delivery_receipts.
        self::assertTrue($inputs->attest(
            Fixture::SPACE,
            self::WINDOW_MAIN,
            'worker/period',
            $this->workerSource,
            1,
            '1',
            '2',
            '2',
            DeliveryDigest::pairs([[$p1->sequence, $p1->digest], [$p2->sequence, $p2->digest]]),
            $this->periodEnd,
        ));
        $boundaryG1 = $feedV2->openWindow($this->scope, self::WINDOW_MAIN);
        $linesG1 = $feedV2->readPage($this->scope, $boundaryG1, '0', 10)->lines;
        self::assertCount(1, $linesG1);
        [$line1] = $linesG1;
        self::assertSame(['1', '1', '300'], [$line1->outSeq, $line1->exportRevision, $line1->quantity]);
        $ack1 = $feedV2->acknowledge($this->scope, $boundaryG1, new FeedAcknowledgementRequest(
            $line1->outboxId,
            $line1->outSeq,
            $line1->digest,
            'rcpt-q18-1',
        ));
        self::assertSame(FeedAckOutcome::Recorded, $ack1->outcome);
        $g1 = $seal->seal(Fixture::SPACE, self::WINDOW_MAIN)->manifest;
        self::assertNotNull($g1);
        self::assertSame([1, '1'], [$g1->generation, $g1->outThrough]);

        // Switch B to contract M2 with new consent (400), then apply late correction r2 (500 -> 450) on original M1 basis.
        $basisM2 = Fixture::ref('basis', 'M2');
        $payerM2 = Fixture::ref('payer', 'M2');
        $funding = $this->app->make(ConfigureFunding::class);
        $consentM2Args = ['M2-bucket', $basisM2, $payerM2, $payerM2, Fixture::ref('agreement', 'M2'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '400', $this->calendar, 'postpaid',
            Fixture::ref('evidence', 'M2-agreement'), str_repeat('c', 64), $this->periodStart, null, Fixture::ref('price', 'token-v1'), 'v1'];
        $consentM2Receipt = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M2', 'consent-M2', ConfigureFunding::consentInput(...$consentM2Args)),
            0, ...$consentM2Args,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentM2Receipt->resultCode);

        $subjectB = Fixture::query('B')->beneficiary;
        $assignM2Input = AssignPlan::input($this->planVersionId, $subjectB, $this->periodStart, null, Fixture::ref('evidence', 'M2-agreement'),
            slot: 'B', fundingMode: FundingMode::Direct, includedBasis: $basisM2, overageBasis: $basisM2, payer: $payerM2);
        $assignedM2 = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'B', $this->planVersionId, $subjectB, $this->periodStart, null, 1, 'assign-B-M2',
            $this->proof(AssignPlan::ACTION, 'B', 'assign-B-M2', $assignM2Input, 1), Fixture::ref('evidence', 'M2-agreement'),
            slot: 'B', fundingMode: FundingMode::Direct, includedBasis: $basisM2, overageBasis: $basisM2, payer: $payerM2,
        );
        self::assertNull($assignedM2->rejection);

        $factBR2 = $this->fact('fact-B', '450', 'work-B', $holdB, [$p3], 2, $settledB->digest);
        $corrected = $this->correct('B', $factBR2, 'correct-B-r2');
        self::assertSame(['200', '250', '0'], [$corrected->included, $corrected->billable, $corrected->unresolved]);
        self::assertSame('-50', $corrected->billable_delta);
        self::assertSame(Fixture::ref('basis', 'M1')->key(), $corrected->originalBasis?->key());
        self::assertSame('0', $this->db->table('trf_consent_windows')->where('space_id', Fixture::SPACE)->where('payer_ref', $payerM2->key())->value('used'));

        // Issue a second grant (120) and bind B on the M2 basis, then hold an active pending_reconciliation reservation (10) on the reopened window.
        $grant2Args = ['lot-2', Fixture::ref('owner', 'M1'), '1', '120', $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-2')];
        $grant2Receipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-2', GrantLedger::issueInput(...$grant2Args)),
            ...$grant2Args,
        );
        self::assertSame(CommandResultCode::Succeeded, $grant2Receipt->resultCode);
        $grant2Id = (string) $grant2Receipt->resultRef;

        $bindBM2Args = [$assignedM2->resultRef, $basisM2, 'direct', $subjectB, $this->meter, $this->pool, $this->periodStart, null, 'B-M2', '500', $this->calendar];
        $bindBM2Receipt = $funding->bindPool(
            $this->proof(ConfigureFunding::BIND_POOL, 'bind-B-M2', 'bind-B-M2', ConfigureFunding::bindingInput(...$bindBM2Args)),
            0, ...$bindBM2Args,
        );
        self::assertSame(CommandResultCode::Succeeded, $bindBM2Receipt->resultCode, (string) json_encode($bindBM2Receipt->resultBody));

        $this->insertWindow(self::WINDOW_M2, 'M2', [$basisM2], ['worker/period-m2' => $this->workerSource]);

        $openHold = $this->reserve('B', 'work-open', '10', ['10', '0']);
        self::assertNotNull($openHold->reservationId);
        self::assertNotNull($openHold->stateVersion);
        self::assertNotNull($openHold->fence);
        // Before lease expires, escalateExpiredDispatch refuses with lease_not_due.
        $beforeDue = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            Fixture::SPACE,
            $openHold->reservationId,
            $openHold->stateVersion,
            $openHold->fence,
            ReservationState::Dispatching,
        );
        self::assertSame('lease_not_due', $beforeDue->reason);

        // Expire the dispatch lease on the isolated copy, then escalate to pending_reconciliation.
        $this->db->table('trf_reservations')->where('space_id', Fixture::SPACE)->where('id', $openHold->reservationId)
            ->update(['lease_until' => CatalogStore::timestamp(CommandJournal::now($this->db)->modify('-5 seconds'))]);
        $escalated = $this->app->make(DispatchReservation::class)->escalateExpiredDispatch(
            Fixture::SPACE,
            $openHold->reservationId,
            $openHold->stateVersion,
            $openHold->fence,
            ReservationState::Dispatching,
        );
        self::assertSame(ReservationState::PendingReconciliation, $escalated->state, $escalated->reason ?? '');
        self::assertNotNull($escalated->stateVersion);
        self::assertNotNull($escalated->fence);

        // Window is now reopened (status='open', generation=1, out_through=2) with unsealed r2 and active pending_reconciliation.
        $preManifest = $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->sole();
        $preRes = $this->db->table('trf_reservations')->where('id', $openHold->reservationId)->sole();
        $preOutbox = $this->db->table('trf_outbox')->where('window_id', self::WINDOW_MAIN)->orderBy('out_seq')->get()->all();
        $preRevisions = $this->db->table('trf_usage_revisions')->where('space_id', Fixture::SPACE)->orderBy('fact_id')->orderBy('revision')->get()->all();
        $preMovementsCount = $this->db->table('trf_movements')->where('space_id', Fixture::SPACE)->count();
        $preReceiptsCount = $this->db->table('trf_delivery_receipts')->where('window_id', self::WINDOW_MAIN)->count();

        self::assertSame(1, $preManifest->generation);
        self::assertSame($g1->digest, $preManifest->digest);
        self::assertSame('pending_reconciliation', $preRes->state);
        self::assertCount(2, $preOutbox);
        self::assertCount(3, $preRevisions);
        self::assertSame(1, $preReceiptsCount);

        // Old and new adapters MUST match before restart.
        $legacyFeed = $this->app->make(BillableFeed::class);
        $oldWindowBefore = $this->findWindow($legacyFeed, self::WINDOW_MAIN);
        $oldLinesBefore = $legacyFeed->readAfter($oldWindowBefore, '0', 10);
        $oldManifestBefore = $legacyFeed->manifest($oldWindowBefore, 1);

        $newBoundaryBefore = $feedV2->openWindow($this->scope, self::WINDOW_MAIN);
        $newLinesBefore = $feedV2->readPage($this->scope, $newBoundaryBefore, '0', 10)->lines;
        $newPositionBefore = $feedV2->position($this->scope, $newBoundaryBefore);
        $newManifestBefore = $feedV2->manifest($this->scope, self::WINDOW_MAIN, 1);

        self::assertSame('open', $oldWindowBefore->status);
        self::assertSame(1, $oldWindowBefore->generation);
        self::assertSame('2', $oldWindowBefore->outThrough);
        self::assertSame($oldWindowBefore->outThrough, $newBoundaryBefore->outThrough);
        self::assertSame('1', $newPositionBefore->confirmedThrough);
        self::assertSame($oldManifestBefore?->digest, $newManifestBefore?->digest);
        self::assertSame(
            array_map(static fn ($l): array => [$l->outboxId, $l->outSeq, $l->digest, $l->payload, $l->exportRevision, $l->quantity], $oldLinesBefore),
            array_map(static fn ($l): array => [$l->outboxId, $l->outSeq, $l->digest, $l->payload, $l->exportRevision, $l->quantity], $newLinesBefore),
        );

        // Real process restart: spawn a separate OS PHP process against the same disposable PG19 schema.
        $parentPid = (int) $this->direct->scalar('SELECT pg_backend_pid()');
        $restartReport = $this->runRestartReaderSubprocess($grant2Id);
        self::assertNotSame($parentPid, $restartReport['pid']);
        self::assertSame([], $restartReport['projection_diffs']);
        self::assertSame($preMovementsCount, $restartReport['movements_count']);
        self::assertSame('pending_reconciliation', $restartReport['open_reservation']['state']);
        self::assertSame($preRes->state_version, $restartReport['open_reservation']['state_version']);
        self::assertSame($preRes->fence, $restartReport['open_reservation']['fence']);
        self::assertSame('open', $restartReport['window']['status']);
        self::assertSame(1, $restartReport['window']['generation']);
        self::assertSame('2', $restartReport['window']['out_through']);
        self::assertSame('10', $restartReport['grant2_held']);
        self::assertSame('1000', $restartReport['grant1_used']);
        self::assertSame('250', $restartReport['consent_m1_used']);
        self::assertSame('0', $restartReport['consent_m2_used']);
        self::assertSame('800', $restartReport['binding_a_used']);
        self::assertSame('200', $restartReport['binding_b_used']);

        // Purge connections and container singletons to simulate local handler restart.
        $this->app->forgetInstance(BillableFeed::class);
        $this->app->forgetInstance(BillableFeedV2::class);
        $this->app->forgetInstance(VerifyProjections::class);
        DB::purge('pgsql::direct');
        DB::purge('pgsql');
        $this->db = CentralConnection::database();
        $this->direct = CentralConnection::database(direct: true);

        $verifyAfter = $this->app->make(VerifyProjections::class);
        self::assertSame([], $verifyAfter->verify(Fixture::SPACE));

        // Rollback check: disable BillableFeedV2 binding, keep only legacy BillableFeed, verify facts preserved and reads identical.
        $this->app->singleton(BillableFeedV2::class, static function (): never {
            throw new RuntimeException('BillableFeedV2 adapter disabled for rollback.');
        });
        $this->app->singleton(BillableFeed::class, DatabaseBillableFeed::class);

        $rolledBackFeed = $this->app->make(BillableFeed::class);
        $oldWindowAfter = $this->findWindow($rolledBackFeed, self::WINDOW_MAIN);
        $oldLinesAfter = $rolledBackFeed->readAfter($oldWindowAfter, '0', 10);
        $oldPointAfter = $rolledBackFeed->readLine(['spaceId' => Fixture::SPACE, 'outboxId' => $oldLinesBefore[1]->outboxId]);
        $oldManifestAfter = $rolledBackFeed->manifest($oldWindowAfter, 1);

        self::assertSame(
            array_map(static fn ($l): array => [$l->outboxId, $l->outSeq, $l->digest, $l->payload, $l->exportRevision, $l->quantity], $oldLinesBefore),
            array_map(static fn ($l): array => [$l->outboxId, $l->outSeq, $l->digest, $l->payload, $l->exportRevision, $l->quantity], $oldLinesAfter),
        );
        self::assertSame($oldLinesBefore[1]->digest, $oldPointAfter?->digest);
        self::assertSame($g1->digest, $oldManifestAfter?->digest);

        // Verify facts/history untouched by rollback.
        self::assertSame($preMovementsCount, $this->db->table('trf_movements')->where('space_id', Fixture::SPACE)->count());
        self::assertSame($preReceiptsCount, $this->db->table('trf_delivery_receipts')->where('window_id', self::WINDOW_MAIN)->count());
        self::assertSame(3, $this->db->table('trf_usage_revisions')->where('space_id', Fixture::SPACE)->count());
        self::assertSame(1, $this->db->table('trf_window_manifests')->where('window_id', self::WINDOW_MAIN)->count());
        self::assertSame('10', $this->db->table('trf_grants')->where('id', $grant2Id)->value('held'));

        // Hold gate on unexplained drift: inject -1/+1 binding swap after rollback and confirm verification blocks enablement.
        $bindingA = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('sublimit_key', 'A')->sole();
        $bindingB = $this->db->table('trf_binding_windows')->where('space_id', Fixture::SPACE)->where('sublimit_key', 'B')->sole();
        $this->db->table('trf_binding_windows')->where('id', $bindingA->id)->update(['used' => bcsub($bindingA->used, '1', 0)]);
        $this->db->table('trf_binding_windows')->where('id', $bindingB->id)->update(['used' => bcadd($bindingB->used, '1', 0)]);
        self::assertCount(2, $verifyAfter->verify(Fixture::SPACE));
        $this->rebuildProjectionsFromMovements(Fixture::SPACE);
        self::assertSame([], $verifyAfter->verify(Fixture::SPACE));

        // ReadUsage::explain still resolves both r1 (500, current=false) and r2 (450, current=true) accurately.
        $reader = $this->app->make(ReadUsage::class);
        $explainR1 = $reader->explain($factB, 1, Fixture::query('B'));
        $explainR2 = $reader->explain($factBR2, 2, Fixture::query('B'));
        self::assertSame(['500', false], [$explainR1['quantity'], $explainR1['current']]);
        self::assertSame(['450', true], [$explainR2['quantity'], $explainR2['current']]);
    }

    /**
     * E3.5/foreign-key:
     * - Inserting a reservation part in space A pointing to a grant in space B fails with SQLSTATE 23503.
     * - Zero committed movements and zero projection diffs.
     * - Cross-space BillableFeedV2 scope access is rejected with FeedAccessDenied.
     */
    public function test_e35_foreign_key_violation_leaves_zero_movements_and_projections_intact(): void
    {
        $this->seedSharedE35Scenario(self::WINDOW_MAIN);
        $holdA = $this->reserve('A', 'work-A', '100', ['100', '0']);

        // Seed foreign space B with its own pool and grant.
        $this->db->table('trf_spaces')->insert([
            'id' => self::FOREIGN_SPACE, 'seller_namespace' => 'fixture', 'seller_type' => 'seller',
            'seller_external_id' => 'foreign', 'environment' => 'test', 'namespace' => 'fixture', 'space_key' => 'foreign',
        ]);
        $foreignMeter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => self::FOREIGN_SPACE, 'id' => $foreignMeter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('f', 64),
        ]);
        $foreignOwner = Fixture::ref('owner', 'foreign');
        $foreignPool = (string) Str::uuid();
        $this->db->table('trf_pools')->insert([
            'space_id' => self::FOREIGN_SPACE, 'id' => $foreignPool, 'pool_key' => 'foreign-pool',
            'owner_ref' => $foreignOwner->key(), 'meter_id' => $foreignMeter, 'mode' => PoolMode::FiniteGrants->value,
            'calendar_ref' => $this->calendar->ref->key(), 'calendar_version' => $this->calendar->version,
            'calendar_rules' => CanonicalJson::encode($this->calendar->rules()),
        ]);
        $this->db->table('trf_pool_balances')->insert([
            'space_id' => self::FOREIGN_SPACE, 'pool_id' => $foreignPool, 'meter_id' => $foreignMeter,
            'mode' => PoolMode::FiniteGrants->value, 'granted' => '500', 'held' => '0', 'used' => '0', 'expired' => '0', 'frozen' => '0',
        ]);
        $foreignGrant = (string) Str::uuid();
        $this->db->table('trf_grants')->insert([
            'space_id' => self::FOREIGN_SPACE, 'id' => $foreignGrant, 'pool_id' => $foreignPool,
            'occurrence_key' => 'foreign-lot', 'beneficiary_ref' => $foreignOwner->key(),
            'agreement_revision' => '1', 'initial_minor' => '500', 'granted' => '500', 'held' => '0', 'used' => '0',
            'expired' => '0', 'frozen' => '0', 'starts_at' => CatalogStore::timestamp($this->periodStart),
            'expires_at' => CatalogStore::timestamp($this->periodEnd), 'funding_evidence' => Fixture::ref('evidence', 'foreign')->key(),
            'priority' => 0, 'created_at' => CatalogStore::timestamp($this->periodStart),
        ]);
        $this->db->table('trf_movements')->insert([
            'space_id' => self::FOREIGN_SPACE, 'effect_key' => 'foreign-grant-issue',
            'kind' => 'grant_issue', 'source_ref' => $this->workerSource->key(), 'pool_id' => $foreignPool,
            'grant_id' => $foreignGrant, 'delta_granted' => '500', 'delta_held' => '0', 'delta_used' => '0',
            'delta_expired' => '0', 'delta_frozen' => '0', 'limit_held_delta' => '0', 'limit_used_delta' => '0',
            'cap_held_delta' => '0', 'cap_used_delta' => '0', 'effective_at' => CatalogStore::timestamp($this->periodStart),
        ]);

        $movementsBefore = $this->db->table('trf_movements')->where('space_id', Fixture::SPACE)->count();
        $partsBefore = $this->db->table('trf_reservation_parts')->where('space_id', Fixture::SPACE)->count();
        $outboxBefore = $this->db->table('trf_outbox')->where('space_id', Fixture::SPACE)->count();

        $part = (array) $this->db->table('trf_reservation_parts')->where('reservation_id', $holdA->reservationId)->sole();
        $part['id'] = (string) Str::uuid();
        $part['ordinal'] = ((int) $part['ordinal']) + 1;
        $part['grant_id'] = $foreignGrant;

        try {
            $this->db->table('trf_reservation_parts')->insert($part);
            self::fail('Expected PostgreSQL foreign_key_violation (23503) for cross-space grant link.');
        } catch (QueryException $error) {
            self::assertSame('23503', $error->errorInfo[0]);
            self::assertStringContainsString('(space_id, pool_id, grant_id)', $error->getMessage());
        }

        self::assertSame($movementsBefore, $this->db->table('trf_movements')->where('space_id', Fixture::SPACE)->count());
        self::assertSame($partsBefore, $this->db->table('trf_reservation_parts')->where('space_id', Fixture::SPACE)->count());
        self::assertSame($outboxBefore, $this->db->table('trf_outbox')->where('space_id', Fixture::SPACE)->count());
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(self::FOREIGN_SPACE));

        $rogueScope = new FeedScope(self::FOREIGN_SPACE, 'flex-q18-inst', $this->seller, 'test', $this->billiumSource);
        try {
            $this->app->make(BillableFeedV2::class)->openWindow($rogueScope, self::WINDOW_MAIN);
            self::fail('Expected FeedAccessDenied for foreign space.');
        } catch (FeedAccessDenied $error) {
            self::assertSame('window_out_of_scope', $error->getMessage());
        }
    }

    /**
     * E3.5/core-quotas + Q08 StorageGauge compatibility:
     * - Runs strictly without SponsorshipServiceProvider loaded.
     * - Direct self_pay decide -> reserve -> dispatch -> settle for scope B succeeds with 0 projection drift.
     * - StorageGauge opening sample marks window_dirty without breaking projections.
     */
    public function test_e35_core_quotas_self_pay_without_sponsorship_and_q08_gauge_projection_clean(): void
    {
        self::assertArrayNotHasKey(SponsorshipServiceProvider::class, $this->app->getLoadedProviders());

        $now = CommandJournal::now($this->db);
        $this->periodStart = $now->modify('-1 hour');
        $this->periodEnd = $now->modify('+2 hours');
        $this->factTime = $now;

        $this->seedBaseCatalogAndMeter();
        $owner = Fixture::ref('owner', 'B');
        $funding = $this->app->make(ConfigureFunding::class);
        $poolArgs = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-B', 'pool-B', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = (string) $poolReceipt->resultRef;

        $grantArgs = ['lot-B', $owner, '1', '100', $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-B')];
        $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-B', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);

        $subjectB = Fixture::query('B')->beneficiary;
        $basisB = Fixture::ref('basis', 'B');
        $assignInput = AssignPlan::input($this->planVersionId, $subjectB, $this->periodStart, null, Fixture::ref('evidence', 'B-direct'),
            slot: 'B', fundingMode: FundingMode::SelfPay, includedBasis: $basisB, overageBasis: $basisB, payer: $subjectB);
        $assigned = $this->app->make(AssignPlan::class)->assign(
            Fixture::SPACE, 'B', $this->planVersionId, $subjectB, $this->periodStart, null, 0, 'assign-B-self',
            $this->proof(AssignPlan::ACTION, 'B', 'assign-B-self', $assignInput), Fixture::ref('evidence', 'B-direct'),
            slot: 'B', fundingMode: FundingMode::SelfPay, includedBasis: $basisB, overageBasis: $basisB, payer: $subjectB,
        );
        self::assertNull($assigned->rejection);

        $bindArgs = [$assigned->resultRef, $basisB, 'direct', $subjectB, $this->meter, $this->pool, $this->periodStart, null, 'B', '100', $this->calendar];
        self::assertSame(CommandResultCode::Succeeded, $funding->bindPool(
            $this->proof(ConfigureFunding::BIND_POOL, 'bind-B-self', 'bind-B-self', ConfigureFunding::bindingInput(...$bindArgs)),
            0, ...$bindArgs,
        )->resultCode);
        $this->seedHead('subject', $subjectB->key());
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $this->insertWindow(self::WINDOW_SELF_PAY, 'B', [$basisB], ['worker/period' => $this->workerSource]);

        $decision = $this->app->make(DecideAccess::class)->decide(Fixture::query('B'));
        self::assertSame(FundingMode::SelfPay, $decision->fundingMode);
        self::assertSame(DecisionReason::SelfPay, $decision->reason);
        self::assertSame($subjectB->key(), $decision->scopeRef?->key());

        $hold = $this->reserve('B', 'self-pay-work', '10', ['10', '0']);
        $fact = $this->fact('fact-self-pay', '10', 'self-pay-work', $hold, [$this->pos(self::WINDOW_SELF_PAY, '1', 'self-pay')]);
        $settled = $this->settle('B', $hold, $fact, 'settle-self-pay');
        self::assertSame(['10', '0', '0'], [$settled->included, $settled->billable, $settled->unresolved]);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));

        // Q08 StorageGauge compatibility on the same core+quotas installation.
        $byteMeter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $byteMeter, 'meter_key' => 'storage', 'version' => 'v1', 'unit' => 'byte',
            'scale' => 0, 'aggregation' => 'storage_gauge', 'dimension_schema' => '{}', 'handler_id' => 'storage',
            'handler_version' => 'v1', 'digest' => str_repeat('d', 64),
        ]);
        $series = new GaugeSeries(Fixture::ref('series', 'storage-q18'), $byteMeter, $this->workerSource, $basisB, GaugeMetric::TimeWeightedAverage);
        $this->app->make(RecordSourceInput::class)->registerWindow(
            Fixture::SPACE,
            self::WINDOW_GAUGE,
            'gauge',
            'period-g',
            $this->periodStart,
            $this->periodEnd,
            [$basisB],
            ['gauge/0' => $this->workerSource],
            gaugeSeries: [$series],
            seller: $this->seller,
            environment: 'test',
            billiumSource: $this->billiumSource,
        );
        $sample = new GaugeSample($series->series, 'opening-q18', 1, $this->periodStart, GaugeSampleState::Active, '0', self::WINDOW_GAUGE, 'gauge/0', '1');
        self::assertTrue($this->app->make(StorageGauge::class)->recordGauge(Fixture::SPACE, $this->workerSource, $sample));
        self::assertSame('window_dirty', $this->app->make(SealWindow::class)->seal(Fixture::SPACE, self::WINDOW_GAUGE)->reason);
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    /** @return array{movement_rows: int, tables: array<string, int>} */
    private function rebuildProjectionsFromMovements(string $space): array
    {
        $balanceCols = [
            'granted' => 'delta_granted',
            'held' => 'delta_held',
            'used' => 'delta_used',
            'expired' => 'delta_expired',
            'frozen' => 'delta_frozen',
        ];
        $specs = [
            'trf_pool_balances' => ['pool_id', 'pool_id', $balanceCols],
            'trf_grants' => ['id', 'grant_id', $balanceCols],
            'trf_binding_windows' => ['id', 'binding_window_id', ['held' => 'limit_held_delta', 'used' => 'limit_used_delta']],
            'trf_consent_windows' => ['id', 'consent_window_id', ['held' => 'cap_held_delta', 'used' => 'cap_used_delta']],
        ];

        $replayed = [];
        $count = 0;
        foreach ($this->db->table('trf_movements')->where('space_id', $space)->cursor() as $movement) {
            $count++;
            foreach ($specs as $table => [, $resource, $columns]) {
                $id = $movement->{$resource};
                if ($id === null) {
                    continue;
                }
                foreach ($columns as $col => $delta) {
                    $replayed[$table][$id][$col] = bcadd($replayed[$table][$id][$col] ?? '0', (string) $movement->{$delta}, 0);
                }
            }
        }

        $updated = [];
        foreach ($specs as $table => [$key, , $columns]) {
            $updated[$table] = 0;
            foreach ($replayed[$table] ?? [] as $id => $values) {
                $this->db->table($table)->where('space_id', $space)->where($key, $id)->update($values);
                $updated[$table]++;
            }
        }

        return ['movement_rows' => $count, 'tables' => $updated];
    }

    /**
     * @return array{
     *     pid: int,
     *     movements_count: int,
     *     projection_diffs: list<array<string, mixed>>,
     *     window: array{status: string, generation: int, out_through: string},
     *     open_reservation: array{state: string, state_version: int, fence: int},
     *     grant1_used: string,
     *     grant2_held: string,
     *     binding_a_used: string,
     *     binding_b_used: string,
     *     consent_m1_used: string,
     *     consent_m2_used: string
     * }
     */
    private function runRestartReaderSubprocess(string $grant2Id): array
    {
        $cfg = $this->direct->getConfig();
        $prefix = Fixture::PREFIX;
        $space = Fixture::SPACE;
        $windowId = self::WINDOW_MAIN;
        $schema = $this->schema;

        $code = <<<'PHP'
        error_reporting(E_ALL);
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        $host = getenv('Q18_DB_HOST');
        $port = getenv('Q18_DB_PORT');
        $db = getenv('Q18_DB_NAME');
        $user = getenv('Q18_DB_USER');
        $pass = getenv('Q18_DB_PASS');
        $schema = getenv('Q18_SCHEMA');
        $prefix = getenv('Q18_PREFIX');
        $space = getenv('Q18_SPACE');
        $windowId = getenv('Q18_WINDOW');
        $grant1Id = getenv('Q18_GRANT1');
        $grant2Id = getenv('Q18_GRANT2');

        $pdo = new PDO("pgsql:host={$host};port={$port};dbname={$db}", $user, $pass, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
        $pdo->exec("SET search_path TO {$schema}, public");
        $pdo->exec('BEGIN ISOLATION LEVEL REPEATABLE READ READ ONLY');

        $pid = (int) $pdo->query('SELECT pg_backend_pid()')->fetchColumn();
        $balance = ['granted' => 'delta_granted', 'held' => 'delta_held', 'used' => 'delta_used', 'expired' => 'delta_expired', 'frozen' => 'delta_frozen'];
        $specs = [
            'trf_pool_balances' => ['pool_id', 'pool_id', $balance],
            'trf_grants' => ['id', 'grant_id', $balance],
            'trf_binding_windows' => ['id', 'binding_window_id', ['held' => 'limit_held_delta', 'used' => 'limit_used_delta']],
            'trf_consent_windows' => ['id', 'consent_window_id', ['held' => 'cap_held_delta', 'used' => 'cap_used_delta']],
        ];

        $replayed = [];
        $movCount = 0;
        $stmt = $pdo->prepare("SELECT * FROM {$prefix}trf_movements WHERE space_id = :space");
        $stmt->execute(['space' => $space]);
        while ($m = $stmt->fetch(PDO::FETCH_ASSOC)) {
            $movCount++;
            foreach ($specs as $table => [, $resource, $cols]) {
                $id = $m[$resource];
                if ($id === null) {
                    continue;
                }
                foreach ($cols as $col => $delta) {
                    $replayed[$table][$id][$col] = bcadd($replayed[$table][$id][$col] ?? '0', (string) $m[$delta], 0);
                }
            }
        }

        $diffs = [];
        foreach ($specs as $table => [$key, , $cols]) {
            $q = $pdo->prepare("SELECT * FROM {$prefix}{$table} WHERE space_id = :space ORDER BY {$key}");
            $q->execute(['space' => $space]);
            while ($row = $q->fetch(PDO::FETCH_ASSOC)) {
                $id = (string) $row[$key];
                foreach ($cols as $col => $_) {
                    $expected = $replayed[$table][$id][$col] ?? '0';
                    $actual = $row[$col] === null ? null : (string) $row[$col];
                    if ($actual !== $expected) {
                        $diffs[] = ['table' => $table, 'id' => $id, 'column' => $col, 'expected' => $expected, 'actual' => $actual];
                    }
                }
                unset($replayed[$table][$id]);
            }
            foreach ($replayed[$table] ?? [] as $id => $vals) {
                foreach ($vals as $col => $expected) {
                    $diffs[] = ['table' => $table, 'id' => $id, 'column' => $col, 'expected' => $expected, 'actual' => null];
                }
            }
        }

        $wStmt = $pdo->prepare("SELECT w.status, w.generation, COALESCE(s.out_through::text, '0') AS out_through FROM {$prefix}trf_stream_windows w LEFT JOIN {$prefix}trf_outbox_sequences s ON s.space_id = w.space_id AND s.window_id = w.id WHERE w.space_id = :space AND w.id = :wid");
        $wStmt->execute(['space' => $space, 'wid' => $windowId]);
        $w = $wStmt->fetch(PDO::FETCH_ASSOC);

        $rStmt = $pdo->prepare("SELECT state, state_version, fence FROM {$prefix}trf_reservations WHERE space_id = :space AND work_ref = 'work-open'");
        $rStmt->execute(['space' => $space]);
        $r = $rStmt->fetch(PDO::FETCH_ASSOC);

        $gStmt = $pdo->prepare("SELECT id, used::text AS used, held::text AS held FROM {$prefix}trf_grants WHERE space_id = :space");
        $gStmt->execute(['space' => $space]);
        $grants = [];
        foreach ($gStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $grants[$row['id']] = $row;
        }

        $bStmt = $pdo->prepare("SELECT sublimit_key, used::text AS used FROM {$prefix}trf_binding_windows WHERE space_id = :space");
        $bStmt->execute(['space' => $space]);
        $bindings = [];
        foreach ($bStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $bindings[$row['sublimit_key']] = $row['used'];
        }

        $cStmt = $pdo->prepare("SELECT payer_ref, used::text AS used FROM {$prefix}trf_consent_windows WHERE space_id = :space");
        $cStmt->execute(['space' => $space]);
        $consents = [];
        foreach ($cStmt->fetchAll(PDO::FETCH_ASSOC) as $row) {
            $key = json_decode($row['payer_ref'], true)['external_id'];
            $consents[$key] = $row['used'];
        }

        $pdo->exec('COMMIT');
        echo json_encode([
            'pid' => $pid,
            'movements_count' => $movCount,
            'projection_diffs' => $diffs,
            'window' => ['status' => (string) $w['status'], 'generation' => (int) $w['generation'], 'out_through' => (string) $w['out_through']],
            'open_reservation' => ['state' => (string) $r['state'], 'state_version' => (int) $r['state_version'], 'fence' => (int) $r['fence']],
            'grant1_used' => $grants[$grant1Id]['used'],
            'grant2_held' => $grants[$grant2Id]['held'],
            'binding_a_used' => $bindings['A'],
            'binding_b_used' => $bindings['B'],
            'consent_m1_used' => $consents['M1'],
            'consent_m2_used' => $consents['M2'],
        ], JSON_THROW_ON_ERROR);
        PHP;

        $process = new Process(
            [PHP_BINARY, '-r', $code],
            dirname(__DIR__, 4),
            [
                'Q18_DB_HOST' => (string) $cfg['host'],
                'Q18_DB_PORT' => (string) $cfg['port'],
                'Q18_DB_NAME' => (string) $cfg['database'],
                'Q18_DB_USER' => (string) $cfg['username'],
                'Q18_DB_PASS' => (string) $cfg['password'],
                'Q18_SCHEMA' => $schema,
                'Q18_PREFIX' => $prefix,
                'Q18_SPACE' => $space,
                'Q18_WINDOW' => $windowId,
                'Q18_GRANT1' => $this->grantId,
                'Q18_GRANT2' => $grant2Id,
            ],
        );
        $process->setTimeout(30);
        $process->mustRun();

        /** @var array{pid: int, movements_count: int, projection_diffs: list<array<string, mixed>>, window: array{status: string, generation: int, out_through: string}, open_reservation: array{state: string, state_version: int, fence: int}, grant1_used: string, grant2_held: string, binding_a_used: string, binding_b_used: string, consent_m1_used: string, consent_m2_used: string} */
        return json_decode($process->getOutput(), true, flags: JSON_THROW_ON_ERROR);
    }

    private function bindRealDeliveryEvidence(): void
    {
        $this->app->instance(
            DeliveryEvidence::class,
            new DatabaseDeliveryEvidence($this->app->make(StreamStore::class), $this->scope),
        );
    }

    private function findWindow(BillableFeed $feed, string $windowId): BillableWindow
    {
        foreach ($feed->listWindows(Fixture::SPACE, null, 100) as $window) {
            if ($window->id === $windowId) {
                return $window;
            }
        }
        self::fail("Window {$windowId} not found in BillableFeed.");
    }

    private function seedSharedE35Scenario(string $windowId): void
    {
        $now = CommandJournal::now($this->db);
        $this->periodStart = $now->modify('-1 hour');
        $this->periodEnd = $now->modify('+2 hours');
        $this->factTime = $now;

        $this->seedBaseCatalogAndMeter();

        $owner = Fixture::ref('owner', 'M1');
        $funding = $this->app->make(ConfigureFunding::class);
        $poolArgs = [$owner, $this->meter, PoolMode::FiniteGrants, $this->calendar];
        $poolReceipt = $funding->registerPool(
            $this->proof(ConfigureFunding::REGISTER_POOL, 'pool-M1', 'pool-M1', ConfigureFunding::poolInput(...$poolArgs)),
            ...$poolArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $poolReceipt->resultCode);
        $this->pool = (string) $poolReceipt->resultRef;

        $grantArgs = ['lot-1', $owner, '1', '1000', $this->periodStart, $this->periodEnd, Fixture::ref('evidence', 'lot-1')];
        $grantReceipt = $this->app->make(GrantLedger::class)->issueGrant(
            $this->proof(GrantLedger::ISSUE_GRANT, $this->pool, 'grant-1', GrantLedger::issueInput(...$grantArgs)),
            ...$grantArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $grantReceipt->resultCode);
        $this->grantId = (string) $grantReceipt->resultRef;

        $basisM1 = Fixture::ref('basis', 'M1');
        $payerM1 = Fixture::ref('payer', 'M1');
        $evidence = Fixture::ref('evidence', 'M1-agreement');

        foreach (['A' => '800', 'B' => '500'] as $school => $limit) {
            $subject = Fixture::query($school)->beneficiary;
            $assignInput = AssignPlan::input($this->planVersionId, $subject, $this->periodStart, null, $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1);
            $assigned = $this->app->make(AssignPlan::class)->assign(
                Fixture::SPACE, $school, $this->planVersionId, $subject, $this->periodStart, null, 0, 'assign-'.$school,
                $this->proof(AssignPlan::ACTION, $school, 'assign-'.$school, $assignInput), $evidence,
                slot: $school, fundingMode: FundingMode::Direct, includedBasis: $basisM1, overageBasis: $basisM1, payer: $payerM1,
            );
            self::assertNull($assigned->rejection);

            $bindArgs = [$assigned->resultRef, $basisM1, 'direct', $subject, $this->meter, $this->pool, $this->periodStart, null, $school, $limit, $this->calendar];
            $bindReceipt = $funding->bindPool(
                $this->proof(ConfigureFunding::BIND_POOL, 'bind-'.$school, 'bind-'.$school, ConfigureFunding::bindingInput(...$bindArgs)),
                0, ...$bindArgs,
            );
            self::assertSame(CommandResultCode::Succeeded, $bindReceipt->resultCode);
            $this->seedHead('subject', $subject->key());
        }
        $this->seedHead('stream', AuthorityHeads::STREAM_SCOPE_KEY);

        $consentArgs = ['M1-bucket', $basisM1, $payerM1, $payerM1, Fixture::ref('agreement', 'M1'), '1',
            Fixture::ref('component', 'overage'), $this->meter, 'token', '300', $this->calendar, 'postpaid',
            $evidence, str_repeat('a', 64), $this->periodStart, null, Fixture::ref('price', 'token-v1'), 'v1'];
        $consentReceipt = $funding->setConsent(
            $this->proof(ConfigureFunding::SET_CONSENT, 'M1', 'consent-M1', ConfigureFunding::consentInput(...$consentArgs)),
            0, ...$consentArgs,
        );
        self::assertSame(CommandResultCode::Succeeded, $consentReceipt->resultCode);

        $this->insertWindow($windowId, 'M1', [$basisM1], ['worker/period' => $this->workerSource]);
    }

    private function seedBaseCatalogAndMeter(): void
    {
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
        $this->planVersionId = $draft;

        $this->meter = (string) Str::uuid();
        $this->db->table('trf_meters')->insert([
            'space_id' => Fixture::SPACE, 'id' => $this->meter, 'meter_key' => 'token', 'version' => 'v1', 'unit' => 'token',
            'scale' => 0, 'aggregation' => 'additive', 'dimension_schema' => '{}', 'handler_id' => 'tokens',
            'handler_version' => 'v1', 'digest' => str_repeat('a', 64),
        ]);
    }

    /**
     * @param  list<Ref>  $bases
     * @param  array<string, Ref>  $requiredInputs
     */
    private function insertWindow(string $windowId, string $partition, array $bases, array $requiredInputs): void
    {
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $windowId,
            'export_partition' => $partition,
            'period_ref' => 'period-1',
            'starts_at' => CatalogStore::timestamp($this->periodStart),
            'ends_at' => CatalogStore::timestamp($this->periodEnd),
            'status' => 'open',
            'basis_refs' => CanonicalJson::encode($bases),
            'required_inputs' => CanonicalJson::encode((object) $requiredInputs),
            'seller_ref' => $this->seller->key(),
            'environment' => 'test',
            'billium_source_ref' => $this->billiumSource->key(),
        ]);
        foreach ($requiredInputs as $inputPartition => $source) {
            $this->db->table('trf_window_sources')->insert([
                'space_id' => Fixture::SPACE,
                'window_id' => $windowId,
                'input_partition' => $inputPartition,
                'source_ref' => $source->key(),
            ]);
        }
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
        self::assertNotNull($hold->reservationId, $hold->reason ?? json_encode($hold->command->resultBody));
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
        self::assertTrue($dispatched->dispatchAuthorized, $dispatched->reason ?? '');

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
}
