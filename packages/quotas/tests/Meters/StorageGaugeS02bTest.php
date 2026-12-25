<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Meters;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Meters\StorageGauge;

final class StorageGaugeS02bTest extends TestCase
{
    private const string GIB = '1073741824';

    public function test_y2_e42_three_levels_integral_average_peak_latest_and_permutation_invariance(): void
    {
        $from = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $until = new DateTimeImmutable('2026-04-15T10:03:00Z');

        $samples = [
            [
                'event_at' => '2026-04-15T10:00:00Z',
                'byte_level' => bcmul('10', self::GIB, 0),
                'sample_key' => 'k1',
                'observation_seq' => '1',
                'input_partition' => 'p0',
            ],
            [
                'event_at' => '2026-04-15T10:01:00Z',
                'byte_level' => bcmul('30', self::GIB, 0),
                'sample_key' => 'k2',
                'observation_seq' => '2',
                'input_partition' => 'p0',
            ],
            [
                'event_at' => '2026-04-15T10:02:00Z',
                'byte_level' => bcmul('5', self::GIB, 0),
                'sample_key' => 'k3',
                'observation_seq' => '3',
                'input_partition' => 'p0',
            ],
            // Boundary sample at exact $until is excluded from [from, until).
            [
                'event_at' => '2026-04-15T10:03:00Z',
                'byte_level' => bcmul('99', self::GIB, 0),
                'sample_key' => 'k4',
                'observation_seq' => '4',
                'input_partition' => 'p0',
            ],
        ];

        $expectedIntegralBytes = bcmul('2700', self::GIB, 0).'.000000'; // 2899102924800.000000
        $expectedAvgBytes = bcmul('15', self::GIB, 0);                   // 16106127360
        $expectedPeakBytes = bcmul('30', self::GIB, 0);                  // 32212254720
        $expectedLatestBytes = bcmul('5', self::GIB, 0);                 // 5368709120

        // Check all 6 permutations of the first three samples (plus boundary sample).
        $permutations = [
            [$samples[0], $samples[1], $samples[2], $samples[3]],
            [$samples[0], $samples[2], $samples[1], $samples[3]],
            [$samples[1], $samples[0], $samples[2], $samples[3]],
            [$samples[1], $samples[2], $samples[0], $samples[3]],
            [$samples[2], $samples[0], $samples[1], $samples[3]],
            [$samples[2], $samples[1], $samples[0], $samples[3]],
        ];

        foreach ($permutations as $idx => $input) {
            $result = StorageGauge::measurePure($input, $from, $until);
            self::assertTrue($result['complete'], "Permutation $idx must be complete.");
            self::assertNull($result['reason']);
            self::assertSame($expectedIntegralBytes, $result['byte_seconds']);
            self::assertSame($expectedAvgBytes, $result['time_weighted_avg']);
            self::assertSame($expectedPeakBytes, $result['peak']);
            self::assertSame($expectedLatestBytes, $result['latest']);
            self::assertCount(3, $result['segments']);
        }
    }

    public function test_y2_e42_confirmed_zero_vs_missing_baseline_and_recovery(): void
    {
        $from = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $until = new DateTimeImmutable('2026-04-15T10:03:00Z');

        // 1. Confirmed zero on first interval [0, 60): integral = 2100 GiB*s.
        $withZero = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '0', 'sample_key' => 'z0', 'observation_seq' => '1'],
            ['event_at' => '2026-04-15T10:01:00Z', 'byte_level' => bcmul('30', self::GIB, 0), 'sample_key' => 'k2', 'observation_seq' => '2'],
            ['event_at' => '2026-04-15T10:02:00Z', 'byte_level' => bcmul('5', self::GIB, 0), 'sample_key' => 'k3', 'observation_seq' => '3'],
        ];
        $zeroResult = StorageGauge::measurePure($withZero, $from, $until);
        self::assertTrue($zeroResult['complete']);
        self::assertSame(bcmul('2100', self::GIB, 0).'.000000', $zeroResult['byte_seconds']);
        self::assertSame(bcmul('30', self::GIB, 0), $zeroResult['peak']);
        self::assertSame(bcmul('5', self::GIB, 0), $zeroResult['latest']);

        // 2. Missing opening level (no sample <= from): NOT assumed zero, no valid average!
        $missingOpening = [
            ['event_at' => '2026-04-15T10:02:00Z', 'byte_level' => bcmul('5', self::GIB, 0), 'sample_key' => 'k3', 'observation_seq' => '3'],
            ['event_at' => '2026-04-15T10:01:00Z', 'byte_level' => bcmul('30', self::GIB, 0), 'sample_key' => 'k2', 'observation_seq' => '2'],
        ];
        $missingResult = StorageGauge::measurePure($missingOpening, $from, $until);
        self::assertFalse($missingResult['complete']);
        self::assertSame('gauge_opening_level_missing', $missingResult['reason']);
        self::assertNull($missingResult['byte_seconds']);
        self::assertNull($missingResult['time_weighted_avg']);
        self::assertSame(bcmul('30', self::GIB, 0), $missingResult['peak']);
        self::assertSame(bcmul('5', self::GIB, 0), $missingResult['latest']);
        self::assertSame([], $missingResult['segments']);

        // 3. Return / recovery: restore 10 GiB opening level from history -> exact 2700 GiB*s, avg 15 GiB.
        $recovered = StorageGauge::measurePure([
            ...$missingOpening,
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => bcmul('10', self::GIB, 0), 'sample_key' => 'k1', 'observation_seq' => '1'],
        ], $from, $until);
        self::assertTrue($recovered['complete']);
        self::assertSame(bcmul('2700', self::GIB, 0).'.000000', $recovered['byte_seconds']);
        self::assertSame(bcmul('15', self::GIB, 0), $recovered['time_weighted_avg']);
        self::assertSame(bcmul('30', self::GIB, 0), $recovered['peak']);
        self::assertSame(bcmul('5', self::GIB, 0), $recovered['latest']);
    }

    public function test_e42_two_windows_late_sample_recalculates_both_windows(): void
    {
        $w1Start = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $w1End = new DateTimeImmutable('2026-04-15T10:00:10Z');
        $w2End = new DateTimeImmutable('2026-04-15T10:00:20Z');

        $base = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '10', 'sample_key' => 's0', 'observation_seq' => '1'],
            ['event_at' => '2026-04-15T10:00:15Z', 'byte_level' => '20', 'sample_key' => 's15', 'observation_seq' => '2'],
        ];
        self::assertSame('10', StorageGauge::measurePure($base, $w1Start, $w1End)['time_weighted_avg']);
        self::assertSame('15', StorageGauge::measurePure($base, $w1End, $w2End)['time_weighted_avg']);

        // Late sample of 30 at second 5 changes both windows: w1 avg = 20, w2 avg = 25.
        $withLate = [
            ...$base,
            ['event_at' => '2026-04-15T10:00:05Z', 'byte_level' => '30', 'sample_key' => 's5', 'observation_seq' => '3'],
        ];
        $w1 = StorageGauge::measurePure($withLate, $w1Start, $w1End);
        $w2 = StorageGauge::measurePure($withLate, $w1End, $w2End);
        self::assertSame('20', $w1['time_weighted_avg']);
        self::assertSame('25', $w2['time_weighted_avg']);
    }

    public function test_retracted_revision_and_same_timestamp_tie_break(): void
    {
        $from = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $until = new DateTimeImmutable('2026-04-15T10:00:10Z');

        $samples = [
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '10', 'sample_key' => 'a', 'revision' => 1, 'observation_seq' => '1', 'state' => 'active'],
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '30', 'sample_key' => 'b', 'revision' => 1, 'observation_seq' => '2', 'state' => 'active'],
            // Retraction of 'b' at revision 2 leaves 'a' (10) active!
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => null, 'sample_key' => 'b', 'revision' => 2, 'observation_seq' => '2', 'state' => 'retracted'],
        ];
        $res = StorageGauge::measurePure($samples, $from, $until);
        self::assertTrue($res['complete']);
        self::assertSame('10', $res['time_weighted_avg']);
        self::assertSame('10', $res['peak']);
        self::assertSame('10', $res['latest']);
    }

    public function test_rejects_invalid_window_and_negative_level(): void
    {
        $at = new DateTimeImmutable('2026-04-15T10:00:00Z');

        try {
            StorageGauge::measurePure([], $at, $at);
            self::fail('Expected InvalidArgumentException for empty window.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        $this->expectException(InvalidArgumentException::class);
        StorageGauge::measurePure([
            ['event_at' => '2026-04-15T10:00:00Z', 'byte_level' => '-5'],
        ], $at, $at->modify('+10 seconds'));
    }
}
