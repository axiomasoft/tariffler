<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Contracts\FeedScopeAuthorizer;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class DatabaseBillableFeedQ10bPostgresTest extends TestCase
{
    private const string WINDOW_ID = '00000000-0000-4000-8000-000000000b01';

    private const string EMPTY_WINDOW_ID = '00000000-0000-4000-8000-000000000b02';

    private const string NO_DEST_WINDOW_ID = '00000000-0000-4000-8000-000000000b03';

    private PostgresConnection $db;

    private PostgresConnection $direct;

    private string $schema;

    private Ref $seller;

    private Ref $source;

    private Ref $worker;

    private FeedScope $scope;

    private FeedScope $foreignScope;

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q10b_'.bin2hex(random_bytes(6));
        DB::connection('pgsql')->statement("CREATE SCHEMA $this->schema");
        DB::connection('pgsql')->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        DB::purge('pgsql');
        Fixture::configure($this->app, $this->schema);
        $this->db = CentralConnection::database();
        $this->direct = CentralConnection::database(direct: true);
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/core/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => 'pgsql::direct', '--force' => true]), Artisan::output());

        $this->seller = Fixture::ref('seller', 'acme');
        $this->source = Fixture::ref('source', 'billium-usage');
        $this->worker = Fixture::ref('source', 'worker');
        $this->scope = new FeedScope(Fixture::SPACE, 'flex-inst-1', $this->seller, 'production', $this->source);
        $this->foreignScope = new FeedScope(Fixture::SPACE, 'flex-inst-2', $this->seller, 'production', $this->source);
        $this->startsAt = new DateTimeImmutable('2026-11-01T00:00:00.000000Z');
        $this->endsAt = new DateTimeImmutable('2026-12-01T00:00:00.000000Z');

        $this->db->table('trf_spaces')->insert([
            'id' => Fixture::SPACE,
            'seller_namespace' => $this->seller->namespace,
            'seller_type' => $this->seller->type,
            'seller_external_id' => $this->seller->externalId,
            'environment' => 'production',
            'namespace' => 'test',
            'space_key' => 'q10b-space',
        ]);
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

    public function test_empty_window_and_bounded_pagination_with_concurrent_row_4_and_v1_rollback_parity(): void
    {
        $this->seedWindow(self::EMPTY_WINDOW_ID, 'empty', '2026-10', $this->seller, 'production', $this->source);
        $this->seedWindow(self::WINDOW_ID, 'M1', '2026-11', $this->seller, 'production', $this->source);
        $l1 = $this->seedOutboxLine(self::WINDOW_ID, '1', '100', 'fact-1');
        $l2 = $this->seedOutboxLine(self::WINDOW_ID, '2', '200', 'fact-2');
        $l3 = $this->seedOutboxLine(self::WINDOW_ID, '3', '300', 'fact-3');
        $this->setOutThrough(self::WINDOW_ID, '3');

        $receipts = new Q10bReceiptLedger;
        $authorizer = new Q10bScopeAuthorizer($this->scope->digest());
        $feed = new DatabaseBillableFeed($this->app->make(StreamStore::class), $authorizer, $receipts);

        // Empty window: position 0, continuous, no rows, does not block sealing.
        $emptyBoundary = $feed->openWindow($this->scope, self::EMPTY_WINDOW_ID);
        self::assertSame('0', $emptyBoundary->outThrough);
        $emptyPos = $feed->position($this->scope, $emptyBoundary);
        self::assertSame('0', $emptyPos->confirmedThrough);
        self::assertSame(FeedPositionStatus::Continuous, $emptyPos->status);
        self::assertFalse($emptyPos->blocksSeal);
        $emptyPage = $feed->readPage($this->scope, $emptyBoundary);
        self::assertSame([], $emptyPage->lines);
        self::assertSame('0', $emptyPage->nextCursor);
        self::assertFalse($emptyPage->hasMore);
        self::assertFalse($emptyPage->hasPhysicalGap());

        // Fixed boundary 3: full page (limit=2), then concurrent row 4 inserted before page 2.
        $boundary3 = $feed->openWindow($this->scope, self::WINDOW_ID);
        self::assertSame('3', $boundary3->outThrough);
        $page1 = $feed->readPage($this->scope, $boundary3, '0', 2);
        self::assertSame(['1', '2'], array_map(static fn (BillableLine $line): string => $line->outSeq, $page1->lines));
        self::assertSame('2', $page1->nextCursor);
        self::assertTrue($page1->hasMore);
        self::assertFalse($page1->hasPhysicalGap());

        // Row 4 arrives concurrently while consumer continues on boundary 3.
        $l4 = $this->seedOutboxLine(self::WINDOW_ID, '4', '400', 'fact-4');
        $this->setOutThrough(self::WINDOW_ID, '4');

        $page2 = $feed->readPage($this->scope, $boundary3, $page1->nextCursor, 2);
        self::assertSame(['3'], array_map(static fn (BillableLine $line): string => $line->outSeq, $page2->lines));
        self::assertSame('3', $page2->nextCursor);
        self::assertFalse($page2->hasMore);
        self::assertFalse($page2->hasPhysicalGap());

        // Replay of page 1 on the same boundary 3 is identical and contains no row 4.
        self::assertEquals($page1, $feed->readPage($this->scope, $boundary3, '0', 2));

        // Z7 missing receipt: receipts 1 and 3 recorded -> confirmed prefix stops at 1, awaiting 2.
        $receipts->ack($l1['out_seq'], $l1['digest']);
        $receipts->ack($l3['out_seq'], $l3['digest']);
        $posBefore2 = $feed->position($this->scope, $boundary3);
        self::assertSame('1', $posBefore2->confirmedThrough);
        self::assertSame(FeedPositionStatus::MissingReceipt, $posBefore2->status);
        self::assertSame('2', $posBefore2->firstGapSeq);
        self::assertTrue($posBefore2->blocksSeal);
        self::assertSame('delivery_ack_missing', $posBefore2->reason);

        // Reads never mutate receipts.
        self::assertSame(['1', '3'], array_column($receipts->rows, 0));

        // After receipt 2 is saved -> boundary 3 is continuous at 3.
        $receipts->ack($l2['out_seq'], $l2['digest']);
        $posAfter2 = $feed->position($this->scope, $boundary3);
        self::assertSame('3', $posAfter2->confirmedThrough);
        self::assertSame(FeedPositionStatus::Continuous, $posAfter2->status);
        self::assertNull($posAfter2->firstGapSeq);
        self::assertFalse($posAfter2->blocksSeal);

        // New pass captures boundary 4 and reads row 4 after 3.
        $boundary4 = $feed->openWindow($this->scope, self::WINDOW_ID);
        self::assertSame('4', $boundary4->outThrough);
        $nextPass = $feed->readPage($this->scope, $boundary4, '3', 2);
        self::assertSame([$l4['outbox_id']], array_map(static fn (BillableLine $line): string => $line->outboxId, $nextPass->lines));
        self::assertSame('4', $nextPass->nextCursor);
        self::assertFalse($nextPass->hasMore);

        // Rollback parity: legacy BillableFeed@1.0 reads identical lines/bytes/order on boundary 3.
        $legacyFeed = $this->app->make(BillableFeed::class);
        self::assertInstanceOf(BillableFeedV2::class, $this->app->make(BillableFeedV2::class));
        $legacyWindows = array_column($legacyFeed->listWindows(Fixture::SPACE), null, 'id');
        $legacyThrough3 = array_values(array_filter(
            $legacyFeed->readAfter($legacyWindows[self::WINDOW_ID], '0', 100),
            static fn (BillableLine $line): bool => bccomp($line->outSeq, '3', 0) <= 0,
        ));
        $v2All3 = $feed->readPage($this->scope, $boundary3, '0', 100)->lines;
        self::assertEquals($legacyThrough3, $v2All3);
        self::assertEquals($legacyThrough3[0], $feed->readLine(['spaceId' => Fixture::SPACE, 'outboxId' => $l1['outbox_id']]));

        // Exact manifest lookup: generation 1 exists, generation 2 returns null (never substitutes 1).
        $this->seedManifest(self::WINDOW_ID, 1, '3');
        $m1 = $feed->manifest($this->scope, self::WINDOW_ID, 1);
        self::assertNotNull($m1);
        self::assertSame(1, $m1->generation);
        self::assertEquals($m1, $legacyFeed->manifest($legacyWindows[self::WINDOW_ID], 1));
        self::assertNull($feed->manifest($this->scope, self::WINDOW_ID, 2));

        // Invalid page limits and out-of-range cursor rejected.
        $scope = $this->scope;
        $this->assertInvalid(static fn () => $feed->readPage($scope, $boundary3, '0', 0));
        $this->assertInvalid(static fn () => $feed->readPage($scope, $boundary3, '0', 101));
        $this->assertInvalid(static fn () => $feed->readPage($scope, $boundary3, '4', 10));
        $this->assertInvalid(static fn () => $feed->manifest($scope, self::WINDOW_ID, 0));
    }

    public function test_z7_physical_gap_at_seq_2_blocks_seal_even_with_acks_for_1_and_3(): void
    {
        $this->seedWindow(self::WINDOW_ID, 'M1', '2026-11', $this->seller, 'production', $this->source);
        $l1 = $this->seedOutboxLine(self::WINDOW_ID, '1', '100', 'gap-1');
        // Row 2 is physically absent in trf_outbox while out_through = 3.
        $l3 = $this->seedOutboxLine(self::WINDOW_ID, '3', '300', 'gap-3');
        $this->setOutThrough(self::WINDOW_ID, '3');

        $receipts = new Q10bReceiptLedger;
        $receipts->ack($l1['out_seq'], $l1['digest']);
        $receipts->ack($l3['out_seq'], $l3['digest']);
        $feed = new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $receipts);

        $boundary = $feed->openWindow($this->scope, self::WINDOW_ID);
        $position = $feed->position($this->scope, $boundary);
        self::assertSame('1', $position->confirmedThrough);
        self::assertSame(FeedPositionStatus::PhysicalGap, $position->status);
        self::assertSame('2', $position->firstGapSeq);
        self::assertTrue($position->blocksSeal);
        self::assertSame('outbox_gap', $position->reason);

        // Even if a buggy DeliveryEvidence claims all 3 were acked, physical gap still wins and blocks seal.
        $overClaiming = new class($l1['digest'], $l3['digest']) implements DeliveryEvidence
        {
            public function __construct(private string $d1, private string $d3) {}

            public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
            {
                return new DeliveryAcknowledgement('3', DeliveryDigest::pairs([['1', $this->d1], ['3', $this->d3]]));
            }
        };
        $strictFeed = new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $overClaiming);
        $strictPos = $strictFeed->position($this->scope, $boundary);
        self::assertSame('1', $strictPos->confirmedThrough);
        self::assertSame(FeedPositionStatus::PhysicalGap, $strictPos->status);
        self::assertTrue($strictPos->blocksSeal);

        // Page reads stop before missing seq 2 and report gapAtSeq=2.
        $pageFrom0 = $feed->readPage($this->scope, $boundary, '0', 100);
        self::assertSame(['1'], array_map(static fn (BillableLine $line): string => $line->outSeq, $pageFrom0->lines));
        self::assertSame('1', $pageFrom0->nextCursor);
        self::assertFalse($pageFrom0->hasMore);
        self::assertSame('2', $pageFrom0->gapAtSeq);
        self::assertTrue($pageFrom0->hasPhysicalGap());

        $pageFrom1 = $feed->readPage($this->scope, $boundary, '1', 100);
        self::assertSame([], $pageFrom1->lines);
        self::assertSame('1', $pageFrom1->nextCursor);
        self::assertFalse($pageFrom1->hasMore);
        self::assertSame('2', $pageFrom1->gapAtSeq);
    }

    public function test_foreign_scope_unauthorized_authorizer_missing_destination_and_conflicts_fail_closed(): void
    {
        $this->seedWindow(self::WINDOW_ID, 'M1', '2026-11', $this->seller, 'production', $this->source);
        $this->seedWindow(self::NO_DEST_WINDOW_ID, 'M2', '2026-11', null, null, null);
        $l1 = $this->seedOutboxLine(self::WINDOW_ID, '1', '100', 'sec-1');
        $this->setOutThrough(self::WINDOW_ID, '1');

        $receipts = new Q10bReceiptLedger;
        $authorizer = new Q10bScopeAuthorizer($this->scope->digest());
        $feed = new DatabaseBillableFeed($this->app->make(StreamStore::class), $authorizer, $receipts);
        $boundary = $feed->openWindow($this->scope, self::WINDOW_ID);

        // Foreign scope rejected on every call without returning rows or mutating receipts.
        $scope = $this->scope;
        $foreignScope = $this->foreignScope;
        $this->assertDenied(static fn () => $feed->openWindow($foreignScope, self::WINDOW_ID));
        $this->assertDenied(static fn () => $feed->position($foreignScope, $boundary));
        $this->assertDenied(static fn () => $feed->readPage($foreignScope, $boundary));
        $this->assertDenied(static fn () => $feed->manifest($foreignScope, self::WINDOW_ID, 1));
        self::assertSame([], $receipts->rows);

        // Window missing seller/environment/source fails closed even without authorizer.
        $unauthFeed = new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $receipts);
        $this->assertDenied(static fn () => $unauthFeed->openWindow($scope, self::NO_DEST_WINDOW_ID));
        $this->assertDenied(static fn () => $unauthFeed->manifest($scope, self::NO_DEST_WINDOW_ID, 1));
        // Wrong space / unknown window fails closed.
        $otherSpaceScope = new FeedScope('00000000-0000-4000-8000-000000000099', 'flex-inst-1', $this->seller, 'production', $this->source);
        $this->assertDenied(static fn () => $unauthFeed->openWindow($otherSpaceScope, self::WINDOW_ID));
        // Boundary opened for scope A cannot be replayed by scope B even without authorizer.
        $this->assertDenied(static fn () => $unauthFeed->readPage($foreignScope, $boundary));
        $this->assertDenied(static fn () => $unauthFeed->position($foreignScope, $boundary));
        self::assertSame([], $receipts->rows);

        // Receipt conflict / digest mismatch blocks sealing.
        $conflicted = new class implements DeliveryEvidence
        {
            public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
            {
                return new DeliveryAcknowledgement('0', null, true);
            }
        };
        $conflictPos = (new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $conflicted))
            ->position($this->scope, $boundary);
        self::assertSame(FeedPositionStatus::Conflict, $conflictPos->status);
        self::assertTrue($conflictPos->blocksSeal);
        self::assertSame('delivery_conflict', $conflictPos->reason);

        $badDigest = new class implements DeliveryEvidence
        {
            public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
            {
                return new DeliveryAcknowledgement('1', DeliveryDigest::pairs([['1', str_repeat('0', 64)]]));
            }
        };
        $badDigestPos = (new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $badDigest))
            ->position($this->scope, $boundary);
        self::assertSame(FeedPositionStatus::Conflict, $badDigestPos->status);
        self::assertTrue($badDigestPos->blocksSeal);
        self::assertSame('delivery_ack_digest_mismatch', $badDigestPos->reason);

        // Confirm normal receipt resolves cleanly.
        $receipts->ack($l1['out_seq'], $l1['digest']);
        self::assertSame(FeedPositionStatus::Continuous, $feed->position($this->scope, $boundary)->status);

        // Partial prefix with null digest (as returned by FlexCrmDeliveryEvidence/DatabaseDeliveryEvidence)
        // must report MissingReceipt instead of Conflict, while full count with null digest stays Conflict.
        $partialNullDigest = new class implements DeliveryEvidence
        {
            public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
            {
                return new DeliveryAcknowledgement('1', null, false);
            }
        };
        $this->seedOutboxLine(self::WINDOW_ID, '2', '200', 'sec-2');
        $this->setOutThrough(self::WINDOW_ID, '2');
        $boundary2 = $feed->openWindow($this->scope, self::WINDOW_ID);
        $partialPos = (new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $partialNullDigest))
            ->position($this->scope, $boundary2);
        self::assertSame('1', $partialPos->confirmedThrough);
        self::assertSame(FeedPositionStatus::MissingReceipt, $partialPos->status);
        self::assertSame('2', $partialPos->firstGapSeq);
        self::assertTrue($partialPos->blocksSeal);
        self::assertSame('delivery_ack_missing', $partialPos->reason);

        $fullNullDigest = new class implements DeliveryEvidence
        {
            public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
            {
                return new DeliveryAcknowledgement('2', null, false);
            }
        };
        $fullNullPos = (new DatabaseBillableFeed($this->app->make(StreamStore::class), null, $fullNullDigest))
            ->position($this->scope, $boundary2);
        self::assertSame('0', $fullNullPos->confirmedThrough);
        self::assertSame(FeedPositionStatus::Conflict, $fullNullPos->status);
        self::assertSame('delivery_ack_digest_mismatch', $fullNullPos->reason);
    }

    private function seedWindow(
        string $id,
        string $partition,
        string $period,
        ?Ref $seller,
        ?string $environment,
        ?Ref $billiumSource,
    ): void {
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $id,
            'export_partition' => $partition,
            'period_ref' => $period,
            'starts_at' => CatalogStore::timestamp($this->startsAt),
            'ends_at' => CatalogStore::timestamp($this->endsAt),
            'basis_refs' => '[]',
            'required_inputs' => '{}',
            'seller_ref' => $seller?->key(),
            'environment' => $environment,
            'billium_source_ref' => $billiumSource?->key(),
            'status' => 'open',
            'generation' => 1,
        ]);
    }

    /** @return array{outbox_id: string, out_seq: numeric-string, digest: string} */
    private function seedOutboxLine(string $windowId, string $seq, string $qty, string $fact): array
    {
        $snapshotId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $outboxId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        $lineKey = hash('sha256', 'line:'.$fact);

        $this->db->table('trf_meters')->insertOrIgnore([
            'space_id' => Fixture::SPACE,
            'id' => $meterId,
            'meter_key' => 'tokens_'.$fact,
            'version' => 'v1',
            'unit' => 'token',
            'scale' => 0,
            'aggregation' => 'additive',
            'dimension_schema' => '{}',
            'handler_id' => 'additive',
            'handler_version' => '1.0',
            'digest' => hash('sha256', 'meter:'.$fact),
        ]);
        $this->db->table('trf_decision_snapshots')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $snapshotId,
            'format_version' => 1,
            'effective_at' => CatalogStore::timestamp($this->startsAt),
            'known_seq' => 1,
            'original_basis_ref' => Fixture::ref('basis', 'M1')->key(),
            'period_ref' => '2026-11',
            'body' => CanonicalJson::encode((object) ['windows' => [['id' => $windowId]]]),
            'digest' => hash('sha256', 'snap:'.$fact),
        ]);
        $this->db->transaction(function () use ($revisionId, $snapshotId, $meterId, $fact, $qty): void {
            $this->db->table('trf_usage_revisions')->insert([
                'space_id' => Fixture::SPACE,
                'id' => $revisionId,
                'source_ref' => $this->worker->key(),
                'fact_id' => $fact,
                'revision' => 1,
                'snapshot_id' => $snapshotId,
                'meter_id' => $meterId,
                'unit' => 'token',
                'quantity' => $qty,
                'physical_breakdown' => '{}',
                'started_at' => CatalogStore::timestamp($this->startsAt),
                'ended_at' => CatalogStore::timestamp($this->startsAt->modify('+1 minute')),
                'evidence_ref' => Fixture::ref('evidence', $fact)->key(),
                'digest' => hash('sha256', 'rev:'.$fact),
                'result_body' => '{}',
            ]);
            $this->db->table('trf_usage_allocations')->insert([
                'space_id' => Fixture::SPACE,
                'id' => (string) Str::uuid(),
                'usage_revision_id' => $revisionId,
                'slice_key' => 'seed',
                'kind' => 'unresolved',
                'quantity' => $qty,
                'reason' => 'seed_for_outbox_test',
            ]);
        });
        $payload = CanonicalJson::encode((object) [
            'schema' => 'tariffler.billable-line.v1',
            'space' => Fixture::SPACE,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $lineKey,
            'fact_id' => $lineKey,
            'export_revision' => '1',
            'usage_fact_id' => $fact,
            'usage_revision_id' => $revisionId,
            'mapping_ref' => 'M1-v1',
            'quantity' => $qty,
            'unit' => 'token',
        ]);
        $digest = hash('sha256', $payload);
        $this->db->table('trf_outbox')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $outboxId,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $lineKey,
            'source_ref' => $this->worker->key(),
            'fact_id' => $lineKey,
            'export_revision' => '1',
            'usage_revision_id' => $revisionId,
            'mapping_ref' => 'M1-v1',
            'quantity' => $qty,
            'payload' => $payload,
            'digest' => $digest,
        ]);

        /** @var numeric-string $seq */
        return ['outbox_id' => $outboxId, 'out_seq' => $seq, 'digest' => $digest];
    }

    public function test_v2_manifest_validates_generation_and_returns_null_when_missing(): void
    {
        $this->seedWindow(self::WINDOW_ID, 'part-a', '2026-11', $this->seller, 'production', $this->source);
        $this->setOutThrough(self::WINDOW_ID, '0');
        $feed = new DatabaseBillableFeed($this->app->make(StreamStore::class));

        $this->assertInvalid(fn () => $feed->manifest($this->scope, self::WINDOW_ID, 0));
        $this->assertInvalid(fn () => $feed->manifest($this->scope, self::WINDOW_ID, -1));
        self::assertNull($feed->manifest($this->scope, self::WINDOW_ID, 99));
        self::assertSame('pgsql', CentralConnection::name());
    }

    /** @param numeric-string $through */
    private function setOutThrough(string $windowId, string $through): void
    {
        $this->db->table('trf_outbox_sequences')->upsert(
            [['space_id' => Fixture::SPACE, 'window_id' => $windowId, 'out_through' => $through]],
            ['space_id', 'window_id'],
            ['out_through'],
        );
    }

    /** @param numeric-string $through */
    private function seedManifest(string $windowId, int $generation, string $through): void
    {
        $effective = DeliveryDigest::pairs([]);
        $payload = CanonicalJson::encode((object) [
            'schema' => 'tariffler.window-manifest.v1',
            'space_id' => Fixture::SPACE,
            'window_id' => $windowId,
            'generation' => $generation,
            'prior_digest' => null,
            'zero_billable' => $through === '0',
            'bills_count' => $through,
            'out_through' => $through,
            'effective_revisions_digest' => $effective,
        ]);
        $this->db->table('trf_window_manifests')->insert([
            'space_id' => Fixture::SPACE,
            'window_id' => $windowId,
            'generation' => $generation,
            'prior_digest' => null,
            'zero_billable' => $through === '0',
            'bills_count' => $through,
            'out_through' => $through,
            'effective_revisions_digest' => $effective,
            'digest' => hash('sha256', $payload),
            'payload' => $payload,
        ]);
        $this->db->table('trf_stream_windows')->where('id', $windowId)->update([
            'status' => 'sealed',
            'generation' => $generation,
            'sealed_out_through' => $through,
        ]);
    }

    /** @param callable(): mixed $fn */
    private function assertDenied(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected FeedAccessDenied.');
        } catch (FeedAccessDenied) {
            $this->addToAssertionCount(1);
        }
    }

    /** @param callable(): mixed $fn */
    private function assertInvalid(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}

final class Q10bScopeAuthorizer implements FeedScopeAuthorizer
{
    public function __construct(private readonly string $allowedDigest) {}

    public function authorize(FeedScope $scope): void
    {
        if (! hash_equals($this->allowedDigest, $scope->digest())) {
            throw new FeedAccessDenied('unauthorized_scope');
        }
    }
}

final class Q10bReceiptLedger implements DeliveryEvidence
{
    /** @var list<array{numeric-string, string}> */
    public array $rows = [];

    /** @param numeric-string $seq */
    public function ack(string $seq, string $digest): void
    {
        $this->rows[] = [$seq, $digest];
    }

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        $bySeq = [];
        foreach ($this->rows as [$seq, $digest]) {
            $bySeq[$seq] = $digest;
        }
        $prefix = [];
        $count = '0';
        for ($next = '1'; bccomp($next, $through, 0) <= 0; $next = bcadd($next, '1', 0)) {
            if (! isset($bySeq[$next])) {
                break;
            }
            $prefix[] = [$next, $bySeq[$next]];
            $count = $next;
        }

        return new DeliveryAcknowledgement($count, DeliveryDigest::pairs($prefix));
    }
}
