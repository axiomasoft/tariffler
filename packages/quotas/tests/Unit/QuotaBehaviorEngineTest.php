<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use InvalidArgumentException;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Paritone\QuotaBehaviorEngine;

final class QuotaBehaviorEngineTest extends TestCase
{
    public function test_reserve_idempotency_dispatch_sweep_and_plan_switch_happy_paths(): void
    {
        $out = QuotaBehaviorEngine::run([
            'clock' => '2026-01-01T00:00:00Z',
            'id_seed' => 'res',
            'initialState' => [
                'active_plan' => 'starter',
                'policy_epoch' => 1,
                'granted' => '100',
                'held' => '0',
                'used' => '10',
                'expired' => '0',
                'frozen' => '0',
                'reservations' => [
                    'terminal-1' => [
                        'amount' => '5',
                        'state' => 'settled',
                        'attempt' => 'a0',
                        'lease_until' => '2025-12-31T00:00:00Z',
                        'state_version' => 3,
                        'fence' => 3,
                    ],
                    'ignored-non-array' => 'skip',
                ],
            ],
            'commands' => [
                ['op' => 'reserve', 'op_key' => 'k1', 'digest' => 'd1', 'amount' => '30', 'lease_seconds' => 10],
                ['op' => 'reserve', 'op_key' => 'k1', 'digest' => 'd1', 'amount' => '30', 'lease_seconds' => 10],
                ['op' => 'reserve', 'op_key' => 'k2', 'digest' => 'd2', 'amount' => '20', 'lease_seconds' => 5],
                ['op' => 'dispatch', 'reservation_id' => 'res-1', 'attempt' => 'a1', 'expected_state_version' => 1, 'expected_fence' => 1, 'dispatch_lease_seconds' => 30],
                ['op' => 'sweep', 'now' => '2026-01-01T00:00:06Z'],
                ['op' => 'sweep', 'now' => '2026-01-01T00:00:35Z'],
                ['op' => 'switch_plan', 'target_plan' => 'pro', 'new_limit_minor' => '200', 'expected_epoch' => 1],
            ],
        ]);

        self::assertSame(
            ['succeeded', 'noop', 'succeeded', 'succeeded', 'succeeded', 'succeeded', 'succeeded'],
            $out['results'],
        );
        self::assertSame([], $out['errors']);
        self::assertSame('pro', $out['state']['active_plan']);
        self::assertSame(2, $out['state']['policy_epoch']);
        self::assertSame('200', $out['state']['granted']);
        self::assertSame('30', $out['state']['held']);
        self::assertSame('pending_reconciliation', $out['state']['reservations']['res-1']['state']);
        self::assertSame('expired', $out['state']['reservations']['res-2']['state']);
        self::assertSame('settled', $out['state']['reservations']['terminal-1']['state']);
        self::assertSame(
            [
                'reservation.held',
                'reservation.held',
                'reservation.dispatching',
                'reservation.expired',
                'reservation.pending_reconciliation',
                'assignment.plan_switched',
            ],
            array_column($out['events'], 'type'),
        );
    }

    public function test_rejection_error_branches(): void
    {
        $out = QuotaBehaviorEngine::run([
            'clock' => '2026-01-01T00:00:00Z',
            'id_seed' => 'r',
            'initialState' => [
                'active_plan' => 'starter',
                'policy_epoch' => 2,
                'granted' => '50',
                'held' => '0',
                'used' => '20',
                'expired' => '0',
                'frozen' => '0',
            ],
            'commands' => [
                ['op' => 'reserve', 'op_key' => 'k1', 'digest' => 'd1', 'amount' => '10', 'lease_seconds' => 10],
                ['op' => 'reserve', 'op_key' => 'k1', 'digest' => 'd-conflict', 'amount' => '10'],
                ['op' => 'reserve', 'op_key' => 'k2', 'digest' => 'd2', 'amount' => '0'],
                ['op' => 'reserve', 'op_key' => 'k3', 'digest' => 'd3', 'amount' => '25'],
                ['op' => 'dispatch', 'reservation_id' => 'missing', 'attempt' => 'a', 'expected_state_version' => 1, 'expected_fence' => 1],
                ['op' => 'dispatch', 'reservation_id' => 'r-1', 'attempt' => 'a', 'expected_state_version' => 9, 'expected_fence' => 1],
                ['op' => 'sweep', 'now' => '2026-01-01T00:00:15Z'],
                ['op' => 'dispatch', 'reservation_id' => 'r-1', 'attempt' => 'a', 'expected_state_version' => 2, 'expected_fence' => 2],
                ['op' => 'switch_plan', 'target_plan' => 'pro', 'new_limit_minor' => '100', 'expected_epoch' => 1],
                ['op' => 'switch_plan', 'target_plan' => 'tiny', 'new_limit_minor' => '10', 'expected_epoch' => 2],
            ],
        ]);

        self::assertSame(
            ['succeeded', 'reject', 'reject', 'reject', 'reject', 'reject', 'succeeded', 'reject', 'reject', 'reject'],
            $out['results'],
        );
        self::assertSame(
            [
                'IDEMPOTENCY_CONFLICT',
                'INVALID_AMOUNT',
                'INSUFFICIENT_QUOTA',
                'RESERVATION_NOT_FOUND',
                'CAS_CONFLICT',
                'CAS_CONFLICT',
                'STALE_POLICY_EPOCH',
                'LIMIT_BELOW_COMMITTED',
            ],
            $out['errors'],
        );
    }

    public function test_invalid_inputs_and_unknown_command_throw(): void
    {
        $base = [
            'clock' => '2026-01-01T00:00:00Z',
            'id_seed' => 's',
            'initialState' => [
                'active_plan' => 'p',
                'policy_epoch' => 1,
                'granted' => '10',
                'held' => '0',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
            ],
            'commands' => [['op' => 'bogus']],
        ];

        $cases = [
            ['commands' => [['op' => 'bogus']]],
            ['initialState' => 'bad'],
            ['commands' => 'bad'],
            ['clock' => ''],
            ['initialState' => [...$base['initialState'], 'policy_epoch' => '1']],
            ['initialState' => [...$base['initialState'], 'granted' => '01']],
        ];

        foreach ($cases as $override) {
            try {
                QuotaBehaviorEngine::run(array_replace($base, $override));
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
