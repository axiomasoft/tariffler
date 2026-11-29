<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Delivery;

use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Support\Facades\DB;
use RuntimeException;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\ReserveUsage;

trait DeliveryCases
{
    private const string OLD_WINDOW = '00000000-0000-4000-8000-000000000001';

    private const string EMPTY_WINDOW = '00000000-0000-4000-8000-0000000000a2';

    public function test_delivery_s12_repairs_the_input_resumes_the_cursor_and_reseals_the_old_window(): void
    {
        $this->seedFunding('300', '1000', deliveryWindow: self::OLD_WINDOW);
        $source = Fixture::ref('source', 'worker');
        $inputs = $this->app->make(RecordSourceInput::class);
        $watermark = $this->start->modify('+3 days');
        $emptySource = Fixture::ref('source', 'secondary');
        $emptyRegistration = [
            Fixture::SPACE, strtoupper(self::EMPTY_WINDOW), 'empty', 'empty-period', $watermark, $watermark->modify('+1 day'),
            [Fixture::ref('basis', 'M1')], ['worker/empty' => $source, 'secondary/empty' => $emptySource],
        ];
        $inputs->registerWindow(...$emptyRegistration);
        $inputs->registerWindow(...$emptyRegistration);
        $feed = $this->app->make(BillableFeed::class);
        $acks = new FixtureAcknowledgements;
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class);
        $refusals = [];
        $one = $this->sourcePosition('1', 'covered');
        $two = $this->sourcePosition('2', 'confirmed-no-effect');
        $three = $this->sourcePosition('3', 'paid');
        $four = $this->sourcePosition('4', 'corrected');
        $pairs = [[$one->sequence, $one->digest], [$two->sequence, $two->digest], [$three->sequence, $three->digest]];
        $repair = Fixture::ref('repair', 'replay-position-2');
        self::assertTrue($inputs->attest(Fixture::SPACE, self::OLD_WINDOW, 'worker/period', $source, 1, '1', '3', '3',
            DeliveryDigest::pairs($pairs), $watermark, $repair));

        $covered = $this->revisionReserve('A', 'covered-work', '800');
        $paid = $this->revisionReserve('B', 'paid-work', '500', ['200', '300']);
        $this->forceDeadline($covered->reservationId);
        [$pending] = ($this->app->make(SweepReservations::class))();
        self::assertSame(ReservationState::PendingReconciliation, $pending->state);
        $refused = $seal->seal(Fixture::SPACE, self::OLD_WINDOW);
        self::assertNull($refused->manifest);
        self::assertSame('open_window_work', $refused->reason);
        $refusals['unknown_work'] = $refused->reason;

        $at = CommandJournal::now($this->db);
        $unpositioned = $this->revisionFact($at, 'covered-fact', '800', 'covered-work', $covered);
        self::assertSame('source_position_required', $this->revisionSettle('A', $covered, $unpositioned, 'position-required')->reason);
        $coveredFact = $this->revisionFact($at, 'covered-fact', '800', 'covered-work', $covered, positions: [$one]);
        $this->assertSplit(['800', '0', '0'], $this->revisionSettle('A', $covered, $coveredFact, 'settle-covered'));
        self::assertSame(1, $this->db->table('trf_source_inputs')->count());
        [$old] = $feed->listWindows(Fixture::SPACE, limit: 1);
        self::assertSame(self::OLD_WINDOW, $old->id);
        self::assertSame([], $feed->readAfter($old));

        $paidFact = $this->revisionFact($at, 'paid-fact', '500', 'paid-work', $paid, positions: [$three]);
        $failCommit = true;
        $this->direct->listen(static function (QueryExecuted $query) use (&$failCommit): void {
            if ($failCommit && str_starts_with($query->sql, 'update "'.Fixture::PREFIX.'trf_outbox_sequences"')) {
                $failCommit = false;
                throw new RuntimeException('interrupted after outbox allocation');
            }
        });
        try {
            $this->revisionSettle('B', $paid, $paidFact, 'settle-paid');
            self::fail('Expected the write to roll back.');
        } catch (RuntimeException $interrupted) {
            self::assertSame('interrupted after outbox allocation', $interrupted->getMessage());
        }
        self::assertSame([], $feed->readAfter($old));
        self::assertSame(1, $this->db->table('trf_source_inputs')->count());
        self::assertSame(0, $this->db->table('trf_outbox_sequences')->count());

        $committed = $this->revisionSettle('B', $paid, $paidFact, 'settle-paid');
        $recovered = $this->revisionSettle('B', $paid, $paidFact, 'settle-paid');
        self::assertTrue($recovered->replayed);
        self::assertSame($committed->revisionId, $recovered->revisionId);
        self::assertSame($committed->command->resultBody, $recovered->command->resultBody);
        $different = $this->revisionFact($at, 'paid-fact', '499', 'paid-work', $paid, positions: [$three]);
        $conflict = $this->revisionSettle('B', $paid, $different, 'settle-paid');
        self::assertSame(CommandResultCode::IdempotencyConflict, $conflict->command->resultCode);

        [$line] = $feed->readAfter($old);
        self::assertSame(['1', '1', '300'], [$line->outSeq, $line->exportRevision, $line->quantity]);
        self::assertSame($line->lineKey, $line->factId);
        self::assertSame(Fixture::ref('mapping', 'M1-v1')->key(), $line->mappingRef);
        self::assertSame($line->digest, hash('sha256', $line->payload));
        self::assertEquals($line, $feed->readLine(['spaceId' => Fixture::SPACE, 'outboxId' => $line->outboxId]));
        self::assertNull($feed->readLine(['spaceId' => self::EMPTY_WINDOW, 'outboxId' => $line->outboxId]));
        $acks->positions = [[$line->outSeq, $line->digest]];
        $refused = $seal->seal(Fixture::SPACE, self::OLD_WINDOW);
        self::assertNull($refused->manifest);
        self::assertSame('source_input_gap', $refused->reason);
        self::assertSame('worker/period', $refused->partition);
        $refusals['missing_input'] = $refused->reason;

        self::assertTrue($inputs->recordNoUsage(Fixture::SPACE, $source, $two, 'provider-no-effect'));
        self::assertFalse($inputs->recordNoUsage(Fixture::SPACE, $source, $two, 'provider-no-effect'));
        try {
            $inputs->recordNoUsage(Fixture::SPACE, $source, $this->sourcePosition('2', 'other-payload'), 'provider-no-effect');
            self::fail('The same source sequence with a different digest must conflict.');
        } catch (CatalogRejection $rejection) {
            self::assertSame('source_position_conflict', $rejection->getMessage());
        }
        $acks->positions = [];
        $refused = $seal->seal(Fixture::SPACE, self::OLD_WINDOW);
        self::assertNull($refused->manifest);
        self::assertSame('delivery_ack_missing', $refused->reason);
        $refusals['missing_ack'] = $refused->reason;
        $acks->positions = [['1', str_repeat('0', 64)]];
        self::assertSame('delivery_ack_digest_mismatch', $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->reason);
        $acks->positions = [['1', $line->digest]];
        $first = $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->manifest;
        self::assertNotNull($first);
        self::assertSame([1, null, '1'], [$first->generation, $first->priorDigest, $first->outThrough]);
        self::assertSame($first->digest, $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->manifest?->digest);
        $firstBody = json_decode($first->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame('3', $firstBody['inputs'][0]['count']);
        self::assertSame('3', $firstBody['input_count']);
        self::assertSame('replay-position-2', $firstBody['inputs'][0]['repair_ref']['external_id']);

        [$empty] = $feed->listWindows(Fixture::SPACE, $old->id, limit: 1);
        self::assertSame(self::EMPTY_WINDOW, $empty->id);
        self::assertSame([], $feed->readAfter($empty));
        self::assertSame('source_attestation_missing', $seal->seal(Fixture::SPACE, $empty->id)->reason);
        try {
            $inputs->attest(Fixture::SPACE, $empty->id, 'worker/empty', $source, 1, null, null, '0',
                DeliveryDigest::pairs([]), $empty->endsAt->modify('-1 second'));
            self::fail('The source watermark must cover the window.');
        } catch (CatalogRejection $rejection) {
            self::assertSame('input_watermark_incomplete', $rejection->getMessage());
        }
        self::assertTrue($inputs->attest(Fixture::SPACE, $empty->id, 'worker/empty', $source, 1, null, null, '0',
            DeliveryDigest::pairs([]), $empty->endsAt));
        self::assertSame('secondary/empty', $seal->seal(Fixture::SPACE, $empty->id)->partition);
        self::assertTrue($inputs->attest(Fixture::SPACE, $empty->id, 'secondary/empty', $emptySource, 1, null, null, '0',
            DeliveryDigest::pairs([]), $empty->endsAt));
        $emptyManifest = $seal->seal(Fixture::SPACE, $empty->id)->manifest;
        self::assertNotNull($emptyManifest);
        self::assertTrue($emptyManifest->zeroBillable);
        self::assertSame(['0', '0'], [$emptyManifest->billsCount, $emptyManifest->outThrough]);
        self::assertSame([], $feed->listWindows(Fixture::SPACE, $empty->id));

        $cursor = tmpfile();
        self::assertIsResource($cursor);
        fwrite($cursor, json_encode(['window' => $old->id, 'position' => $line->outSeq], JSON_THROW_ON_ERROR));
        $replacement = $this->revisionFact($at, 'paid-fact', '150', 'paid-work', $paid, 2, $committed->digest, positions: [$four]);
        $corrected = $this->revisionCorrect('B', $replacement, 'correct-paid');
        $this->assertSplit(['150', '0', '0'], $corrected);
        self::assertTrue($this->revisionCorrect('B', $replacement, 'repeat-correction')->replayed);
        self::assertSame([], $feed->listWindows(Fixture::SPACE, $empty->id));
        unset($feed);
        $this->app->forgetInstance(BillableFeed::class);
        DB::purge('pgsql::direct');
        $feed = $this->app->make(BillableFeed::class);
        rewind($cursor);
        $saved = json_decode(stream_get_contents($cursor), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        fclose($cursor);
        [$reopened] = $feed->listWindows(Fixture::SPACE, limit: 1);
        self::assertSame([$saved['window'], 'open', 1, '2'], [$reopened->id, $reopened->status, $reopened->generation, $reopened->outThrough]);
        [$zero] = $feed->readAfter($reopened, $saved['position'], limit: 1);
        self::assertSame(['2', $line->factId, '2', '0', $line->mappingRef], [$zero->outSeq, $zero->factId, $zero->exportRevision, $zero->quantity, $zero->mappingRef]);
        self::assertSame([], $feed->readAfter($reopened, $zero->outSeq));
        self::assertSame('source_attestation_missing', $seal->seal(Fixture::SPACE, $reopened->id)->reason);
        $reserve = $this->app->make(ReserveUsage::class);
        $query = Fixture::query('A');
        $identity = $this->fixture->identity($query, ReserveUsage::ACTION, 'new-reserve', ReserveUsage::input($query, $this->meter, '1'));
        self::assertSame('stream_window_sealed', $reserve->reserve($identity, $query, $this->meter, '1')->reason);
        $pairs[] = [$four->sequence, $four->digest];
        self::assertTrue($inputs->attest(Fixture::SPACE, $reopened->id, 'worker/period', $source, 2, '1', '4', '4',
            DeliveryDigest::pairs($pairs), $watermark));
        $refused = $seal->seal(Fixture::SPACE, $reopened->id);
        self::assertSame('delivery_ack_missing', $refused->reason);
        $refusals['missing_replacement_ack'] = $refused->reason;
        $acks->positions[] = [$zero->outSeq, $zero->digest];
        $primary = CentralConnection::database(direct: true);
        $primary->enableQueryLog();
        $second = $seal->seal(Fixture::SPACE, $reopened->id)->manifest;
        $locks = array_filter(array_column($primary->getQueryLog(), 'query'), static fn (string $sql): bool => str_contains($sql, 'for no key update'));
        $primary->disableQueryLog();
        $this->assertOrder(array_values($locks), ['trf_stream_windows', 'trf_outbox_sequences']);
        self::assertNotNull($second);
        self::assertSame([2, $first->digest, '2'], [$second->generation, $second->priorDigest, $second->outThrough]);
        self::assertEquals($first, $feed->manifest($reopened, 1));
        self::assertEquals($second, $feed->manifest($reopened, 2));
        self::assertEquals($emptyManifest, $feed->manifest($empty, 1));
        $this->assertUsageSqlState('55000', fn () => $this->db->table('trf_window_manifests')->where('window_id', $empty->id)->update(['zero_billable' => false]));

        $evidence = getenv('TARIFFLER_E34_EVIDENCE');
        if ($evidence !== false) {
            $manifestEvidence = static fn (WindowManifest $manifest): array => [
                'digest' => $manifest->digest,
                'payload' => json_decode($manifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING),
            ];
            self::assertNotFalse(file_put_contents($evidence, json_encode([
                'scenario' => 'S12', 'refusals' => $refusals,
                'empty_manifest' => $manifestEvidence($emptyManifest),
                'old_window_generations' => array_map($manifestEvidence, [$first, $second]),
                'cursor_restored' => $saved, 'next_position' => $zero->outSeq,
                'receipt_recovery' => [
                    'revision_id' => $recovered->revisionId, 'replayed' => $recovered->replayed,
                    'different_payload' => $conflict->command->resultCode->value,
                ],
                'outbox_revisions' => [
                    ['fact_id' => $line->factId, 'position' => $line->outSeq, 'revision' => $line->exportRevision, 'quantity' => $line->quantity, 'digest' => $line->digest],
                    ['fact_id' => $zero->factId, 'position' => $zero->outSeq, 'revision' => $zero->exportRevision, 'quantity' => $zero->quantity, 'digest' => $zero->digest],
                ],
            ], JSON_THROW_ON_ERROR | JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES)."\n"));
        }
    }

    public function test_delivery_waits_for_resolution_and_dirty_window_recomputation(): void
    {
        $this->seedFunding('300', '200', deliveryWindow: self::OLD_WINDOW);
        $source = Fixture::ref('source', 'worker');
        $hold = $this->revisionReserve('A', 'unresolved-work', '500', ['200', '300']);
        $position = $this->sourcePosition('9007199254740993', 'paid-plus-unresolved');
        $fact = $this->revisionFact(CommandJournal::now($this->db), 'unresolved-fact', '540', 'unresolved-work', $hold, positions: [$position]);
        $result = $this->revisionSettle('A', $hold, $fact, 'settle-unresolved');
        $this->assertSplit(['200', '300', '40'], $result);
        $inputs = $this->app->make(RecordSourceInput::class);
        $inputs->attest(Fixture::SPACE, self::OLD_WINDOW, 'worker/period', $source, 1, $position->sequence, $position->sequence, '1',
            DeliveryDigest::pairs([[$position->sequence, $position->digest]]), $this->start->modify('+3 days'));
        $feed = $this->app->make(BillableFeed::class);
        [$window] = $feed->listWindows(Fixture::SPACE);
        [$line] = $feed->readAfter($window);
        $acks = new FixtureAcknowledgements;
        $acks->positions = [[$line->outSeq, $line->digest]];
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class);
        self::assertSame('unresolved_allocation', $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->reason);
        $evidence = new ResolutionEvidence(Fixture::query('A'), Fixture::ref('evidence', 'verified-40'), hash('sha256', 'resolution'),
            Fixture::ref('reason', 'absorbed'));
        self::assertSame('40', $this->revisionResolve('absorb-unresolved', $result->unresolvedAllocationId, $result->digest, $evidence)->quantity);
        $this->db->table('trf_stream_windows')->where('id', self::OLD_WINDOW)->update(['dirty' => true]);
        self::assertSame('window_dirty', $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->reason);
        $this->db->table('trf_stream_windows')->where('id', self::OLD_WINDOW)->update(['dirty' => false]);
        $manifest = $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->manifest;
        self::assertNotNull($manifest);
        self::assertStringContainsString('"first_seq":"9007199254740993"', $manifest->payload);
    }

    public function test_delivery_extends_pending_attestation_after_an_interval_correction_while_waiting_for_ack(): void
    {
        $this->seedFunding('300', '200', deliveryWindow: self::OLD_WINDOW);
        $source = Fixture::ref('source', 'worker');
        $hold = $this->revisionReserve('A', 'paid-work', '500', ['200', '300']);
        $at = CommandJournal::now($this->db);
        $one = $this->sourcePosition('1', 'paid');
        $fact = $this->revisionFact($at, 'paid-fact', '500', 'paid-work', $hold, positions: [$one]);
        $original = $this->revisionSettle('A', $hold, $fact, 'settle-paid');
        $this->assertSplit(['200', '300', '0'], $original);

        $inputs = $this->app->make(RecordSourceInput::class);
        $watermark = $this->start->modify('+3 days');
        $pairs = [[$one->sequence, $one->digest]];
        self::assertTrue($inputs->attest(Fixture::SPACE, self::OLD_WINDOW, $one->partition, $source, 1, '1', '1', '1',
            DeliveryDigest::pairs($pairs), $watermark));
        $acks = new FixtureAcknowledgements;
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class);
        self::assertSame('delivery_ack_missing', $seal->seal(Fixture::SPACE, self::OLD_WINDOW)->reason);

        $two = $this->sourcePosition('2', 'corrected-interval');
        $correctedAt = $at->modify('+2 seconds');
        $corrected = $this->revisionFact($correctedAt, 'paid-fact', '500', 'paid-work', $hold, 2, $original->digest, positions: [$two]);
        $this->assertSplit(['200', '300', '0'], $this->revisionCorrect('A', $corrected, 'correct-interval'));
        $feed = $this->app->make(BillableFeed::class);
        [$window] = $feed->listWindows(Fixture::SPACE);
        [$line] = $feed->readAfter($window, limit: 1);
        $replacement = $feed->readAfter($window, $line->outSeq);
        self::assertCount(1, $replacement);
        [$replacement] = $replacement;
        self::assertSame([$line->factId, '2', '2', '300'], [$replacement->factId, $replacement->outSeq, $replacement->exportRevision, $replacement->quantity]);
        $body = json_decode($replacement->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        self::assertSame(CatalogStore::timestamp($correctedAt), $body['from']);
        self::assertSame(CatalogStore::timestamp($corrected->until), $body['until']);

        $acks->positions = [[$line->outSeq, $line->digest], [$replacement->outSeq, $replacement->digest]];
        self::assertSame('source_input_gap', $seal->seal(Fixture::SPACE, $window->id)->reason);
        $pairs[] = [$two->sequence, $two->digest];
        $extension = [Fixture::SPACE, $window->id, $one->partition, $source, 1, '1', '2', '2', DeliveryDigest::pairs($pairs), $watermark];
        self::assertTrue($inputs->attest(...$extension));
        self::assertFalse($inputs->attest(...$extension));
        $manifest = $seal->seal(Fixture::SPACE, $window->id)->manifest;
        self::assertNotNull($manifest);
        self::assertSame([1, '2'], [$manifest->generation, $manifest->outThrough]);
        self::assertStringContainsString('"input_count":"2"', $manifest->payload);
        self::assertFalse($inputs->attest(...$extension));
        $this->assertUsageSqlState('55000', fn () => $this->db->table('trf_source_attestations')->where('window_id', $window->id)
            ->update(['last_seq' => '3', 'count' => '3']));
    }

    public function test_delivery_next_attestation_reopens_a_legacy_empty_window_before_its_input_arrives(): void
    {
        $this->seedFunding('300', '200');
        $end = $this->start->modify('+1 day');
        $this->db->table('trf_stream_windows')->insert([
            'space_id' => Fixture::SPACE, 'id' => self::EMPTY_WINDOW, 'export_partition' => 'legacy', 'period_ref' => 'empty-period',
            'starts_at' => CatalogStore::timestamp($this->start), 'ends_at' => CatalogStore::timestamp($end), 'basis_refs' => '[]',
        ]);
        $source = Fixture::ref('source', 'worker');
        $seal = $this->app->make(SealWindow::class);
        self::assertSame('required_inputs_unregistered', $seal->seal(Fixture::SPACE, self::EMPTY_WINDOW)->reason);
        $inputs = $this->app->make(RecordSourceInput::class);
        $registration = [Fixture::SPACE, self::EMPTY_WINDOW, 'legacy', 'empty-period', $this->start, $end, [], ['legacy/input' => $source]];
        $inputs->registerWindow(...$registration);
        $inputs->registerWindow(...$registration);
        self::assertTrue($inputs->attest(Fixture::SPACE, self::EMPTY_WINDOW, 'legacy/input', $source, 1, null, null, '0',
            DeliveryDigest::pairs([]), $end));
        $first = $seal->seal(Fixture::SPACE, self::EMPTY_WINDOW)->manifest;
        self::assertNotNull($first);
        self::assertTrue($first->zeroBillable);

        $position = new SourcePosition(self::EMPTY_WINDOW, 'legacy/input', '1', hash('sha256', 'late-no-usage'));
        self::assertTrue($inputs->attest(Fixture::SPACE, self::EMPTY_WINDOW, $position->partition, $source, 2, '1', '1', '1',
            DeliveryDigest::pairs([[$position->sequence, $position->digest]]), $end));
        $feed = $this->app->make(BillableFeed::class);
        $windows = array_column($feed->listWindows(Fixture::SPACE), null, 'id');
        self::assertSame(['open', 1], [$windows[self::EMPTY_WINDOW]->status, $windows[self::EMPTY_WINDOW]->generation]);
        $refused = $seal->seal(Fixture::SPACE, self::EMPTY_WINDOW);
        self::assertNull($refused->manifest);
        self::assertSame('source_input_gap', $refused->reason);
        self::assertTrue($inputs->recordNoUsage(Fixture::SPACE, $source, $position, 'provider-no-effect'));
        $second = $seal->seal(Fixture::SPACE, self::EMPTY_WINDOW)->manifest;
        self::assertNotNull($second);
        self::assertSame([2, $first->digest, true], [$second->generation, $second->priorDigest, $second->zeroBillable]);
    }

    public function test_delivery_export_partition_keeps_its_billium_source_across_periods(): void
    {
        $this->seedFunding('300', '200', deliveryWindow: self::OLD_WINDOW);
        $inputs = $this->app->make(RecordSourceInput::class);
        $args = [Fixture::SPACE, self::EMPTY_WINDOW, 'M1', 'next-period', $this->start->modify('+3 days'), $this->start->modify('+4 days'),
            [], ['worker/next-period' => Fixture::ref('source', 'worker')]];
        $inputs->registerWindow(...$args, billiumSource: Fixture::ref('source', 'billium'));

        $args[1] = '00000000-0000-4000-8000-0000000000a3';
        $args[3] = 'conflicting-period';
        $args[7] = ['worker/conflicting-period' => Fixture::ref('source', 'worker')];
        try {
            $inputs->registerWindow(...$args, billiumSource: Fixture::ref('source', 'other-billium'));
            self::fail('The same export partition needs the same Billium source across periods.');
        } catch (CatalogRejection $rejection) {
            self::assertSame('export_partition_source_conflict', $rejection->getMessage());
        }
        $feed = $this->app->make(BillableFeed::class);
        $windows = $feed->listWindows(Fixture::SPACE);
        self::assertSame([self::OLD_WINDOW, self::EMPTY_WINDOW], array_column($windows, 'id'));
        self::assertEquals([Fixture::ref('source', 'billium'), Fixture::ref('source', 'billium')], array_column($windows, 'billiumSource'));
    }

    private function sourcePosition(string $sequence, string $payload): SourcePosition
    {
        return new SourcePosition(self::OLD_WINDOW, 'worker/period', $sequence, hash('sha256', $payload));
    }
}

final class FixtureAcknowledgements implements DeliveryEvidence
{
    /** @var list<array{string, string}> */
    public array $positions = [];

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        return new DeliveryAcknowledgement((string) count($this->positions), DeliveryDigest::pairs($this->positions));
    }
}
