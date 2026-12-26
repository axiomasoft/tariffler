<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Data\Allocation;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\BillingRouteProof;
use Tariffler\Quotas\Data\CapacityHoldReceipt;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedPage;
use Tariffler\Quotas\Data\FeedPosition;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\PreparedCommit;
use Tariffler\Quotas\Data\PreparedReservation;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\ResolutionReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\CalendarCadence;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Enums\GaugeMetric;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\FundingCalendar;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\Storage\LockOrder;

final class QuotasDataAndSupportTest extends TestCase
{
    private const string SPACE = '11111111-1111-4111-8111-111111111111';

    private const string WIN = '22222222-2222-4222-8222-222222222222';

    private const string METER = '33333333-3333-4333-8333-333333333333';

    private const string SNAP = '44444444-4444-4444-8444-444444444444';

    private const string PART = '55555555-5555-4555-8555-555555555555';

    private const string OUTBOX = '66666666-6666-4666-8666-666666666666';

    private const string DIGEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    public function test_usage_fact_source_position_and_gauge_dtos(): void
    {
        $source = new Ref('acme', 'source', 's1');
        $ev = new Ref('acme', 'evidence', 'e1');
        $from = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $until = new DateTimeImmutable('2026-01-01T01:00:00Z');
        $posA = new SourcePosition(strtoupper(self::WIN), 'P-2', '2', self::DIGEST);
        $posB = new SourcePosition(strtoupper(self::SPACE), 'P-1', '1', self::DIGEST);

        $fact = new UsageFact(
            source: $source,
            factId: 'FACT-1',
            attempt: 'ATT-1',
            meter: 'TOKENS',
            unit: 'token',
            quantity: '42',
            from: $from,
            until: $until,
            evidence: $ev,
            breakdown: ['b' => 1],
            workRef: 'WORK-1',
            revision: 2,
            predecessorDigest: self::DIGEST,
            snapshotId: strtoupper(self::SNAP),
            final: true,
            positions: [$posA, $posB],
        );

        self::assertSame('FACT-1', $fact->factId);
        self::assertSame(self::SNAP, $fact->snapshotId);
        self::assertSame([self::SPACE, self::WIN], array_column($fact->positions, 'windowId'));
        $input = $fact->input();
        self::assertSame('2', $input['revision']);
        self::assertCount(2, $input['source_positions']);

        foreach ([
            fn () => new UsageFact($source, '', 'a', 'm', 'u', '1', $from, $until, $ev),
            fn () => new UsageFact($source, 'f', 'a', 'm', 'u', '1', $from, $until, $ev, revision: 2),
            fn () => new UsageFact($source, 'f', 'a', 'm', 'u', '1', $from, $until, $ev, positions: [$posA, $posA]),
            fn () => new SourcePosition(self::WIN, 'p', '0', self::DIGEST),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        $series = new GaugeSeries(new Ref('acme', 'series', 'g1'), strtoupper(self::METER), $source, new Ref('acme', 'basis', 'b1'), GaugeMetric::Peak);
        self::assertSame(self::METER, $series->meterId);

        $sample = new GaugeSample($series->series, 'KEY-1', 1, $from, GaugeSampleState::Active, '1024', self::WIN, 'P-1', '1');
        self::assertSame('KEY-1', $sample->sampleKey);
        self::assertSame('1024', $sample->byteLevel);
        self::assertSame(self::WIN, $sample->position->windowId);

        $this->expectException(InvalidArgumentException::class);
        new GaugeSample($series->series, 'k', 1, $from, GaugeSampleState::Retracted, null, self::WIN, 'p', '1');
    }

    public function test_receipt_allocation_and_prepared_dtos(): void
    {
        $source = new Ref('acme', 'source', 's1');
        $payer = new Ref('acme', 'payer', 'p1');
        $basis = new Ref('acme', 'basis', 'b1');
        $now = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $receipt = new CommandReceipt(
            spaceId: self::SPACE,
            source: $source,
            kind: 'usage.commit',
            operationKey: 'op-1',
            inputDigest: self::DIGEST,
            resultCode: CommandResultCode::Succeeded,
            replayed: false,
            resultRef: self::SNAP,
            resultBody: [
                'digest' => self::DIGEST,
                'fact_id' => 'f1',
                'snapshot_id' => self::SNAP,
                'unresolved_allocation_id' => null,
                'original_basis_ref' => $basis->key(),
                'period_ref' => '2026-01',
                'commercial_mapping' => ['sku' => 'tokens'],
                'included' => '10',
                'billable' => '5',
                'unresolved' => '0',
                'billable_delta' => '5',
                'export_quantity' => '5',
                'new_billable_lines' => 1,
                'payer_ref' => $payer->key(),
                'reason' => null,
                'fact_replay' => true,
            ],
            recordedAt: $now,
        );

        $allocRes = new AllocationResult($receipt);
        self::assertSame(self::SNAP, $allocRes->revisionId);
        self::assertTrue($allocRes->replayed);
        self::assertSame($payer->key(), $allocRes->payer?->key());
        self::assertSame($basis->key(), $allocRes->originalBasis?->key());
        self::assertSame(1, $allocRes->new_billable_lines);
        self::assertSame(['sku' => 'tokens'], $allocRes->commercialMapping);

        $resReceipt = new ResolutionReceipt(new CommandReceipt(
            self::SPACE, $source, 'usage.resolve', 'op-2', self::DIGEST, CommandResultCode::Succeeded, false, 'r1',
            [
                'quantity' => '5',
                'disposition' => ResolutionDisposition::PlatformAbsorbed->value,
                'reason' => 'approved',
                'resolution_replay' => true,
            ],
            $now,
        ));
        self::assertSame(ResolutionDisposition::PlatformAbsorbed, $resReceipt->disposition);
        self::assertTrue($resReceipt->replayed);

        $hold = new CapacityHoldReceipt(new CommandReceipt(
            self::SPACE, $source, 'capacity.hold', 'op-3', self::DIGEST, CommandResultCode::Succeeded, false, 'h1',
            ['version' => '3', 'state' => 'held'],
            $now,
        ));
        self::assertSame('h1', $hold->holdId);
        self::assertSame(3, $hold->version);
        self::assertSame('held', $hold->state);

        $ack = new DeliveryAcknowledgement('12', self::DIGEST, true);
        self::assertSame('12', $ack->count);
        self::assertTrue($ack->hasConflicts);

        $alloc = new Allocation(AllocationKind::Included, '10', strtoupper(self::PART));
        self::assertSame(self::PART, $alloc->reservationPartId);

        $pre = new PreapprovedBasis(strtoupper(self::WIN), '100', true, false, 2);
        self::assertSame(self::WIN, $pre->consentId);
        self::assertSame(2, $pre->knownEpoch);

        $route = new BillingRouteProof('v1', new DateTimeImmutable('2026-12-01T00:00:00Z'), ['tier' => 'a']);
        self::assertSame('v1', $route->version);

        $spaceRef = new Ref('acme', 'space', self::SPACE);
        $actorRef = new Ref('acme', 'actor', 'u1');
        $orgRef = new Ref('acme', 'org', 'o1');
        $evidenceRef = new Ref('acme', 'evidence', 'e1');
        $reasonRef = new Ref('acme', 'reason', 'r1');
        $query = new AccessQuery($spaceRef, $actorRef, $orgRef, 'ai.chat');
        $identity = new CommandIdentity($spaceRef, $source, 'usage.reserve', 'op-4', self::DIGEST);
        $prepRes = new PreparedReservation($identity, $query, self::METER, '50', billingProof: $route);
        self::assertSame(self::METER, $prepRes->meter);
        self::assertSame($route, $prepRes->capability);
        self::assertNull($prepRes->immediateReceipt);

        $fact = new UsageFact($source, 'f1', 'a1', self::METER, 'token', '5', new DateTimeImmutable('2026-01-01T00:00:00Z'), new DateTimeImmutable('2026-01-01T00:01:00Z'), $evidenceRef);
        $prepCommit = new PreparedCommit($identity, $query, 'res-1', $fact, receipt: $receipt);
        self::assertSame('res-1', $prepCommit->reservation);
        self::assertNotNull($prepCommit->immediateResult);

        $resEv = new ResolutionEvidence($query, $evidenceRef, self::DIGEST, $reasonRef);
        self::assertSame(self::DIGEST, $resEv->digest);

        foreach ([
            fn () => new PreapprovedBasis(self::WIN, '10', true, false, 0),
            fn () => new BillingRouteProof('', new DateTimeImmutable('2026-12-01T00:00:00Z'), []),
            fn () => new ResolutionEvidence($query, $evidenceRef, 'bad', $reasonRef),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }

    public function test_feed_dtos_lock_order_funding_calendar_and_grant_schedule(): void
    {
        $seller = new Ref('acme', 'seller', 's1');
        $source = new Ref('acme', 'source', 'billium');
        $scope = new FeedScope(self::SPACE, 'RECIP-1', $seller, 'PROD', $source);
        self::assertSame('RECIP-1', $scope->recipientRef);
        self::assertSame('PROD', $scope->environment);
        $scopeArr = $scope->toArray();
        self::assertSame($scope->digest(), $scopeArr['scope_digest']);

        $window = new BillableWindow(
            spaceId: self::SPACE,
            id: self::WIN,
            exportPartition: 'part-1',
            periodRef: '2026-01',
            startsAt: new DateTimeImmutable('2026-01-01T00:00:00Z'),
            endsAt: new DateTimeImmutable('2026-02-01T00:00:00Z'),
            status: 'open',
            generation: 1,
            outThrough: '2',
            seller: $seller,
            environment: 'PROD',
            billiumSource: $source,
        );
        $boundary = new FeedBoundary($window, $scope->digest(), '2', 1, 'open');
        $boundary->assertScope($scope);
        self::assertSame('2', $boundary->toArray()['out_through']);

        $line1 = new BillableLine(
            spaceId: self::SPACE,
            outboxId: self::OUTBOX,
            windowId: self::WIN,
            outSeq: '1',
            lineKey: 'line-1',
            source: $source,
            factId: 'fact-1',
            exportRevision: '1',
            mappingRef: 'map-1',
            quantity: '5',
            payload: '{}',
            digest: self::DIGEST,
        );
        $page = new FeedPage($boundary, '0', [$line1], '1', false, '2');
        self::assertTrue($page->hasPhysicalGap());
        self::assertSame('2', $page->toArray()['gap_at_seq']);

        $pos = new FeedPosition($boundary, '1', FeedPositionStatus::MissingReceipt, '2', reason: 'awaiting_receipt');
        self::assertTrue($pos->blocksSeal);
        self::assertSame('missing_receipt', $pos->toArray()['status']);

        $ackReq = new FeedAcknowledgementRequest(self::OUTBOX, '1', self::DIGEST, 'RCPT-1');
        self::assertSame('RCPT-1', $ackReq->toArray()['receipt_ref']);

        $otherScope = new FeedScope(self::SPACE, 'other', $seller, 'PROD', $source);
        try {
            $boundary->assertScope($otherScope);
            self::fail('Expected FeedAccessDenied.');
        } catch (FeedAccessDenied) {
            $this->addToAssertionCount(1);
        }

        foreach ([
            fn () => new FeedScope(self::SPACE, '', $seller, 'prod', $source),
            fn () => new FeedAcknowledgementRequest(self::OUTBOX, '0', self::DIGEST, 'r'),
            fn () => new FeedAcknowledgementRequest(self::OUTBOX, '1', 'bad', 'r'),
            fn () => new FeedAcknowledgementRequest(self::OUTBOX, '1', self::DIGEST, ''),
            fn () => new FeedBoundary($window, 'bad', '0', 0, 'open'),
            fn () => new FeedBoundary($window, $scope->digest(), '0', -1, 'open'),
            fn () => new FeedBoundary($window, $scope->digest(), '0', 0, 'closed'),
            fn () => new FeedBoundary($window, $scope->digest(), '0', 0, 'open', 'v0'),
            fn () => new FeedPage($boundary, '3', [], '3', false),
            fn () => new FeedPage($boundary, '0', [$line1], '1', true, '2'),
            fn () => new FeedPosition($boundary, '1', FeedPositionStatus::Continuous),
            fn () => new FeedPosition($boundary, '2', FeedPositionStatus::Continuous, blocksSeal: true),
            fn () => new FeedPosition($boundary, '1', FeedPositionStatus::Conflict, '2', blocksSeal: false),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }

        self::assertSame(
            [self::SPACE, self::WIN],
            LockOrder::sortIds([strtoupper(self::WIN), '', self::SPACE, strtoupper(self::SPACE)]),
        );

        $weekly = new FundingCalendar(new Ref('acme', 'cal', 'w'), 'v1', 'UTC', cadence: CalendarCadence::Weekly, weekStart: 1);
        self::assertSame(1, $weekly->rules()['week_start'] ?? null);
        $pWeekly = $weekly->period(new DateTimeImmutable('2026-01-07T00:00:00Z'));
        self::assertStringEndsWith('-D1', $pWeekly['key']);

        $quarterly = new FundingCalendar(new Ref('acme', 'cal', 'q'), 'v1', 'UTC', cadence: CalendarCadence::Quarterly, anchorMonth: 2);
        self::assertStringEndsWith('-3m', $quarterly->period(new DateTimeImmutable('2026-01-15T00:00:00Z'))['key']);

        $academic = new FundingCalendar(new Ref('acme', 'cal', 'ay'), 'v1', 'UTC', cadence: CalendarCadence::AcademicYear);
        self::assertSame(9, $academic->rules()['anchor_month'] ?? null);
        self::assertSame('AY2025-2026', $academic->period(new DateTimeImmutable('2026-03-01T00:00:00Z'))['key']);

        $legacyAnnual = new FundingCalendar(new Ref('acme', 'cal', 'la'), 'v1', 'UTC', cadence: CalendarCadence::Annual, legacyAnnualKey: true);
        self::assertSame('2026', $legacyAnnual->period(new DateTimeImmutable('2026-05-01T00:00:00Z'))['key']);
        self::assertArrayNotHasKey('annual_key_version', $legacyAnnual->rules());

        $this->expectException(InvalidArgumentException::class);
        GrantSchedule::occurrences(
            new Ref('acme', 'sch', 's1'),
            new DateTimeImmutable('2026-02-01T00:00:00Z'),
            new DateTimeImmutable('2026-01-01T00:00:00Z'),
            $weekly,
        );
    }
}
