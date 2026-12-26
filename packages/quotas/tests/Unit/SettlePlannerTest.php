<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Enums\AllocationKind;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Usage\SettlePlanner;

final class SettlePlannerTest extends TestCase
{
    private const string RES_ID = '11111111-1111-4111-8111-111111111111';

    private const string SNAP_ID = '22222222-2222-4222-8222-222222222222';

    private const string METER_ID = '33333333-3333-4333-8333-333333333333';

    private const string WIN1_ID = '44444444-4444-4444-8444-444444444444';

    private const string WIN2_ID = '55555555-5555-4555-8555-555555555555';

    private const string POOL_ID = '66666666-6666-4666-8666-666666666666';

    private const string GRANT_ID = '77777777-7777-4777-8777-777777777777';

    private const string BW_ID = '88888888-8888-4888-8888-888888888888';

    private const string ANCESTOR_BW_ID = '99999999-9999-4999-8999-999999999999';

    private const string CW_ID = 'aaaaaaaa-aaaa-4aaa-8aaa-aaaaaaaaaaaa';

    private const string PART1_ID = 'bbbbbbbb-bbbb-4bbb-8bbb-bbbbbbbbbbbb';

    private const string PART2_ID = 'cccccccc-cccc-4ccc-8ccc-cccccccccccc';

    public function test_z4_plans_450_of_500_in_original_window_with_200_included_250_billable_and_50_released(): void
    {
        $reservation = $this->reservation();
        $snapshot = $this->snapshot();
        $parts = $this->parts();

        $version = SettlePlanner::settlementVersion(
            $reservation['id'],
            $reservation['state'],
            $reservation['state_version'],
            $reservation['fence'],
            $reservation['dispatch_attempt'],
            $reservation['snapshot_id'],
            $parts,
        );

        $plan = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            new DateTimeImmutable('2026-11-30T23:55:00.000000+00:00'),
            new DateTimeImmutable('2026-11-30T23:55:01.000000+00:00'),
            new DateTimeImmutable('2026-12-01T00:05:00.000000+00:00'), // next period
            $reservation,
            $snapshot,
            $parts,
            expectedSettlementVersion: $version,
            expectedStateVersion: 2,
            expectedFence: 2,
        );

        self::assertTrue($plan['ok']);
        self::assertNull($plan['reason']);
        self::assertSame($version, $plan['settlement_version']);
        self::assertSame('period-1', $plan['period_ref']);
        self::assertSame('200', $plan['included']);
        self::assertSame('250', $plan['billable']);
        self::assertSame('0', $plan['unresolved']);
        self::assertSame('0', $plan['released_included']);
        self::assertSame('50', $plan['released_billable']);
        self::assertSame('50', $plan['released_total']);
        self::assertSame('250', $plan['export_quantity']);
        self::assertSame(1, $plan['new_billable_lines']);
        self::assertSame([
            'window_id' => self::WIN1_ID,
            'period_ref' => 'period-1',
            'quantity' => '250',
            'export_revision' => '1',
        ], $plan['outbox']);

        self::assertCount(2, $plan['allocations']);
        self::assertSame(AllocationKind::Included, $plan['allocations'][0]['kind']);
        self::assertSame('200', $plan['allocations'][0]['quantity']);
        self::assertSame(AllocationKind::Billable, $plan['allocations'][1]['kind']);
        self::assertSame('250', $plan['allocations'][1]['quantity']);

        self::assertCount(2, $plan['movements']);
        self::assertSame('-200', $plan['movements'][0]['delta_held']);
        self::assertSame('200', $plan['movements'][0]['delta_used']);
        self::assertSame('0', $plan['movements'][0]['delta_expired']);
        self::assertSame('-200', $plan['movements'][0]['limit_held_delta']);
        self::assertSame('200', $plan['movements'][0]['limit_used_delta']);
        self::assertSame('-300', $plan['movements'][1]['cap_held_delta']);
        self::assertSame('250', $plan['movements'][1]['cap_used_delta']);
    }

    public function test_rejects_non_final_intermediate_reading_without_partial_plan(): void
    {
        $previous = ['settlement_version' => 'prev-v1', 'movements' => []];
        $plan = SettlePlanner::plan(
            '300',
            false,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
            previousPlan: $previous,
        );

        self::assertFalse($plan['ok']);
        self::assertSame('fact_not_final', $plan['reason']);
        self::assertSame([], $plan['allocations']);
        self::assertSame([], $plan['movements']);
        self::assertNull($plan['outbox']);
        self::assertTrue($plan['retained_previous_plan']);
        self::assertSame($previous, $plan['effective_plan']);
    }

    public function test_rejects_foreign_attempt_wrong_work_ref_and_fact_in_next_window(): void
    {
        $foreignAttempt = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-foreign',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertFalse($foreignAttempt['ok']);
        self::assertSame('conflict', $foreignAttempt['reason']);
        self::assertSame([], $foreignAttempt['movements']);

        $wrongWork = SettlePlanner::plan(
            '450',
            true,
            'work-other',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertFalse($wrongWork['ok']);
        self::assertSame('conflict', $wrongWork['reason']);

        $outsideOriginalWindow = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-12-01T00:01:00.000000+00:00',
            '2026-12-01T00:01:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertFalse($outsideOriginalWindow['ok']);
        self::assertSame('conflict', $outsideOriginalWindow['reason']);
        self::assertNull($outsideOriginalWindow['outbox']);
    }

    public function test_rejects_version_conflict_without_applying_partial_plan(): void
    {
        $previous = ['settlement_version' => 'retained', 'included' => '0', 'billable' => '0'];

        $badDigest = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
            expectedSettlementVersion: str_repeat('0', 64),
            previousPlan: $previous,
        );
        self::assertFalse($badDigest['ok']);
        self::assertSame('version_conflict', $badDigest['reason']);
        self::assertSame([], $badDigest['movements']);
        self::assertSame([], $badDigest['allocations']);
        self::assertNull($badDigest['outbox']);
        self::assertTrue($badDigest['retained_previous_plan']);
        self::assertSame($previous, $badDigest['effective_plan']);

        $badStateVersion = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
            expectedStateVersion: 1,
            previousPlan: $previous,
        );
        self::assertFalse($badStateVersion['ok']);
        self::assertSame('version_conflict', $badStateVersion['reason']);
        self::assertSame($previous, $badStateVersion['effective_plan']);

        $badFence = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
            expectedFence: 99,
        );
        self::assertFalse($badFence['ok']);
        self::assertSame('version_conflict', $badFence['reason']);
    }

    #[TestWith([ReservationState::Held->value])]
    #[TestWith([ReservationState::Settled->value])]
    #[TestWith([ReservationState::Released->value])]
    #[TestWith([ReservationState::Expired->value])]
    public function test_rejects_non_settleable_reservation_states(string $state): void
    {
        $reservation = $this->reservation(['state' => $state]);
        $plan = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $reservation,
            $this->snapshot(),
            $this->parts(),
        );

        self::assertFalse($plan['ok']);
        self::assertSame('stale', $plan['reason']);
        self::assertSame([], $plan['movements']);
    }

    public function test_allows_pending_reconciliation_and_computes_expired_grant_and_ancestor_binding_window(): void
    {
        $parts = $this->parts();
        $parts[0]['grant_expires_at'] = '2026-12-01T00:00:00.000000+00:00';
        $snapshot = $this->snapshot(['binding_windows' => [self::BW_ID, self::ANCESTOR_BW_ID]]);

        $plan = SettlePlanner::plan(
            '150',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(['state' => ReservationState::PendingReconciliation->value]),
            $snapshot,
            $parts,
        );

        self::assertTrue($plan['ok']);
        self::assertSame('150', $plan['included']);
        self::assertSame('0', $plan['billable']);
        self::assertSame('50', $plan['released_included']);
        self::assertSame('300', $plan['released_billable']);
        self::assertSame('350', $plan['released_total']);
        self::assertNull($plan['outbox']);
        self::assertCount(3, $plan['movements']);
        self::assertSame('50', $plan['movements'][0]['delta_expired']);
        self::assertSame(self::ANCESTOR_BW_ID, $plan['movements'][2]['binding_window_id']);
        self::assertSame('-200', $plan['movements'][2]['limit_held_delta']);
        self::assertSame('150', $plan['movements'][2]['limit_used_delta']);
    }

    #[TestWith(['-1'])]
    #[TestWith(['01'])]
    #[TestWith(['1e3'])]
    #[TestWith(['100000000000000000000000000000000000000'])]
    public function test_rejects_invalid_quantity(string $quantity): void
    {
        $plan = SettlePlanner::plan(
            $quantity,
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );

        self::assertFalse($plan['ok']);
        self::assertSame('invalid_quantity', $plan['reason']);
    }

    public function test_settlement_version_is_deterministic_and_same_window_set_is_strict(): void
    {
        $partsUpper = $this->parts();
        $partsUpper[0]['id'] = strtoupper($partsUpper[0]['id']);
        $partsUpper[0]['pool_id'] = strtoupper((string) $partsUpper[0]['pool_id']);

        $v1 = SettlePlanner::settlementVersion(self::RES_ID, 'dispatching', 2, 2, 'attempt-B', self::SNAP_ID, $this->parts());
        $v2 = SettlePlanner::settlementVersion(strtoupper(self::RES_ID), 'dispatching', 2, 2, 'attempt-B', strtoupper(self::SNAP_ID), $partsUpper);
        $v3 = SettlePlanner::settlementVersion(self::RES_ID, 'dispatching', 3, 2, 'attempt-B', self::SNAP_ID, $this->parts());

        self::assertSame($v1, $v2);
        self::assertNotSame($v1, $v3);

        self::assertTrue(SettlePlanner::sameWindowSet([(object) ['id' => self::WIN2_ID], (object) ['id' => self::WIN1_ID]], [(object) ['id' => self::WIN1_ID], (object) ['id' => self::WIN2_ID]]));
        self::assertFalse(SettlePlanner::sameWindowSet([(object) ['id' => self::WIN2_ID]], [(object) ['id' => self::WIN1_ID]]));
        self::assertFalse(SettlePlanner::sameWindowSet([], []));
    }

    public function test_match_movements_detects_exact_match_and_mismatches(): void
    {
        $plan = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertTrue($plan['ok']);

        $persisted = [
            (object) [
                'kind' => 'settle',
                'pool_id' => self::POOL_ID,
                'grant_id' => self::GRANT_ID,
                'binding_window_id' => self::BW_ID,
                'consent_window_id' => null,
                'delta_held' => '-200',
                'delta_used' => '200',
                'delta_expired' => '0',
                'cap_held_delta' => '0',
                'cap_used_delta' => '0',
                'limit_held_delta' => '-200',
                'limit_used_delta' => '200',
            ],
            (object) [
                'kind' => 'settle',
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => self::CW_ID,
                'delta_held' => '0',
                'delta_used' => '0',
                'delta_expired' => '0',
                'cap_held_delta' => '-300',
                'cap_used_delta' => '250',
                'limit_held_delta' => '0',
                'limit_used_delta' => '0',
            ],
        ];

        $ok = SettlePlanner::matchMovements($plan['movements'], $persisted);
        self::assertTrue($ok['matched']);
        self::assertSame(2, $ok['planned_count']);
        self::assertSame(2, $ok['persisted_count']);

        $tampered = $persisted;
        $tampered[1] = (object) array_replace((array) $tampered[1], ['cap_used_delta' => '300']);
        $mismatch = SettlePlanner::matchMovements($plan['movements'], $tampered);
        self::assertFalse($mismatch['matched']);
        self::assertCount(1, $mismatch['missing_in_persisted']);
        self::assertCount(1, $mismatch['unexpected_in_persisted']);
    }

    public function test_normalizes_uppercase_and_mixed_case_uuids_without_double_counting_binding_window_or_meter_conflict(): void
    {
        $upperBw = strtoupper(self::CW_ID);
        $upperMeter = strtoupper(self::CW_ID);
        $parts = $this->parts();
        $parts[0]['id'] = strtoupper($parts[0]['id']);
        $parts[0]['pool_id'] = strtoupper((string) $parts[0]['pool_id']);
        $parts[0]['grant_id'] = strtoupper((string) $parts[0]['grant_id']);
        $parts[0]['binding_window_id'] = $upperBw;
        $parts[1]['consent_window_id'] = strtoupper((string) $parts[1]['consent_window_id']);

        $reservation = $this->reservation([
            'id' => strtoupper(self::RES_ID),
            'snapshot_id' => strtoupper(self::SNAP_ID),
        ]);
        $snapshot = $this->snapshot([
            'id' => self::SNAP_ID,
            'meter_id' => self::CW_ID,
            'commercial_window_id' => strtoupper(self::WIN1_ID),
            'binding_windows' => [$upperBw],
        ]);

        $plan = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            $upperMeter,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $reservation,
            $snapshot,
            $parts,
            factSnapshotId: strtoupper(self::SNAP_ID),
        );

        self::assertTrue($plan['ok']);
        self::assertSame(self::RES_ID, $plan['reservation_id']);
        self::assertCount(2, $plan['movements']);
        self::assertSame(self::CW_ID, $plan['movements'][0]['binding_window_id']);
        self::assertSame('-200', $plan['movements'][0]['limit_held_delta']);
        self::assertSame('200', $plan['movements'][0]['limit_used_delta']);
        self::assertSame(self::CW_ID, $plan['movements'][1]['consent_window_id']);
        self::assertSame(self::WIN1_ID, $plan['outbox']['window_id'] ?? null);

        $persisted = [
            (object) [
                'kind' => 'settle',
                'pool_id' => self::POOL_ID,
                'grant_id' => self::GRANT_ID,
                'binding_window_id' => self::CW_ID,
                'consent_window_id' => null,
                'delta_held' => '-200',
                'delta_used' => '200',
                'delta_expired' => '0',
                'cap_held_delta' => '0',
                'cap_used_delta' => '0',
                'limit_held_delta' => '-200',
                'limit_used_delta' => '200',
            ],
            (object) [
                'kind' => 'settle',
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => self::CW_ID,
                'delta_held' => '0',
                'delta_used' => '0',
                'delta_expired' => '0',
                'cap_held_delta' => '-300',
                'cap_used_delta' => '250',
                'limit_held_delta' => '0',
                'limit_used_delta' => '0',
            ],
        ];
        self::assertTrue(SettlePlanner::matchMovements($plan['movements'], $persisted)['matched']);
    }

    public function test_boundary_quantities_zero_exact_maximum_and_above_maximum(): void
    {
        $zero = SettlePlanner::plan(
            '0',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertTrue($zero['ok']);
        self::assertSame(['0', '0', '0'], [$zero['included'], $zero['billable'], $zero['unresolved']]);
        self::assertSame(['200', '300', '500'], [$zero['released_included'], $zero['released_billable'], $zero['released_total']]);
        self::assertNull($zero['outbox']);
        self::assertSame([], $zero['allocations']);
        self::assertCount(2, $zero['movements']);

        $exact = SettlePlanner::plan(
            '500',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertTrue($exact['ok']);
        self::assertSame(['200', '300', '0'], [$exact['included'], $exact['billable'], $exact['unresolved']]);
        self::assertSame('0', $exact['released_total']);
        self::assertSame('300', $exact['outbox']['quantity'] ?? null);

        $above = SettlePlanner::plan(
            '550',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
        );
        self::assertTrue($above['ok']);
        self::assertSame('above_original_maximum', $above['reason']);
        self::assertSame(['200', '300', '50'], [$above['included'], $above['billable'], $above['unresolved']]);
        self::assertSame('0', $above['released_total']);
        self::assertSame('300', $above['outbox']['quantity'] ?? null);
        self::assertSame(AllocationKind::Unresolved, $above['allocations'][0]['kind']);
        self::assertSame('50', $above['allocations'][0]['quantity']);
    }

    public function test_rejects_mismatched_fact_snapshot_id_and_invalid_grant_timestamp(): void
    {
        $wrongSnap = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $this->parts(),
            factSnapshotId: self::WIN2_ID,
        );
        self::assertFalse($wrongSnap['ok']);
        self::assertSame('conflict', $wrongSnap['reason']);
        self::assertSame([], $wrongSnap['movements']);

        $parts = $this->parts();
        $parts[0]['grant_expires_at'] = 'not-a-valid-timestamp';
        $badGrant = SettlePlanner::plan(
            '450',
            true,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            '2026-11-30T23:55:00.000000+00:00',
            '2026-11-30T23:55:01.000000+00:00',
            '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(),
            $this->snapshot(),
            $parts,
        );
        self::assertFalse($badGrant['ok']);
        self::assertSame('invalid_grant_timestamp', $badGrant['reason']);
        self::assertSame([], $badGrant['movements']);
    }

    public function test_rejects_invalid_snapshot_maximum_and_inverted_fact_interval(): void
    {
        $badSnap = SettlePlanner::plan(
            '450', true, 'work-B', 'attempt-B', self::METER_ID, 'token',
            '2026-11-30T23:55:00.000000+00:00', '2026-11-30T23:55:01.000000+00:00', '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(), $this->snapshot(['included_max' => 'bad']), $this->parts(),
        );
        self::assertFalse($badSnap['ok']);
        self::assertSame('invalid_snapshot_maximum', $badSnap['reason']);

        $inverted = SettlePlanner::plan(
            '450', true, 'work-B', 'attempt-B', self::METER_ID, 'token',
            '2026-11-30T23:56:00.000000+00:00', '2026-11-30T23:55:00.000000+00:00', '2026-12-01T00:05:00.000000+00:00',
            $this->reservation(), $this->snapshot(), $this->parts(),
        );
        self::assertFalse($inverted['ok']);
        self::assertSame('conflict', $inverted['reason']);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{id: string, work_ref: ?string, state: string, state_version: int, fence: int, dispatch_attempt: ?string, snapshot_id: string}
     */
    private function reservation(array $overrides = []): array
    {
        return array_replace([
            'id' => self::RES_ID,
            'work_ref' => 'work-B',
            'state' => ReservationState::Dispatching->value,
            'state_version' => 2,
            'fence' => 2,
            'dispatch_attempt' => 'attempt-B',
            'snapshot_id' => self::SNAP_ID,
        ], $overrides);
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{id: string, meter_id: string, unit: string, included_max: string, billable_max: string, period_ref: string, commercial_window_id: ?string, windows: list<array{id: string, starts_at: string, ends_at: string, period_ref: string}>, binding_windows: list<string>}
     */
    private function snapshot(array $overrides = []): array
    {
        return array_replace([
            'id' => self::SNAP_ID,
            'meter_id' => self::METER_ID,
            'unit' => 'token',
            'included_max' => '200',
            'billable_max' => '300',
            'period_ref' => 'period-1',
            'commercial_window_id' => self::WIN1_ID,
            'windows' => [
                [
                    'id' => self::WIN1_ID,
                    'starts_at' => '2026-11-01T00:00:00.000000+00:00',
                    'ends_at' => '2026-12-01T00:00:00.000000+00:00',
                    'period_ref' => 'period-1',
                ],
            ],
            'binding_windows' => [self::BW_ID],
        ], $overrides);
    }

    /**
     * @return list<array{id: string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: string, billable_max: string, grant_expires_at: ?string, grant_voided_at: ?string}>
     */
    private function parts(): array
    {
        return [
            [
                'id' => self::PART1_ID,
                'pool_id' => self::POOL_ID,
                'grant_id' => self::GRANT_ID,
                'binding_window_id' => self::BW_ID,
                'consent_window_id' => null,
                'included_max' => '200',
                'billable_max' => '0',
                'grant_expires_at' => null,
                'grant_voided_at' => null,
            ],
            [
                'id' => self::PART2_ID,
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => self::CW_ID,
                'included_max' => '0',
                'billable_max' => '300',
                'grant_expires_at' => null,
                'grant_voided_at' => null,
            ],
        ];
    }
}
