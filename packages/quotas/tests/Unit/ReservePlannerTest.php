<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Usage\ReservePlanner;

final class ReservePlannerTest extends TestCase
{
    private const string METER = '00000000-0000-4000-8000-000000000101';

    private const string POOL_A = '00000000-0000-4000-8000-000000000201';

    private const string POOL_B = '00000000-0000-4000-8000-000000000202';

    private const string GRANT_1 = '00000000-0000-4000-8000-000000000301';

    private const string GRANT_2 = '00000000-0000-4000-8000-000000000302';

    private const string BINDING_ID = '00000000-0000-4000-8000-000000000401';

    private const string BINDING_WIN = '00000000-0000-4000-8000-000000000501';

    private const string ANCESTOR_WIN = '00000000-0000-4000-8000-000000000502';

    private const string CONSENT_ID = '00000000-0000-4000-8000-000000000601';

    private const string CONSENT_WIN = '00000000-0000-4000-8000-000000000701';

    public function test_z2_and_e32_reserve_split_calculates_200_included_and_300_billable_without_db(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balances = [
            self::POOL_A => [
                'pool_id' => self::POOL_A,
                'mode' => PoolMode::FiniteGrants->value,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
            ],
        ];
        $grantsByPool = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'expires_at' => '2026-12-01T00:00:00.000000Z',
                'voided_at' => null,
                'agreement_revision' => '1',
            ]],
        ];
        $bindingWindows = [
            self::BINDING_WIN => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];
        $consent = [
            'id' => self::CONSENT_ID,
            'revision' => 1,
            'mode' => 'postpaid',
            'unit' => 'token',
            'billing_route_version' => 'v1',
            'cap_id' => self::CONSENT_WIN,
            'cap_available' => '300',
            'cap_limit' => '300',
        ];
        $billingProof = [
            'consent_id' => self::CONSENT_ID,
            'version' => 'v1',
            'valid_until' => $now->modify('+10 minutes'),
        ];

        $expectedVersion = ReservePlanner::balanceVersion(
            2, self::BINDING_ID, 1, $balances, $grantsByPool, $bindingWindows, $consent,
        );

        $plan = ReservePlanner::plan(
            self::METER,
            'token',
            '500',
            $now,
            2,
            null,
            self::BINDING_ID,
            1,
            self::POOL_A,
            [1 => self::POOL_A],
            self::BINDING_WIN,
            [self::BINDING_WIN],
            [],
            $balances,
            $grantsByPool,
            $bindingWindows,
            'basis:M1',
            'basis:M1',
            $consent,
            $billingProof,
            $expectedVersion,
            2,
            'basis:M1',
        );

        self::assertTrue($plan['ok']);
        self::assertNull($plan['reason']);
        self::assertSame($expectedVersion, $plan['balance_version']);
        self::assertSame('200', $plan['included_max']);
        self::assertSame('300', $plan['billable_max']);
        self::assertCount(2, $plan['parts']);
        self::assertSame('primary_included', $plan['parts'][0]['role']);
        self::assertSame('200', $plan['parts'][0]['included_max']);
        self::assertSame('0', $plan['parts'][0]['billable_max']);
        self::assertSame(self::GRANT_1, $plan['parts'][0]['grant_id']);
        self::assertSame('overage_consent', $plan['parts'][1]['role']);
        self::assertSame('0', $plan['parts'][1]['included_max']);
        self::assertSame('300', $plan['parts'][1]['billable_max']);
        self::assertSame(self::CONSENT_WIN, $plan['parts'][1]['consent_window_id']);

        self::assertCount(2, $plan['movements']);
        self::assertSame('200', $plan['movements'][0]['delta_held']);
        self::assertSame('200', $plan['movements'][0]['limit_held_delta']);
        self::assertSame('0', $plan['movements'][0]['cap_held_delta']);
        self::assertSame('0', $plan['movements'][1]['delta_held']);
        self::assertSame('300', $plan['movements'][1]['cap_held_delta']);
        self::assertSame('0', $plan['movements'][1]['limit_held_delta']);

        $match = ReservePlanner::matchMovements($plan['movements'], $plan['movements']);
        self::assertTrue($match['matched']);
        self::assertSame(2, $match['planned_count']);
        self::assertSame(2, $match['persisted_count']);
    }

    public function test_e54_unqualified_and_e32_all_or_nothing_leave_zero_parts_and_retain_previous_plan(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balances = [
            self::POOL_A => [
                'pool_id' => self::POOL_A,
                'mode' => PoolMode::FiniteGrants->value,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
            ],
        ];
        $grantsByPool = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'expires_at' => null,
            ]],
        ];
        $bindingWindows = [
            self::BINDING_WIN => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];
        $previous = ['reservation' => 'A', 'included_max' => '800'];

        // Unqualified: missing billing proof (E5.4/unqualified)
        $consent = [
            'id' => self::CONSENT_ID,
            'revision' => 1,
            'mode' => 'postpaid',
            'unit' => 'token',
            'billing_route_version' => 'v1',
            'cap_id' => self::CONSENT_WIN,
            'cap_available' => '300',
        ];
        $unqualified = ReservePlanner::plan(
            self::METER, 'token', '500', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balances, $grantsByPool, $bindingWindows, 'basis:M1', 'basis:M1', $consent, null,
            previousPlan: $previous,
        );
        self::assertFalse($unqualified['ok']);
        self::assertSame('billing_route_unqualified', $unqualified['reason']);
        self::assertSame([], $unqualified['parts']);
        self::assertSame([], $unqualified['movements']);
        self::assertSame('0', $unqualified['included_max']);
        self::assertSame('0', $unqualified['billable_max']);
        self::assertTrue($unqualified['retained_previous_plan']);
        self::assertSame($previous, $unqualified['effective_plan']);

        // Cap = 0 (E3.2/all-or-nothing)
        $zeroCapConsent = $consent;
        $zeroCapConsent['cap_available'] = '0';
        $proof = ['consent_id' => self::CONSENT_ID, 'version' => 'v1', 'valid_until' => $now->modify('+5 minutes')];
        $capExceeded = ReservePlanner::plan(
            self::METER, 'token', '500', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balances, $grantsByPool, $bindingWindows, 'basis:M1', 'basis:M1', $zeroCapConsent, $proof,
            previousPlan: $previous,
        );
        self::assertFalse($capExceeded['ok']);
        self::assertSame('consent_cap_exceeded', $capExceeded['reason']);
        self::assertSame([], $capExceeded['parts']);
        self::assertSame([], $capExceeded['movements']);
        self::assertSame($previous, $capExceeded['effective_plan']);

        // No consent at all
        $noConsent = ReservePlanner::plan(
            self::METER, 'token', '500', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balances, $grantsByPool, $bindingWindows, 'basis:M1', null, null, null,
            previousPlan: $previous,
        );
        self::assertFalse($noConsent['ok']);
        self::assertSame('overage_not_permitted', $noConsent['reason']);
        self::assertSame([], $noConsent['parts']);
        self::assertSame([], $noConsent['movements']);
    }

    public function test_expected_balance_version_policy_epoch_and_basis_conflicts_reject_without_partial_plan(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balancesBefore = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::FiniteGrants->value, 'granted' => '1000', 'held' => '0', 'used' => '0'],
        ];
        $grantsBefore = [
            self::POOL_A => [['id' => self::GRANT_1, 'pool_id' => self::POOL_A, 'granted' => '1000', 'held' => '0', 'used' => '0', 'expired' => '0', 'expires_at' => null]],
        ];
        $balancesAfterA = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::FiniteGrants->value, 'granted' => '1000', 'held' => '800', 'used' => '0'],
        ];
        $grantsAfterA = [
            self::POOL_A => [['id' => self::GRANT_1, 'pool_id' => self::POOL_A, 'granted' => '1000', 'held' => '800', 'used' => '0', 'expired' => '0', 'expires_at' => null]],
        ];
        $bindingWindows = [
            self::BINDING_WIN => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];

        $staleVersion = ReservePlanner::balanceVersion(1, self::BINDING_ID, 1, $balancesBefore, $grantsBefore, $bindingWindows);
        $currentVersion = ReservePlanner::balanceVersion(1, self::BINDING_ID, 1, $balancesAfterA, $grantsAfterA, $bindingWindows);
        self::assertNotSame($staleVersion, $currentVersion);

        $conflict = ReservePlanner::plan(
            self::METER, 'token', '200', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balancesAfterA, $grantsAfterA, $bindingWindows, 'basis:M1',
            expectedBalanceVersion: $staleVersion,
        );
        self::assertFalse($conflict['ok']);
        self::assertSame('balance_version_conflict', $conflict['reason']);
        self::assertSame($currentVersion, $conflict['balance_version']);
        self::assertSame([], $conflict['parts']);
        self::assertSame([], $conflict['movements']);

        $epochConflict = ReservePlanner::plan(
            self::METER, 'token', '200', $now, 2, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balancesAfterA, $grantsAfterA, $bindingWindows, 'basis:M1',
            expectedPolicyEpoch: 1,
        );
        self::assertFalse($epochConflict['ok']);
        self::assertSame('policy_epoch_conflict', $epochConflict['reason']);
        self::assertSame([], $epochConflict['parts']);

        $basisConflict = ReservePlanner::plan(
            self::METER, 'token', '200', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balancesAfterA, $grantsAfterA, $bindingWindows, 'basis:M2',
            expectedBasisKey: 'basis:M1',
        );
        self::assertFalse($basisConflict['ok']);
        self::assertSame('basis_mismatch', $basisConflict['reason']);
        self::assertSame([], $basisConflict['parts']);
    }

    public function test_boundaries_ancestor_windows_spillover_and_movement_mismatch_detection(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balances = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::FiniteGrants->value, 'granted' => '150', 'held' => '0', 'used' => '0'],
            self::POOL_B => ['pool_id' => self::POOL_B, 'mode' => PoolMode::Capacity->value, 'granted' => '100', 'held' => '20', 'used' => '10'],
        ];
        $grantsByPool = [
            self::POOL_A => [
                ['id' => self::GRANT_1, 'pool_id' => self::POOL_A, 'granted' => '50', 'held' => '0', 'used' => '0', 'expired' => '0', 'expires_at' => '2026-11-15T12:00:00.000000Z'], // expired at exact boundary
                ['id' => self::GRANT_2, 'pool_id' => self::POOL_A, 'granted' => '100', 'held' => '0', 'used' => '0', 'expired' => '0', 'expires_at' => '2026-12-01T00:00:00.000000Z'],
            ],
        ];
        $bindingWindows = [
            self::BINDING_WIN => ['limit' => '200', 'available' => '200', 'binding_ids' => [self::BINDING_ID]],
            self::ANCESTOR_WIN => ['limit' => '160', 'available' => '160', 'binding_ids' => ['ancestor-binding']],
        ];

        $plan = ReservePlanner::plan(
            self::METER, 'token', '150', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A, 2 => self::POOL_B],
            self::BINDING_WIN, [self::BINDING_WIN, self::ANCESTOR_WIN], [self::ANCESTOR_WIN],
            $balances, $grantsByPool, $bindingWindows, 'basis:M1',
        );
        self::assertTrue($plan['ok']);
        self::assertSame('150', $plan['included_max']);
        self::assertSame('0', $plan['billable_max']);
        self::assertCount(2, $plan['parts']);
        self::assertSame(self::GRANT_2, $plan['parts'][0]['grant_id']);
        self::assertSame('100', $plan['parts'][0]['included_max']);
        self::assertSame('primary_included', $plan['parts'][0]['role']);
        self::assertSame(self::POOL_B, $plan['parts'][1]['pool_id']);
        self::assertSame('50', $plan['parts'][1]['included_max']);
        self::assertSame('secondary_topup', $plan['parts'][1]['role']);

        // 2 part movements + 2 residual binding-window movements (50 for primary window + 150 for ancestor window)
        self::assertCount(4, $plan['movements']);

        // Movement mismatch detection catches dropped or altered movements
        $tampered = $plan['movements'];
        array_pop($tampered);
        $diff = ReservePlanner::matchMovements($plan['movements'], $tampered);
        self::assertFalse($diff['matched']);
        self::assertCount(1, $diff['missing_in_persisted']);
        self::assertSame([], $diff['unexpected_in_persisted']);

        // Zero quantity boundary produces valid empty hold
        $zero = ReservePlanner::plan(
            self::METER, 'token', '0', $now, 1, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balances, $grantsByPool, $bindingWindows, 'basis:M1',
        );
        self::assertTrue($zero['ok']);
        self::assertSame('0', $zero['included_max']);
        self::assertSame('0', $zero['billable_max']);
        self::assertSame([], $zero['parts']);
        self::assertSame([], $zero['movements']);
    }

    public function test_balance_version_is_independent_of_random_window_uuids_and_canonicalizes_pg_timestamps(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balances = [
            self::POOL_A => [
                'pool_id' => self::POOL_A,
                'mode' => PoolMode::FiniteGrants->value,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
            ],
        ];
        $grantsIso = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'expires_at' => '2026-12-01T00:00:00.000000Z',
                'voided_at' => null,
            ]],
        ];
        $grantsPgTimestamptz = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'expires_at' => '2026-12-01 00:00:00+00',
                'voided_at' => null,
            ]],
        ];
        $grantsOffsetTimestamptz = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '800',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'expires_at' => '2026-12-01 03:00:00+03',
                'voided_at' => null,
            ]],
        ];

        $unmaterializedWindows = [
            ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];
        $materializedWindowsA = [
            '11111111-1111-4111-8111-111111111111' => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];
        $materializedWindowsB = [
            '22222222-2222-4222-8222-222222222222' => ['limit' => '1000', 'available' => '1000', 'binding_ids' => [self::BINDING_ID]],
        ];

        $unmaterializedConsent = [
            'id' => self::CONSENT_ID,
            'revision' => 1,
            'mode' => 'postpaid',
            'unit' => 'token',
            'billing_route_version' => 'v1',
            'cap_id' => null,
            'cap_available' => '300',
            'cap_limit' => '300',
        ];
        $materializedConsent = [
            'id' => self::CONSENT_ID,
            'revision' => 1,
            'mode' => 'postpaid',
            'unit' => 'token',
            'billing_route_version' => 'v1',
            'cap_id' => '33333333-3333-4333-8333-333333333333',
            'cap_available' => '300',
            'cap_limit' => '300',
        ];

        $preReserveVersion = ReservePlanner::balanceVersion(
            2, self::BINDING_ID, 1, $balances, $grantsIso, $unmaterializedWindows, $unmaterializedConsent,
        );
        $lockedPgVersion = ReservePlanner::balanceVersion(
            2, self::BINDING_ID, 1, $balances, $grantsPgTimestamptz, $materializedWindowsA, $materializedConsent,
        );
        $lockedOffsetVersion = ReservePlanner::balanceVersion(
            2, self::BINDING_ID, 1, $balances, $grantsOffsetTimestamptz, $materializedWindowsB, $materializedConsent,
        );

        self::assertSame($preReserveVersion, $lockedPgVersion);
        self::assertSame($preReserveVersion, $lockedOffsetVersion);

        // Real cap availability change must change the version
        $reducedCapConsent = $materializedConsent;
        $reducedCapConsent['cap_available'] = '100';
        self::assertNotSame(
            $preReserveVersion,
            ReservePlanner::balanceVersion(2, self::BINDING_ID, 1, $balances, $grantsPgTimestamptz, $materializedWindowsA, $reducedCapConsent),
        );

        // Malformed expires_at fails closed (grant is skipped rather than treated as unexpired)
        $malformedGrants = [
            self::POOL_A => [[
                'id' => self::GRANT_1,
                'pool_id' => self::POOL_A,
                'granted' => '1000',
                'held' => '0',
                'used' => '0',
                'expired' => '0',
                'expires_at' => 'not-a-timestamp',
                'voided_at' => null,
            ]],
        ];
        $malformedPlan = ReservePlanner::plan(
            self::METER, 'token', '100', $now, 2, null, self::BINDING_ID, 1, self::POOL_A,
            [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [],
            $balances, $malformedGrants, $materializedWindowsA, 'basis:M1',
        );
        self::assertFalse($malformedPlan['ok']);
        self::assertSame('overage_not_permitted', $malformedPlan['reason']);
        self::assertSame([], $malformedPlan['parts']);
    }

    public function test_invalid_inputs_seats_mode_and_unlimited_overflow_reject(): void
    {
        $now = new DateTimeImmutable('2026-11-15T12:00:00.000000Z');
        $balances = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::FiniteGrants->value, 'granted' => '100', 'held' => '0', 'used' => '0'],
        ];
        $windows = [
            self::BINDING_WIN => ['limit' => '100', 'available' => '100', 'binding_ids' => [self::BINDING_ID]],
        ];

        $badQty = ReservePlanner::plan(self::METER, 'token', '-1', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], $balances, [], $windows, 'b');
        self::assertSame('invalid_quantity', $badQty['reason']);

        $badLimit = ReservePlanner::plan(self::METER, 'token', '10', $now, 1, 'bad', self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], $balances, [], $windows, 'b');
        self::assertSame('invalid_limit', $badLimit['reason']);

        $noPool = ReservePlanner::plan(self::METER, 'token', '10', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], [], [], $windows, 'b');
        self::assertSame('pool_unavailable', $noPool['reason']);

        $seatsBalances = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::Seats->value, 'granted' => '10', 'held' => '0', 'used' => '0'],
        ];
        $seatsPool = ReservePlanner::plan(self::METER, 'token', '10', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], $seatsBalances, [], $windows, 'b');
        self::assertSame('pool_unavailable', $seatsPool['reason']);

        $badWinThrown = false;
        try {
            ReservePlanner::plan(self::METER, 'token', '10', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], $balances, [], [
                self::BINDING_WIN => ['limit' => '100', 'available' => 'not-num', 'binding_ids' => [self::BINDING_ID]],
            ], 'b');
        } catch (\InvalidArgumentException) {
            $badWinThrown = true;
        }
        self::assertTrue($badWinThrown);

        $unlimited = [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::Unlimited->value, 'granted' => null, 'held' => str_repeat('9', 38), 'used' => '0'],
        ];
        $overflow = ReservePlanner::plan(self::METER, 'token', '1', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], $unlimited, [], $windows, 'b');
        self::assertSame('quantity_overflow', $overflow['reason']);

        $unlimitedOk = ReservePlanner::plan(self::METER, 'token', '50', $now, 1, null, self::BINDING_ID, 1, self::POOL_A, [1 => self::POOL_A], self::BINDING_WIN, [self::BINDING_WIN], [], [
            self::POOL_A => ['pool_id' => self::POOL_A, 'mode' => PoolMode::Unlimited->value, 'granted' => null, 'held' => '0', 'used' => '0'],
        ], [], $windows, 'b');
        self::assertTrue($unlimitedOk['ok']);
        self::assertSame('50', $unlimitedOk['included_max']);
    }
}
