<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use ReflectionMethod;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\FeedAccessDenied;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedAcknowledgementResult;
use Tariffler\Quotas\Data\FeedBoundary;
use Tariffler\Quotas\Data\FeedPage;
use Tariffler\Quotas\Data\FeedPosition;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Enums\FeedPositionStatus;

final class BillableFeedV2ContractTest extends TestCase
{
    private const string FIXTURE_PATH = __DIR__.'/../Delivery/q10a-z7-contract.json';

    public function test_legacy_billable_feed_v1_surface_is_preserved_unchanged(): void
    {
        $v1 = new ReflectionClass(BillableFeed::class);
        $methods = array_map(static fn (ReflectionMethod $method): string => $method->getName(), $v1->getMethods());
        sort($methods);
        self::assertSame(['listWindows', 'manifest', 'readAfter', 'readLine'], $methods);

        $v2 = new ReflectionClass(BillableFeedV2::class);
        $v2Methods = array_map(static fn (ReflectionMethod $method): string => $method->getName(), $v2->getMethods());
        sort($v2Methods);
        self::assertSame(['acknowledge', 'manifest', 'openWindow', 'position', 'readPage'], $v2Methods);
        self::assertSame('tariffler.billable-feed.v2', BillableFeedV2::SCHEMA);
        self::assertSame(100, BillableFeedV2::MAX_PAGE_LIMIT);
    }

    public function test_scope_digest_isolates_recipients_spaces_sellers_environments_and_sources(): void
    {
        $space = '00000000-0000-4000-8000-000000000010';
        $seller = new Ref('test', 'seller', 'acme');
        $source = new Ref('test', 'source', 'billium-usage');
        $base = new FeedScope($space, 'inst-1', $seller, 'production', $source);

        self::assertSame($base->digest(), (new FeedScope($space, 'inst-1', $seller, 'production', $source))->digest());
        self::assertNotSame($base->digest(), (new FeedScope($space, 'inst-2', $seller, 'production', $source))->digest());
        self::assertNotSame($base->digest(), (new FeedScope('00000000-0000-4000-8000-000000000011', 'inst-1', $seller, 'production', $source))->digest());
        self::assertNotSame($base->digest(), (new FeedScope($space, 'inst-1', new Ref('test', 'seller', 'other'), 'production', $source))->digest());
        self::assertNotSame($base->digest(), (new FeedScope($space, 'inst-1', $seller, 'staging', $source))->digest());
        self::assertNotSame($base->digest(), (new FeedScope($space, 'inst-1', $seller, 'production', new Ref('test', 'source', 'other')))->digest());

        $matchingWindow = $this->window($space, '00000000-0000-4000-8000-000000000001', '3', $seller, 'production', $source);
        self::assertTrue($base->matchesWindow($matchingWindow));

        $missingSellerWindow = $this->window($space, '00000000-0000-4000-8000-000000000001', '3', null, 'production', $source);
        self::assertFalse($base->matchesWindow($missingSellerWindow));

        $this->expectException(FeedAccessDenied::class);
        $this->expectExceptionMessage('window_out_of_scope');
        $base->assertMatchesWindow($missingSellerWindow);
    }

    public function test_boundary_rejects_foreign_scope_and_invalid_version_or_status(): void
    {
        $space = '00000000-0000-4000-8000-000000000010';
        $seller = new Ref('test', 'seller', 'acme');
        $source = new Ref('test', 'source', 'billium-usage');
        $scope = new FeedScope($space, 'inst-1', $seller, 'production', $source);
        $foreign = new FeedScope($space, 'inst-2', $seller, 'production', $source);
        $window = $this->window($space, '00000000-0000-4000-8000-000000000001', '3', $seller, 'production', $source);

        $boundary = new FeedBoundary($window, $scope->digest(), '3', 0, 'open');
        $boundary->assertScope($scope);

        try {
            $boundary->assertScope($foreign);
            self::fail('Expected FeedAccessDenied for foreign scope.');
        } catch (FeedAccessDenied $denied) {
            self::assertSame('scope_mismatch', $denied->reason);
        }

        try {
            new FeedBoundary($window, $scope->digest(), '3', 0, 'open', 'tariffler.billable-feed.v99');
            self::fail('Expected rejection for unsupported contract version.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        try {
            new FeedBoundary($window, $scope->digest(), '3', 0, 'draft');
            self::fail('Expected rejection for invalid window status.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }

    public function test_position_and_page_enforce_z7_invariants(): void
    {
        $fixture = $this->loadFixture();
        self::assertSame(BillableFeedV2::SCHEMA, $fixture['contract_version']);
        self::assertSame('BillableFeed@1.0', $fixture['backward_compatible_with']);
        self::assertSame(BillableFeedV2::MAX_PAGE_LIMIT, $fixture['max_page_limit']);

        $space = $fixture['scope']['space_id'];
        $seller = Ref::fromKey($fixture['scope']['seller_ref']);
        $source = Ref::fromKey($fixture['scope']['billium_source_ref']);
        self::assertNotNull($seller);
        self::assertNotNull($source);
        $scope = new FeedScope($space, $fixture['scope']['recipient_ref'], $seller, $fixture['scope']['environment'], $source);
        self::assertSame($fixture['scope']['scope_digest'], $scope->digest());

        $lines = [];
        foreach ($fixture['lines'] as $row) {
            self::assertSame($row['digest'], hash('sha256', $row['payload']));
            $lineSource = Ref::fromKey($row['source_ref']);
            self::assertNotNull($lineSource);
            $lines[$row['out_seq']] = new BillableLine(
                $space,
                $row['outbox_id'],
                $fixture['cases']['full_page_then_next']['boundary']['window_id'],
                $row['out_seq'],
                $row['line_key'],
                $lineSource,
                $row['fact_id'],
                $row['export_revision'],
                $row['mapping_ref'],
                $row['quantity'],
                $row['payload'],
                $row['digest'],
            );
        }

        // Empty window starts at 0 and does not block sealing.
        $emptyCase = $fixture['cases']['empty_window'];
        $emptyWin = $this->window($space, $emptyCase['boundary']['window_id'], '0', $seller, $scope->environment, $source);
        $emptyBoundary = new FeedBoundary($emptyWin, $scope->digest(), '0', 0, 'open');
        self::assertSame($emptyCase['boundary'], $emptyBoundary->toArray());
        $emptyPos = new FeedPosition($emptyBoundary, '0', FeedPositionStatus::Continuous);
        self::assertSame($emptyCase['position'], $emptyPos->toArray());
        $emptyPage = new FeedPage($emptyBoundary, '0', [], '0', false);
        self::assertSame($emptyCase['page'], $emptyPage->toArray());
        self::assertFalse($emptyPage->hasPhysicalGap());

        // Full page (limit=2) then remaining line (3).
        $pageCase = $fixture['cases']['full_page_then_next'];
        $win3 = $this->window($space, $pageCase['boundary']['window_id'], '3', $seller, $scope->environment, $source);
        $boundary3 = new FeedBoundary($win3, $scope->digest(), '3', 0, 'open');
        $page1 = new FeedPage($boundary3, '0', [$lines['1'], $lines['2']], '2', true);
        $page2 = new FeedPage($boundary3, '2', [$lines['3']], '3', false);
        self::assertSame($pageCase['page_1'], $page1->toArray());
        self::assertSame($pageCase['page_2'], $page2->toArray());

        // Z7: missing receipt 2 (acks 1 & 3), concurrent row 4 invisible on boundary 3.
        $missingCase = $fixture['cases']['z7_missing_receipt_with_concurrent_row_4'];
        $posBefore = new FeedPosition($boundary3, '1', FeedPositionStatus::MissingReceipt, '2', true, 'delivery_ack_missing');
        $posAfter = new FeedPosition($boundary3, '3', FeedPositionStatus::Continuous);
        $pageOn3 = new FeedPage($boundary3, '0', [$lines['1'], $lines['2'], $lines['3']], '3', false);
        $win4 = $this->window($space, $missingCase['next_pass_boundary']['window_id'], '4', $seller, $scope->environment, $source);
        $boundary4 = new FeedBoundary($win4, $scope->digest(), '4', 0, 'open');
        $nextPassPage = new FeedPage($boundary4, '3', [$lines['4']], '4', false);
        self::assertSame($missingCase['position_before_ack_2'], $posBefore->toArray());
        self::assertSame($missingCase['page_on_boundary_3'], $pageOn3->toArray());
        self::assertSame($missingCase['position_after_ack_2'], $posAfter->toArray());
        self::assertSame($missingCase['next_pass_page'], $nextPassPage->toArray());

        // Z7: physical gap at seq 2 (even with acks 1 & 3 present) blocks sealing and halts page read.
        $gapCase = $fixture['cases']['z7_physical_gap_seq_2'];
        $gapPos = new FeedPosition($boundary3, '1', FeedPositionStatus::PhysicalGap, '2', true, 'outbox_gap');
        $gapPageFrom0 = new FeedPage($boundary3, '0', [$lines['1']], '1', false, '2');
        $gapPageFrom1 = new FeedPage($boundary3, '1', [], '1', false, '2');
        self::assertSame($gapCase['position'], $gapPos->toArray());
        self::assertSame($gapCase['page_from_0'], $gapPageFrom0->toArray());
        self::assertSame($gapCase['page_from_1'], $gapPageFrom1->toArray());
        self::assertTrue($gapPageFrom0->hasPhysicalGap());
        self::assertNotSame($posBefore->status, $gapPos->status);

        // Negative DTO invariants: non-contiguous page, hasMore with gap, non-blocking gap, out-of-range after.
        $this->assertThrowsInvalid(static fn () => new FeedPage($boundary3, '0', [$lines['1'], $lines['3']], '3', false));
        $this->assertThrowsInvalid(static fn () => new FeedPage($boundary3, '0', [$lines['1']], '1', true, '2'));
        $this->assertThrowsInvalid(static fn () => new FeedPage($boundary3, '4', [], '4', false));
        $this->assertThrowsInvalid(static fn () => new FeedPosition($boundary3, '1', FeedPositionStatus::PhysicalGap, '2', false, 'outbox_gap'));
        $this->assertThrowsInvalid(static fn () => new FeedPosition($boundary3, '2', FeedPositionStatus::Continuous));
        $this->assertThrowsInvalid(static fn () => new FeedPosition($boundary3, '1', FeedPositionStatus::MissingReceipt, '3', true, 'delivery_ack_missing'));

        // Acknowledgement request/result validation.
        $ackReq = new FeedAcknowledgementRequest($lines['1']->outboxId, '1', $lines['1']->digest, 'billium-rcpt-1');
        $ackRes = new FeedAcknowledgementResult(FeedAckOutcome::Recorded, $lines['1']->outboxId, '1', $lines['1']->digest, 'billium-rcpt-1', $posBefore);
        self::assertSame('recorded', $ackRes->toArray()['outcome']);
        self::assertSame($ackReq->receiptRef, $ackRes->committedReceiptRef);
        $this->assertThrowsInvalid(static fn () => new FeedAcknowledgementRequest($lines['1']->outboxId, '0', $lines['1']->digest, 'rcpt'));
        $this->assertThrowsInvalid(static fn () => new FeedAcknowledgementRequest($lines['1']->outboxId, '1', 'not-a-digest', 'rcpt'));
        $this->assertThrowsInvalid(static fn () => new FeedAcknowledgementRequest($lines['1']->outboxId, '1', $lines['1']->digest, ''));
        $this->assertThrowsInvalid(static fn () => new FeedAcknowledgementResult(FeedAckOutcome::Recorded, $lines['1']->outboxId, '1', null, 'rcpt', $posBefore));
    }

    /**
     * @param  numeric-string  $through
     */
    private function window(string $space, string $id, string $through, ?Ref $seller, ?string $env, ?Ref $source): BillableWindow
    {
        return new BillableWindow(
            $space,
            $id,
            'M1',
            $id === '00000000-0000-4000-8000-0000000000a2' ? '2026-10' : '2026-11',
            new DateTimeImmutable('2026-11-01T00:00:00.000000Z'),
            new DateTimeImmutable('2026-12-01T00:00:00.000000Z'),
            'open',
            0,
            $through,
            $seller,
            $env,
            $source,
        );
    }

    /** @return array<string, mixed> */
    private function loadFixture(): array
    {
        $raw = file_get_contents(self::FIXTURE_PATH);
        self::assertIsString($raw);

        /** @var array<string, mixed> */
        return json_decode($raw, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    }

    /** @param callable(): mixed $fn */
    private function assertThrowsInvalid(callable $fn): void
    {
        try {
            $fn();
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }
    }
}
