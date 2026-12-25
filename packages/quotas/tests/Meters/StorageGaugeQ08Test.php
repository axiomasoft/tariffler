<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Meters\StorageGauge;

final class StorageGaugeQ08Test extends TestCase
{
    private const string GIB = '1073741824';

    public function test_e42_two_windows_independent_manual_sum_and_idempotent_repeat(): void
    {
        $w1Start = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $w1End = new DateTimeImmutable('2026-04-15T10:00:10Z');
        $w2End = new DateTimeImmutable('2026-04-15T10:00:20Z');
        $w3End = new DateTimeImmutable('2026-04-15T10:00:30Z');

        $base = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '10', 'sample_key' => 'opening', 'revision' => 1, 'observation_seq' => '1', 'input_partition' => 'input-0'],
            ['event_at' => '2026-04-15T10:00:15Z', 'byte_level' => '20', 'sample_key' => 'next', 'revision' => 1, 'observation_seq' => '1', 'input_partition' => 'input-1'],
        ];

        // Baseline manual sums:
        // W1 [0,10): 10*10 = 100 byte*s -> avg 10, peak 10, latest 10
        // W2 [10,20): 10*5 + 20*5 = 150 byte*s -> avg 15, peak 20, latest 20
        // W3 [20,30): 20*10 = 200 byte*s -> avg 20, peak 20, latest 20
        $baseW1 = StorageGauge::measurePure($base, $w1Start, $w1End);
        $baseW2 = StorageGauge::measurePure($base, $w1End, $w2End);
        $baseW3 = StorageGauge::measurePure($base, $w2End, $w3End);

        self::assertTrue($baseW1['complete']);
        self::assertSame('100.000000', $baseW1['byte_seconds']);
        self::assertSame('10', $baseW1['time_weighted_avg']);
        self::assertSame('10', $baseW1['peak']);
        self::assertSame('10', $baseW1['latest']);

        self::assertTrue($baseW2['complete']);
        self::assertSame('150.000000', $baseW2['byte_seconds']);
        self::assertSame('15', $baseW2['time_weighted_avg']);
        self::assertSame('20', $baseW2['peak']);
        self::assertSame('20', $baseW2['latest']);

        self::assertTrue($baseW3['complete']);
        self::assertSame('200.000000', $baseW3['byte_seconds']);
        self::assertSame('20', $baseW3['time_weighted_avg']);

        // Late edit at t=5 with level 30 affects both W1 and W2 across the t=10 boundary; W3 is unaffected.
        // W1 [0,10): 10*5 + 30*5 = 50 + 150 = 200 byte*s -> avg 20, peak 30, latest 30
        // W2 [10,20): 30*5 + 20*5 = 150 + 100 = 250 byte*s -> avg 25, peak 30, latest 20
        // W3 [20,30): 20*10 = 200 byte*s -> avg 20 (unchanged)
        $late = ['event_at' => '2026-04-15T10:00:05Z', 'byte_level' => '30', 'sample_key' => 'late', 'revision' => 1, 'observation_seq' => '2', 'input_partition' => 'input-0'];
        $withLate = [...$base, $late];

        $lateW1 = StorageGauge::measurePure($withLate, $w1Start, $w1End);
        $lateW2 = StorageGauge::measurePure($withLate, $w1End, $w2End);
        $lateW3 = StorageGauge::measurePure($withLate, $w2End, $w3End);

        self::assertTrue($lateW1['complete']);
        self::assertSame('200.000000', $lateW1['byte_seconds']);
        self::assertSame('20', $lateW1['time_weighted_avg']);
        self::assertSame('30', $lateW1['peak']);
        self::assertSame('30', $lateW1['latest']);

        self::assertTrue($lateW2['complete']);
        self::assertSame('250.000000', $lateW2['byte_seconds']);
        self::assertSame('25', $lateW2['time_weighted_avg']);
        self::assertSame('30', $lateW2['peak']);
        self::assertSame('20', $lateW2['latest']);

        self::assertSame($baseW3, $lateW3);

        // Repeat of the same edit (same key, revision 2 with identical level 30) produces identical results.
        $repeated = [
            ...$withLate,
            ['event_at' => '2026-04-15T10:00:05Z', 'byte_level' => '30', 'sample_key' => 'late', 'revision' => 2, 'observation_seq' => '2', 'input_partition' => 'input-0'],
        ];
        self::assertSame($lateW1, StorageGauge::measurePure($repeated, $w1Start, $w1End));
        self::assertSame($lateW2, StorageGauge::measurePure($repeated, $w1End, $w2End));
        self::assertSame($lateW3, StorageGauge::measurePure($repeated, $w2End, $w3End));
    }

    public function test_retracting_opening_level_marks_both_windows_incomplete_and_restore_recovers_exact_totals(): void
    {
        $w1Start = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $w1End = new DateTimeImmutable('2026-04-15T10:00:10Z');
        $w2End = new DateTimeImmutable('2026-04-15T10:00:20Z');

        $retractedOpening = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '10', 'sample_key' => 'opening', 'revision' => 1, 'state' => 'active', 'observation_seq' => '1', 'input_partition' => 'input-0'],
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => null, 'sample_key' => 'opening', 'revision' => 2, 'state' => 'retracted', 'observation_seq' => '1', 'input_partition' => 'input-0'],
            ['event_at' => '2026-04-15T10:00:15Z', 'byte_level' => '20', 'sample_key' => 'next', 'revision' => 1, 'state' => 'active', 'observation_seq' => '1', 'input_partition' => 'input-1'],
        ];

        $missingW1 = StorageGauge::measurePure($retractedOpening, $w1Start, $w1End);
        $missingW2 = StorageGauge::measurePure($retractedOpening, $w1End, $w2End);

        // Neither window assumes zero when opening level is missing.
        self::assertFalse($missingW1['complete']);
        self::assertSame('gauge_opening_level_missing', $missingW1['reason']);
        self::assertNull($missingW1['byte_seconds']);
        self::assertNull($missingW1['time_weighted_avg']);
        self::assertSame([], $missingW1['segments']);

        self::assertFalse($missingW2['complete']);
        self::assertSame('gauge_opening_level_missing', $missingW2['reason']);
        self::assertNull($missingW2['byte_seconds']);
        self::assertNull($missingW2['time_weighted_avg']);
        self::assertSame('20', $missingW2['peak']);
        self::assertSame('20', $missingW2['latest']);
        self::assertSame([], $missingW2['segments']);

        // Restore opening level (revision 3 active = 10) -> both windows recover exact totals.
        $restored = [
            ...$retractedOpening,
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '10', 'sample_key' => 'opening', 'revision' => 3, 'state' => 'active', 'observation_seq' => '1', 'input_partition' => 'input-0'],
        ];

        $restoredW1 = StorageGauge::measurePure($restored, $w1Start, $w1End);
        $restoredW2 = StorageGauge::measurePure($restored, $w1End, $w2End);

        self::assertTrue($restoredW1['complete']);
        self::assertSame('100.000000', $restoredW1['byte_seconds']);
        self::assertSame('10', $restoredW1['time_weighted_avg']);

        self::assertTrue($restoredW2['complete']);
        self::assertSame('150.000000', $restoredW2['byte_seconds']);
        self::assertSame('15', $restoredW2['time_weighted_avg']);

        // When late sample at t=5 is present and only opening at t=0 is retracted:
        // W1 [0,10) is incomplete, while W2 [10,20) still has opening level 30 carried from t=5.
        $retractedWithLate = [
            ...$retractedOpening,
            ['event_at' => '2026-04-15T10:00:05Z', 'byte_level' => '30', 'sample_key' => 'late', 'revision' => 1, 'state' => 'active', 'observation_seq' => '2', 'input_partition' => 'input-0'],
        ];
        $w1Incomplete = StorageGauge::measurePure($retractedWithLate, $w1Start, $w1End);
        $w2StillComplete = StorageGauge::measurePure($retractedWithLate, $w1End, $w2End);

        self::assertFalse($w1Incomplete['complete']);
        self::assertSame('gauge_opening_level_missing', $w1Incomplete['reason']);
        self::assertTrue($w2StillComplete['complete']);
        self::assertSame('250.000000', $w2StillComplete['byte_seconds']);
        self::assertSame('25', $w2StillComplete['time_weighted_avg']);
    }

    public function test_e42_three_levels_matches_independent_gib_calculation(): void
    {
        $from = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $until = new DateTimeImmutable('2026-04-15T10:03:00Z');

        $samples = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => bcmul('10', self::GIB, 0), 'sample_key' => 'l1', 'observation_seq' => '1'],
            ['event_at' => '2026-04-15T10:01:00Z', 'byte_level' => bcmul('30', self::GIB, 0), 'sample_key' => 'l2', 'observation_seq' => '2'],
            ['event_at' => '2026-04-15T10:02:00Z', 'byte_level' => bcmul('5', self::GIB, 0), 'sample_key' => 'l3', 'observation_seq' => '3'],
        ];

        $result = StorageGauge::measurePure($samples, $from, $until);
        self::assertTrue($result['complete']);
        // (10*60 + 30*60 + 5*60) = 2700 GiB*s = 2899102924800 byte*s
        self::assertSame('2899102924800.000000', $result['byte_seconds']);
        self::assertSame('16106127360', $result['time_weighted_avg']);
        self::assertSame('32212254720', $result['peak']);
        self::assertSame('5368709120', $result['latest']);
    }
}
