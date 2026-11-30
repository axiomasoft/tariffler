<?php

declare(strict_types=1);

namespace Tariffler\Testkit\Tests\Contracts;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Process\Process;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Enums\EvidenceOutcome;
use Tariffler\Testkit\Barrier;
use Tariffler\Testkit\FakeAuthority;
use Tariffler\Testkit\FrozenClock;
use Tariffler\Testkit\ScenarioFixtures as Fixture;

final class TestkitTest extends TestCase
{
    public function test_clock_tracks_boundaries_and_authority_binds_payload_only_to_its_pair_and_action(): void
    {
        $clock = new FrozenClock(new DateTimeImmutable('2026-12-01T00:59:59+01:00'));
        self::assertSame('2026-11-30T23:59:59+00:00', $clock->now()->format('c'));
        $clock->advance('+1 second');
        self::assertSame('2026-12-01T00:00:00+00:00', $clock->now()->format('c'));

        $fake = new FakeAuthority($clock);
        $space = '10000000-0000-4000-8000-000000000001';
        $a = Fixture::school($space, 'A');
        $b = new AccessQuery($a->space, $a->actor, Fixture::ref('school', 'B'), $a->featureKey, $a->serviceContext);
        foreach ([$a, $b] as $query) {
            $fake->grant($query, Fixture::ref('authority', 'identity'), Fixture::ref('stream', 'test'), $query->beneficiary);
        }
        $action = 'authorize_dispatch';
        $identity = CommandIdentity::fromPayload($a->space, Fixture::ref('source', 'worker'), $action, 'same-key', ['fence' => 1]);
        $fake->bind($identity, $a);
        $fake->revoke($a);
        $denied = $fake->verify($a, $action, 'same-key')->evidences[0];
        self::assertSame($identity->inputDigest, $denied->digest);
        self::assertSame(EvidenceOutcome::Deny, $denied->outcome);
        self::assertSame($clock->now(), $denied->checkedAt);
        self::assertNull($fake->verify($a, 'reserve_usage', 'same-key')->evidences[0]->digest);
        $allowed = $fake->verify($b, $action, 'same-key')->evidences[0];
        self::assertNull($allowed->digest);
        self::assertSame(EvidenceOutcome::Allow, $allowed->outcome);
    }

    public function test_barrier_reads_matching_stdout_and_times_out_for_missing_phase(): void
    {
        $process = new Process([PHP_BINARY, '-r', 'echo "ready\n"; fwrite(STDERR, "missing\n"); sleep(3);'], timeout: 5);
        $process->start();
        try {
            $barrier = new Barrier($process, 0.5);
            self::assertSame('ready', $barrier->awaitLine('/^ready$/'));
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Worker did not reach /^missing$/');
            $barrier->awaitLine('/^missing$/');
        } finally {
            $process->stop(0);
        }
    }

    public function test_worker_signal_requires_a_complete_line_before_deadline(): void
    {
        // Keep stdout open after writing a partial line, just like a real worker.
        $worker = proc_open([PHP_BINARY, '-r', 'echo "commit"; fflush(STDOUT); fgets(STDIN);'],
            [0 => ['pipe', 'r'], 1 => ['pipe', 'w']], $pipes);
        self::assertIsResource($worker);
        try {
            $this->expectException(RuntimeException::class);
            $this->expectExceptionMessage('Worker did not receive commit.');
            Barrier::awaitSignal($pipes[1], 'commit', 1);
        } finally {
            fclose($pipes[0]);
            fclose($pipes[1]);
            proc_close($worker);
        }
    }
}
