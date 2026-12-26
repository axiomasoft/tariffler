<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;

require_once __DIR__.'/../Concurrency/ReservationHarness.php';

final class DeliveryReceiptsQ12PostgresTest extends TestCase
{
    private const string WINDOW_A = '00000000-0000-4000-8000-000000000c01';

    private const string WINDOW_B = '00000000-0000-4000-8000-000000000c02';

    private PostgresConnection $db;

    private PostgresConnection $direct;

    private string $schema;

    private Ref $seller;

    private Ref $source;

    private Ref $worker;

    private FeedScope $scope;

    private FeedScope $otherRecipient;

    private DateTimeImmutable $startsAt;

    private DateTimeImmutable $endsAt;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class, QuotasServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->schema = 'q12_'.bin2hex(random_bytes(6));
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
        $this->otherRecipient = new FeedScope(Fixture::SPACE, 'flex-inst-2', $this->seller, 'production', $this->source);
        $this->startsAt = new DateTimeImmutable('2026-11-01T00:00:00.000000Z');
        $this->endsAt = new DateTimeImmutable('2026-12-01T00:00:00.000000Z');

        $this->db->table('trf_spaces')->insert([
            'id' => Fixture::SPACE,
            'seller_namespace' => $this->seller->namespace,
            'seller_type' => $this->seller->type,
            'seller_external_id' => $this->seller->externalId,
            'environment' => 'production',
            'namespace' => 'test',
            'space_key' => 'q12-space',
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

    public function test_ack_prefix_1_1_3_interruption_before_and_after_commit_replay_conflict_and_multi_recipient_isolation(): void
    {
        $this->seedWindow(self::WINDOW_A, 'M1', '2026-11');
        $this->seedWindow(self::WINDOW_B, 'M2', '2026-11');
        $l1 = $this->seedOutboxLine(self::WINDOW_A, '1', '100', 'fact-1');
        $l2 = $this->seedOutboxLine(self::WINDOW_A, '2', '200', 'fact-2');
        $l3 = $this->seedOutboxLine(self::WINDOW_A, '3', '300', 'fact-3');
        $this->setOutThrough(self::WINDOW_A, '3');

        $b1 = $this->seedOutboxLine(self::WINDOW_B, '1', '50', 'winb-1');
        $this->setOutThrough(self::WINDOW_B, '1');

        $store = $this->app->make(StreamStore::class);
        $feed = new DatabaseBillableFeed($store);
        $boundaryA = $feed->openWindow($this->scope, self::WINDOW_A);
        $boundaryB = $feed->openWindow($this->scope, self::WINDOW_B);

        // Interruption BEFORE commit rolls back the receipt insert completely.
        $failInsert = true;
        $this->direct->listen(static function (QueryExecuted $query) use (&$failInsert): void {
            if ($failInsert && str_starts_with($query->sql, 'insert into "'.Fixture::PREFIX.'trf_delivery_receipts"')) {
                $failInsert = false;
                throw new RuntimeException('interrupted before receipt commit');
            }
        });
        $req1 = new FeedAcknowledgementRequest($l1['outbox_id'], '1', $l1['digest'], 'billium-rcpt-1');
        try {
            $feed->acknowledge($this->scope, $boundaryA, $req1);
            self::fail('Expected transaction interruption before commit.');
        } catch (RuntimeException $interrupted) {
            self::assertSame('interrupted before receipt commit', $interrupted->getMessage());
        }
        self::assertSame(0, $this->db->table('trf_delivery_receipts')->count());
        self::assertSame('0', $feed->position($this->scope, $boundaryA)->confirmedThrough);

        // Commit seq 1 -> prefix 1 (missing 2).
        $r1 = $feed->acknowledge($this->scope, $boundaryA, $req1);
        self::assertSame(FeedAckOutcome::Recorded, $r1->outcome);
        self::assertSame('1', $r1->position->confirmedThrough);
        self::assertSame(FeedPositionStatus::MissingReceipt, $r1->position->status);
        self::assertSame('2', $r1->position->firstGapSeq);

        // Simulated lost response after commit: exact retry returns Replayed with the original receipt and 1 row.
        $replay1 = $feed->acknowledge($this->scope, $boundaryA, $req1);
        self::assertSame(FeedAckOutcome::Replayed, $replay1->outcome);
        self::assertSame('billium-rcpt-1', $replay1->committedReceiptRef);
        self::assertSame($l1['digest'], $replay1->committedDigest);
        self::assertSame(1, $this->db->table('trf_delivery_receipts')->count());

        // Commit seq 3 before seq 2 -> prefix stays 1!
        $r3 = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($l3['outbox_id'], '3', $l3['digest'], 'billium-rcpt-3'));
        self::assertSame(FeedAckOutcome::Recorded, $r3->outcome);
        self::assertSame('1', $r3->position->confirmedThrough);
        self::assertSame('2', $r3->position->firstGapSeq);
        self::assertSame(FeedPositionStatus::MissingReceipt, $r3->position->status);

        // Separate recipient scope NEVER shares inst-1 receipts.
        $otherBoundaryA = $feed->openWindow($this->otherRecipient, self::WINDOW_A);
        $otherPos = $feed->position($this->otherRecipient, $otherBoundaryA);
        self::assertSame('0', $otherPos->confirmedThrough);
        self::assertSame(FeedPositionStatus::MissingReceipt, $otherPos->status);

        // Foreign scope rejected without mutating receipts.
        try {
            $feed->acknowledge($this->otherRecipient, $boundaryA, $req1);
            self::fail('Expected FeedAccessDenied for foreign scope.');
        } catch (FeedAccessDenied) {
            $this->addToAssertionCount(1);
        }

        // Commit seq 2 -> prefix jumps to 3 (Continuous).
        $r2 = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($l2['outbox_id'], '2', $l2['digest'], 'billium-rcpt-2'));
        self::assertSame(FeedAckOutcome::Recorded, $r2->outcome);
        self::assertSame('3', $r2->position->confirmedThrough);
        self::assertSame(FeedPositionStatus::Continuous, $r2->position->status);
        self::assertFalse($r2->position->blocksSeal);

        // Foreign/different receipt with same digest d1 -> Conflict, original receipt preserved, seals blocked!
        $conflictedRcpt = $feed->acknowledge(
            $this->scope,
            $boundaryA,
            new FeedAcknowledgementRequest($l1['outbox_id'], '1', $l1['digest'], 'billium-rcpt-FOREIGN'),
        );
        self::assertSame(FeedAckOutcome::Conflict, $conflictedRcpt->outcome);
        self::assertSame('delivery_receipt_conflict', $conflictedRcpt->reason);
        self::assertSame('billium-rcpt-1', $conflictedRcpt->committedReceiptRef);
        self::assertSame($l1['digest'], $conflictedRcpt->committedDigest);
        self::assertSame('0', $conflictedRcpt->position->confirmedThrough);
        self::assertSame(FeedPositionStatus::Conflict, $conflictedRcpt->position->status);
        self::assertTrue($conflictedRcpt->position->blocksSeal);

        // Original receipt remains intact in DB after conflict.
        $row1 = $this->db->table('trf_delivery_receipts')
            ->where('scope_digest', $this->scope->digest())
            ->where('outbox_id', $l1['outbox_id'])
            ->sole();
        self::assertSame('billium-rcpt-1', $row1->receipt_ref);
        self::assertSame($l1['digest'], $row1->committed_digest);
        self::assertTrue($row1->conflicted);
        self::assertSame('billium-rcpt-FOREIGN', $row1->conflict_receipt_ref);

        // SQL immutability trigger blocks overwriting receipt_ref or clearing conflicted.
        $this->assertSqlState('55000', fn () => $this->db->table('trf_delivery_receipts')
            ->where('outbox_id', $l1['outbox_id'])->update(['receipt_ref' => 'tampered']));
        $this->assertSqlState('55000', fn () => $this->db->table('trf_delivery_receipts')
            ->where('outbox_id', $l1['outbox_id'])->update(['conflicted' => false, 'conflict_reason' => null, 'conflict_digest' => null, 'conflict_receipt_ref' => null, 'conflicted_at' => null]));
        $this->assertSqlState('55000', fn () => $this->db->table('trf_delivery_receipts')
            ->where('outbox_id', $l1['outbox_id'])->delete());

        // SealWindow sees delivery_conflict for WINDOW_A.
        $this->attestWindow(self::WINDOW_A);
        $seal = new SealWindow($store, new DatabaseDeliveryEvidence($store, $this->scope));
        self::assertSame('delivery_conflict', $seal->seal(Fixture::SPACE, self::WINDOW_A)->reason);

        // Independent WINDOW_B continues acknowledging and sealing cleanly!
        $rb1 = $feed->acknowledge($this->scope, $boundaryB, new FeedAcknowledgementRequest($b1['outbox_id'], '1', $b1['digest'], 'billium-winb-1'));
        self::assertSame(FeedAckOutcome::Recorded, $rb1->outcome);
        self::assertSame(FeedPositionStatus::Continuous, $rb1->position->status);
        $this->attestWindow(self::WINDOW_B);
        $manifestB = $seal->seal(Fixture::SPACE, self::WINDOW_B)->manifest;
        self::assertNotNull($manifestB);
        self::assertSame('1', $manifestB->outThrough);

        // Unknown outboxId / mismatched seq / out-of-boundary seq handled cleanly.
        $missing = $feed->acknowledge($this->scope, $boundaryB, new FeedAcknowledgementRequest((string) Str::uuid(), '1', $b1['digest'], 'rcpt-x'));
        self::assertSame(FeedAckOutcome::LineNotFound, $missing->outcome);
        $mismatch = $feed->acknowledge($this->scope, $boundaryB, new FeedAcknowledgementRequest($l1['outbox_id'], '1', $l1['digest'], 'rcpt-y'));
        self::assertSame(FeedAckOutcome::Conflict, $mismatch->outcome);
        self::assertSame('outbox_line_mismatch', $mismatch->reason);
        $this->expectException(InvalidArgumentException::class);
        $feed->acknowledge($this->scope, $boundaryB, new FeedAcknowledgementRequest($b1['outbox_id'], '2', $b1['digest'], 'rcpt-z'));
    }

    public function test_z8_e51_digest_conflict_quarantine_and_revision_2_waits_for_revision_1(): void
    {
        $this->seedWindow(self::WINDOW_A, 'M1', '2026-11');
        $this->seedWindow(self::WINDOW_B, 'M2', '2026-11');
        $sharedLineKey = hash('sha256', 'line:z8-shared');
        $rev1 = $this->seedOutboxLine(self::WINDOW_A, '1', '300', 'z8-fact-1', $sharedLineKey, '1');
        $rev2 = $this->seedOutboxLine(self::WINDOW_A, '2', '250', 'z8-fact-2', $sharedLineKey, '2');
        $this->setOutThrough(self::WINDOW_A, '2');

        $winBLine = $this->seedOutboxLine(self::WINDOW_B, '1', '80', 'z8-other');
        $this->setOutThrough(self::WINDOW_B, '1');

        $store = $this->app->make(StreamStore::class);
        $feed = new DatabaseBillableFeed($store);
        $boundaryA = $feed->openWindow($this->scope, self::WINDOW_A);
        $boundaryB = $feed->openWindow($this->scope, self::WINDOW_B);

        // E5.1/out-of-order: rev 2 arrives before rev 1 -> waits (not quarantined!), prefix stays 0.
        $rev2Early = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($rev2['outbox_id'], '2', $rev2['digest'], 'rcpt-rev2'));
        self::assertSame(FeedAckOutcome::Conflict, $rev2Early->outcome);
        self::assertSame('predecessor_revision_unacknowledged', $rev2Early->reason);
        self::assertSame('0', $rev2Early->position->confirmedThrough);
        self::assertSame(0, $this->db->table('trf_delivery_receipts')->count());

        // Ack rev 1 with d1 -> Recorded, prefix 1.
        $rev1Ack = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($rev1['outbox_id'], '1', $rev1['digest'], 'rcpt-rev1'));
        self::assertSame(FeedAckOutcome::Recorded, $rev1Ack->outcome);
        self::assertSame('1', $rev1Ack->position->confirmedThrough);

        // Now retry rev 2 -> Recorded, prefix 2 (Continuous)!
        $rev2Ack = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($rev2['outbox_id'], '2', $rev2['digest'], 'rcpt-rev2'));
        self::assertSame(FeedAckOutcome::Recorded, $rev2Ack->outcome);
        self::assertSame('2', $rev2Ack->position->confirmedThrough);
        self::assertSame(FeedPositionStatus::Continuous, $rev2Ack->position->status);

        // Different digest on already-acked rev 1 -> Conflict (delivery_digest_conflict), original d1 & rcpt-rev1 preserved.
        $badDigest = hash('sha256', 'tampered-digest');
        $digestConflict = $feed->acknowledge($this->scope, $boundaryA, new FeedAcknowledgementRequest($rev1['outbox_id'], '1', $badDigest, 'rcpt-rev1'));
        self::assertSame(FeedAckOutcome::Conflict, $digestConflict->outcome);
        self::assertSame('delivery_digest_conflict', $digestConflict->reason);
        self::assertSame($rev1['digest'], $digestConflict->committedDigest);
        self::assertSame('rcpt-rev1', $digestConflict->committedReceiptRef);
        self::assertSame(FeedPositionStatus::Conflict, $digestConflict->position->status);

        // First-attempt digest mismatch on WINDOW_B quarantines the row with receipt_ref=null and blocks seal.
        $firstMismatch = $feed->acknowledge($this->scope, $boundaryB, new FeedAcknowledgementRequest($winBLine['outbox_id'], '1', $badDigest, 'rcpt-bad'));
        self::assertSame(FeedAckOutcome::Conflict, $firstMismatch->outcome);
        self::assertSame('outbox_digest_mismatch', $firstMismatch->reason);
        self::assertNull($firstMismatch->committedReceiptRef);
        self::assertSame($winBLine['digest'], $firstMismatch->committedDigest);
        self::assertSame(FeedPositionStatus::Conflict, $firstMismatch->position->status);
        $quarantined = $this->db->table('trf_delivery_receipts')->where('outbox_id', $winBLine['outbox_id'])->sole();
        self::assertNull($quarantined->receipt_ref);
        self::assertTrue($quarantined->conflicted);
    }

    private function seedWindow(string $id, string $partition, string $period): void
    {
        $source = $this->worker;
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE,
            'id' => $id,
            'export_partition' => $partition,
            'period_ref' => $period,
            'starts_at' => CatalogStore::timestamp($this->startsAt),
            'ends_at' => CatalogStore::timestamp($this->endsAt),
            'basis_refs' => '[]',
            'required_inputs' => CanonicalJson::encode((object) ["worker/{$period}" => $source]),
            'seller_ref' => $this->seller->key(),
            'environment' => 'production',
            'billium_source_ref' => $this->source->key(),
            'status' => 'open',
            'generation' => 1,
        ]);
        $this->db->table('trf_window_sources')->insert([
            'space_id' => Fixture::SPACE,
            'window_id' => $id,
            'input_partition' => "worker/{$period}/{$id}",
            'source_ref' => $source->key(),
        ]);
    }

    private function attestWindow(string $windowId): void
    {
        $partition = "worker/2026-11/{$windowId}";
        $this->db->table('trf_stream_windows')->where('id', $windowId)->update([
            'required_inputs' => CanonicalJson::encode((object) [$partition => $this->worker]),
        ]);
        $this->db->table('trf_source_attestations')->insert([
            'space_id' => Fixture::SPACE,
            'window_id' => $windowId,
            'input_partition' => $partition,
            'source_ref' => $this->worker->key(),
            'generation' => 1,
            'first_seq' => null,
            'last_seq' => null,
            'count' => '0',
            'digest' => DeliveryDigest::pairs([]),
            'watermark' => CatalogStore::timestamp($this->endsAt),
        ]);
    }

    /** @return array{outbox_id: string, out_seq: numeric-string, digest: string} */
    private function seedOutboxLine(
        string $windowId,
        string $seq,
        string $qty,
        string $fact,
        ?string $lineKey = null,
        string $exportRevision = '1',
    ): array {
        $snapshotId = (string) Str::uuid();
        $revisionId = (string) Str::uuid();
        $outboxId = (string) Str::uuid();
        $meterId = (string) Str::uuid();
        $lineKey ??= hash('sha256', 'line:'.$fact);

        $this->db->table('trf_meters')->insert([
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
            $allocId = (string) Str::uuid();
            $this->db->table('trf_usage_allocations')->insert([
                'space_id' => Fixture::SPACE,
                'id' => $allocId,
                'usage_revision_id' => $revisionId,
                'slice_key' => 'seed',
                'kind' => 'unresolved',
                'quantity' => $qty,
                'reason' => 'seed_for_receipt_test',
            ]);
            $this->db->table('trf_resolutions')->insert([
                'space_id' => Fixture::SPACE,
                'id' => (string) Str::uuid(),
                'allocation_id' => $allocId,
                'usage_revision_id' => $revisionId,
                'resolution_ref' => 'res:'.$fact,
                'source_ref' => $this->worker->key(),
                'quantity' => $qty,
                'disposition' => 'platform_absorbed',
                'reason_ref' => Fixture::ref('reason', 'seed')->key(),
                'evidence_ref' => Fixture::ref('evidence', $fact)->key(),
                'evidence_digest' => hash('sha256', 'res:'.$fact),
                'reviewer_ref' => Fixture::ref('reviewer', 'seed')->key(),
            ]);
        });
        $payload = CanonicalJson::encode((object) [
            'schema' => 'tariffler.billable-line.v1',
            'space' => Fixture::SPACE,
            'window_id' => $windowId,
            'out_seq' => $seq,
            'line_key' => $lineKey,
            'fact_id' => $lineKey,
            'export_revision' => $exportRevision,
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
            'export_revision' => $exportRevision,
            'usage_revision_id' => $revisionId,
            'mapping_ref' => 'M1-v1',
            'quantity' => $qty,
            'payload' => $payload,
            'digest' => $digest,
        ]);

        /** @var numeric-string $seq */
        return ['outbox_id' => $outboxId, 'out_seq' => $seq, 'digest' => $digest];
    }

    public function test_database_delivery_evidence_rejects_outside_tx_and_handles_empty_and_mismatched_scope(): void
    {
        $this->seedWindow(self::WINDOW_A, 'part-a', '2026-11');
        $store = $this->app->make(StreamStore::class);
        $evidence = new DatabaseDeliveryEvidence($store, $this->scope);
        $row = $this->db->table('trf_stream_windows')->where('space_id', Fixture::SPACE)->where('id', self::WINDOW_A)->first();
        self::assertNotNull($row);
        $window = StreamStore::window($row, '0');

        $outsideTxThrown = false;
        try {
            $evidence->acknowledged($window, '0');
        } catch (\LogicException) {
            $outsideTxThrown = true;
        }
        self::assertTrue($outsideTxThrown);

        $this->direct->transaction(function () use ($store, $evidence, $window): void {
            $empty = $evidence->acknowledged($window, '0');
            self::assertSame('0', $empty->count);
            self::assertNotNull($empty->digest);
            self::assertFalse($empty->hasConflicts);

            $beyond = $evidence->acknowledged($window, '1');
            self::assertSame('0', $beyond->count);
            self::assertNull($beyond->digest);
            self::assertTrue($beyond->hasConflicts);

            $otherSeller = new FeedScope(Fixture::SPACE, 'flex-inst-1', Fixture::ref('seller', 'other'), 'production', $this->source);
            $mismatch = (new DatabaseDeliveryEvidence($store, $otherSeller))->acknowledged($window, '0');
            self::assertSame('0', $mismatch->count);
            self::assertNull($mismatch->digest);
            self::assertTrue($mismatch->hasConflicts);
        });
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

    /** @param callable(): mixed $fn */
    private function assertSqlState(string $expected, callable $fn): void
    {
        try {
            $fn();
            self::fail("Expected SQLSTATE {$expected}.");
        } catch (QueryException $error) {
            self::assertSame($expected, $error->errorInfo[0]);
        }
    }
}
