<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Usage\CorrectionPlanner;

final class CorrectionPlannerTest extends TestCase
{
    private const string HEAD_ID = '11111111-1111-4111-8111-111111111111';

    private const string SNAPSHOT_ID = '22222222-2222-4222-8222-222222222222';

    private const string METER_ID = '33333333-3333-4333-8333-333333333333';

    private const string WINDOW_ID = '44444444-4444-4444-8444-444444444444';

    private const string PART_INC_ID = '55555555-5555-4555-8555-555555555551';

    private const string PART_BILL_ID = '55555555-5555-4555-8555-555555555552';

    private const string POOL_ID = '66666666-6666-4666-8666-666666666666';

    private const string GRANT_ID = '77777777-7777-4777-8777-777777777777';

    private const string BINDING_CHILD_ID = '88888888-8888-4888-8888-888888888881';

    private const string BINDING_PARENT_ID = '88888888-8888-4888-8888-888888888882';

    private const string CONSENT_WIN_ID = '99999999-9999-4999-8999-999999999999';

    private const string HEAD_DIGEST = 'aaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaaa';

    private const string PAYER_M1 = '{"external_id":"M1","kind":"payer"}';

    private const string BASIS_M1 = '{"external_id":"M1","kind":"basis"}';

    public function test_plans_z5_replace_450_at_original_payer_m1_without_db(): void
    {
        $plan = CorrectionPlanner::plan(
            '450',
            2,
            true,
            self::HEAD_DIGEST,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'),
            new DateTimeImmutable('2026-01-10T00:05:00Z'),
            new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(),
            $this->snapshot(),
            $this->parts(),
            $this->prior(),
        );

        self::assertTrue($plan['ok']);
        self::assertNull($plan['reason']);
        self::assertSame('200', $plan['included']);
        self::assertSame('250', $plan['billable']);
        self::assertSame('0', $plan['unresolved']);
        self::assertSame('-50', $plan['billable_delta']);
        self::assertSame('0', $plan['restored_included']);
        self::assertSame('250', $plan['export_quantity']);
        self::assertSame(1, $plan['new_billable_lines']);
        self::assertSame(self::PAYER_M1, $plan['payer_ref']);
        self::assertSame(self::BASIS_M1, $plan['original_basis_ref']);
        self::assertNotNull($plan['outbox']);
        self::assertSame('250', $plan['outbox']['quantity']);
        self::assertSame('-50', $plan['outbox']['billable_delta']);
        self::assertFalse($plan['outbox']['explicit_zero']);
        self::assertCount(1, $plan['movements']);
        self::assertSame('correct', $plan['movements'][0]['kind']);
        self::assertSame(self::CONSENT_WIN_ID, $plan['movements'][0]['consent_window_id']);
        self::assertSame('-50', $plan['movements'][0]['cap_used_delta']);
        self::assertSame('0', $plan['movements'][0]['delta_used']);
    }

    public function test_plans_z5_replace_150_with_restored_included_and_explicit_zero(): void
    {
        $plan = CorrectionPlanner::plan(
            '150',
            2,
            true,
            self::HEAD_DIGEST,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'),
            new DateTimeImmutable('2026-01-10T00:05:00Z'),
            new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(),
            $this->snapshot(),
            $this->parts(),
            $this->prior(),
        );

        self::assertTrue($plan['ok']);
        self::assertSame('150', $plan['included']);
        self::assertSame('0', $plan['billable']);
        self::assertSame('0', $plan['unresolved']);
        self::assertSame('-300', $plan['billable_delta']);
        self::assertSame('50', $plan['restored_included']);
        self::assertSame('0', $plan['export_quantity']);
        self::assertSame(1, $plan['new_billable_lines']);
        self::assertNotNull($plan['outbox']);
        self::assertSame('0', $plan['outbox']['quantity']);
        self::assertSame('-300', $plan['outbox']['billable_delta']);
        self::assertTrue($plan['outbox']['explicit_zero']);
        self::assertCount(2, $plan['movements']);

        $match = CorrectionPlanner::matchMovements($plan['movements'], [
            [
                'kind' => 'correct',
                'pool_id' => self::POOL_ID,
                'grant_id' => self::GRANT_ID,
                'binding_window_id' => self::BINDING_CHILD_ID,
                'consent_window_id' => null,
                'delta_held' => '0',
                'delta_used' => '-50',
                'delta_expired' => '0',
                'cap_held_delta' => '0',
                'cap_used_delta' => '0',
                'limit_held_delta' => '0',
                'limit_used_delta' => '-50',
            ],
            [
                'kind' => 'correct',
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => self::CONSENT_WIN_ID,
                'delta_held' => '0',
                'delta_used' => '0',
                'delta_expired' => '0',
                'cap_held_delta' => '0',
                'cap_used_delta' => '-300',
                'limit_held_delta' => '0',
                'limit_used_delta' => '0',
            ],
        ]);
        self::assertTrue($match['matched']);
        self::assertSame(2, $match['planned_count']);
        self::assertSame(2, $match['persisted_count']);
    }

    public function test_plans_boundary_quantities_zero_unchanged_and_above_max(): void
    {
        $at = new DateTimeImmutable('2026-01-11T00:00:00Z');
        $from = new DateTimeImmutable('2026-01-10T00:00:00Z');
        $until = new DateTimeImmutable('2026-01-10T00:05:00Z');

        $zero = CorrectionPlanner::plan('0', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $from, $until, $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertTrue($zero['ok']);
        self::assertSame('0', $zero['included']);
        self::assertSame('0', $zero['billable']);
        self::assertSame('200', $zero['restored_included']);
        self::assertSame('-300', $zero['billable_delta']);
        self::assertSame('0', $zero['export_quantity']);
        self::assertTrue($zero['outbox']['explicit_zero'] ?? false);
        self::assertCount(2, $zero['movements']);

        $same = CorrectionPlanner::plan('500', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $from, $until, $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertTrue($same['ok']);
        self::assertSame('200', $same['included']);
        self::assertSame('300', $same['billable']);
        self::assertSame('0', $same['billable_delta']);
        self::assertNull($same['export_quantity']);
        self::assertSame(0, $same['new_billable_lines']);
        self::assertNull($same['outbox']);
        self::assertSame([], $same['movements']);

        $over = CorrectionPlanner::plan('540', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $from, $until, $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertTrue($over['ok']);
        self::assertSame('200', $over['included']);
        self::assertSame('300', $over['billable']);
        self::assertSame('40', $over['unresolved']);
        self::assertSame('above_original_maximum', $over['reason']);
        self::assertNull($over['outbox']);
        self::assertSame([], $over['movements']);
    }

    public function test_rejects_version_conflict_without_partial_plan_and_retains_previous(): void
    {
        $previousPlan = ['tag' => 'previous-safe-plan'];
        $version = CorrectionPlanner::correctionVersion(
            self::HEAD_ID,
            1,
            self::HEAD_DIGEST,
            self::SNAPSHOT_ID,
            $this->parts(),
            $this->prior(),
        );
        $staleVersion = str_repeat('0', 64);
        self::assertNotSame($version, $staleVersion);

        $plan = CorrectionPlanner::plan(
            '450',
            2,
            true,
            self::HEAD_DIGEST,
            'work-B',
            'attempt-B',
            self::METER_ID,
            'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'),
            new DateTimeImmutable('2026-01-10T00:05:00Z'),
            new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(),
            $this->snapshot(),
            $this->parts(),
            $this->prior(),
            expectedCorrectionVersion: $staleVersion,
            previousPlan: $previousPlan,
        );

        self::assertFalse($plan['ok']);
        self::assertSame('version_conflict', $plan['reason']);
        self::assertSame($version, $plan['correction_version']);
        self::assertSame([], $plan['allocations']);
        self::assertSame([], $plan['movements']);
        self::assertNull($plan['outbox']);
        self::assertTrue($plan['retained_previous_plan']);
        self::assertSame($previousPlan, $plan['effective_plan']);

        $revConflict = CorrectionPlanner::plan(
            '450', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $this->parts(), $this->prior(),
            expectedHeadRevision: 2,
        );
        self::assertFalse($revConflict['ok']);
        self::assertSame('version_conflict', $revConflict['reason']);

        $digestConflict = CorrectionPlanner::plan(
            '450', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $this->parts(), $this->prior(),
            expectedHeadDigest: str_repeat('b', 64),
        );
        self::assertFalse($digestConflict['ok']);
        self::assertSame('version_conflict', $digestConflict['reason']);
    }

    public function test_normalizes_uppercase_uuids_and_ancestor_binding_windows(): void
    {
        $upperHead = [
            'id' => strtoupper(self::HEAD_ID),
            'revision' => 1,
            'digest' => self::HEAD_DIGEST,
            'work_ref' => 'work-B',
            'attempt_ref' => 'attempt-B',
            'snapshot_id' => strtoupper(self::SNAPSHOT_ID),
        ];
        $upperSnapshot = $this->snapshot([
            'id' => strtoupper(self::SNAPSHOT_ID),
            'meter_id' => strtoupper(self::METER_ID),
            'binding_windows' => [strtoupper(self::BINDING_PARENT_ID), strtoupper(self::BINDING_CHILD_ID)],
        ]);
        $upperParts = [
            [
                'id' => strtoupper(self::PART_INC_ID),
                'pool_id' => strtoupper(self::POOL_ID),
                'grant_id' => strtoupper(self::GRANT_ID),
                'binding_window_id' => strtoupper(self::BINDING_CHILD_ID),
                'consent_window_id' => null,
                'included_max' => '200',
                'billable_max' => '0',
                'pool_granted' => '1000',
                'pool_mode' => 'grant',
                'pool_held' => '0',
                'pool_used' => '1000',
                'grant_free' => '0',
            ],
            [
                'id' => strtoupper(self::PART_BILL_ID),
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => strtoupper(self::CONSENT_WIN_ID),
                'included_max' => '0',
                'billable_max' => '300',
                'consent_cap_minor' => '300',
                'consent_held' => '0',
                'consent_used' => '300',
            ],
        ];
        $upperPrior = [
            strtoupper(self::PART_INC_ID) => '200',
            strtoupper(self::PART_BILL_ID) => '300',
        ];

        $lowerVersion = CorrectionPlanner::correctionVersion(
            self::HEAD_ID,
            1,
            self::HEAD_DIGEST,
            self::SNAPSHOT_ID,
            $this->parts(),
            $this->prior(),
        );
        $upperVersion = CorrectionPlanner::correctionVersion(
            strtoupper(self::HEAD_ID),
            1,
            self::HEAD_DIGEST,
            strtoupper(self::SNAPSHOT_ID),
            $upperParts,
            $upperPrior,
        );
        self::assertSame($lowerVersion, $upperVersion);

        $plan = CorrectionPlanner::plan(
            '150',
            2,
            true,
            self::HEAD_DIGEST,
            'work-B',
            'attempt-B',
            strtoupper(self::METER_ID),
            'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'),
            new DateTimeImmutable('2026-01-10T00:05:00Z'),
            new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $upperHead,
            $upperSnapshot,
            $upperParts,
            $upperPrior,
            expectedCorrectionVersion: $lowerVersion,
            factSnapshotId: strtoupper(self::SNAPSHOT_ID),
        );

        self::assertTrue($plan['ok']);
        self::assertCount(3, $plan['movements']);
        $parentMoves = array_values(array_filter(
            $plan['movements'],
            static fn (array $m): bool => $m['binding_window_id'] === self::BINDING_PARENT_ID,
        ));
        self::assertCount(1, $parentMoves);
        self::assertSame('-50', $parentMoves[0]['limit_used_delta']);
    }

    public function test_marks_expired_delta_on_closed_grant_and_rejects_invalid_inputs(): void
    {
        $parts = $this->parts();
        $parts[0]['grant_voided_at'] = '2026-01-10T12:00:00Z';

        $closedPlan = CorrectionPlanner::plan(
            '150', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $parts, $this->prior(),
        );
        self::assertTrue($closedPlan['ok']);
        self::assertSame('-50', $closedPlan['movements'][0]['delta_used']);
        self::assertSame('50', $closedPlan['movements'][0]['delta_expired']);

        $parts[0]['grant_voided_at'] = 'not-a-timestamp';
        $badTimestamp = CorrectionPlanner::plan(
            '150', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $parts, $this->prior(),
        );
        self::assertFalse($badTimestamp['ok']);
        self::assertSame('invalid_grant_timestamp', $badTimestamp['reason']);

        $nonFinal = CorrectionPlanner::plan(
            '450', 2, false, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $this->parts(), $this->prior(),
        );
        self::assertFalse($nonFinal['ok']);
        self::assertSame('fact_not_final', $nonFinal['reason']);

        $gap = CorrectionPlanner::plan(
            '450', 3, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $this->parts(), $this->prior(),
        );
        self::assertFalse($gap['ok']);
        self::assertSame('predecessor_expected', $gap['reason']);

        $badDigest = CorrectionPlanner::plan(
            '450', 2, true, str_repeat('f', 64), 'work-B', 'attempt-B', self::METER_ID, 'token',
            new DateTimeImmutable('2026-01-10T00:00:00Z'), new DateTimeImmutable('2026-01-10T00:05:00Z'), new DateTimeImmutable('2026-01-11T00:00:00Z'),
            $this->head(), $this->snapshot(), $this->parts(), $this->prior(),
        );
        self::assertFalse($badDigest['ok']);
        self::assertSame('conflict', $badDigest['reason']);

        $mismatch = CorrectionPlanner::matchMovements($closedPlan['movements'], []);
        self::assertFalse($mismatch['matched']);
        self::assertCount(2, $mismatch['missing_in_persisted']);
        self::assertSame([], $mismatch['unexpected_in_persisted']);
    }

    public function test_rejects_invalid_quantities_windows_and_respects_binding_limits_and_capacity_mode(): void
    {
        $from = new DateTimeImmutable('2026-01-10T00:00:00Z');
        $until = new DateTimeImmutable('2026-01-10T00:05:00Z');
        $at = new DateTimeImmutable('2026-01-11T00:00:00Z');

        $badQty = CorrectionPlanner::plan('-1', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $from, $until, $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertSame('invalid_quantity', $badQty['reason']);

        $badSnapMax = CorrectionPlanner::plan('450', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $from, $until, $at, $this->head(), $this->snapshot(['included_max' => 'bad']), $this->parts(), $this->prior());
        self::assertSame('invalid_snapshot_maximum', $badSnapMax['reason']);

        $inverted = CorrectionPlanner::plan('450', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', $until, $from, $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertSame('conflict', $inverted['reason']);

        $outsideWindow = CorrectionPlanner::plan('450', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token', new DateTimeImmutable('2026-03-01T00:00:00Z'), new DateTimeImmutable('2026-03-01T00:05:00Z'), $at, $this->head(), $this->snapshot(), $this->parts(), $this->prior());
        self::assertSame('conflict', $outsideWindow['reason']);

        $parts = $this->parts();
        $parts[0]['pool_mode'] = 'capacity';
        $parts[0]['pool_granted'] = '250';
        $parts[0]['pool_used'] = '150';
        $parts[0]['pool_held'] = '50';
        $capPlan = CorrectionPlanner::plan(
            '210', 2, true, self::HEAD_DIGEST, 'work-B', 'attempt-B', self::METER_ID, 'token',
            $from, $until, $at, $this->head(), $this->snapshot(), $parts,
            [self::PART_INC_ID => '100', self::PART_BILL_ID => '50'],
            bindingLimits: [self::BINDING_CHILD_ID => ['limit_minor' => '180', 'held' => '0', 'used' => '150']],
        );
        self::assertTrue($capPlan['ok']);
        self::assertSame('130', $capPlan['included']);
    }

    /** @return array{id: string, revision: int, digest: string, work_ref: ?string, attempt_ref: ?string, snapshot_id: string} */
    private function head(): array
    {
        return [
            'id' => self::HEAD_ID,
            'revision' => 1,
            'digest' => self::HEAD_DIGEST,
            'work_ref' => 'work-B',
            'attempt_ref' => 'attempt-B',
            'snapshot_id' => self::SNAPSHOT_ID,
        ];
    }

    /**
     * @param  array<string, mixed>  $overrides
     * @return array{id: string, meter_id: string, unit: string, included_max: string, billable_max: string, period_ref: string, commercial_window_id: ?string, original_basis_ref: ?string, payer_ref: ?string, consent_window_limit: ?string, windows: list<array{id: string, starts_at: string, ends_at: string}>, binding_windows: list<string>}
     */
    private function snapshot(array $overrides = []): array
    {
        /** @var array{id: string, meter_id: string, unit: string, included_max: string, billable_max: string, period_ref: string, commercial_window_id: ?string, original_basis_ref: ?string, payer_ref: ?string, consent_window_limit: ?string, windows: list<array{id: string, starts_at: string, ends_at: string}>, binding_windows: list<string>} */
        return array_replace([
            'id' => self::SNAPSHOT_ID,
            'meter_id' => self::METER_ID,
            'unit' => 'token',
            'included_max' => '200',
            'billable_max' => '300',
            'period_ref' => 'period-1',
            'commercial_window_id' => self::WINDOW_ID,
            'original_basis_ref' => self::BASIS_M1,
            'payer_ref' => self::PAYER_M1,
            'consent_window_limit' => '300',
            'windows' => [
                [
                    'id' => self::WINDOW_ID,
                    'starts_at' => '2026-01-01T00:00:00Z',
                    'ends_at' => '2026-02-01T00:00:00Z',
                ],
            ],
            'binding_windows' => [self::BINDING_CHILD_ID],
        ], $overrides);
    }

    /** @return list<array<string, mixed>> */
    private function parts(): array
    {
        return [
            [
                'id' => self::PART_INC_ID,
                'pool_id' => self::POOL_ID,
                'grant_id' => self::GRANT_ID,
                'binding_window_id' => self::BINDING_CHILD_ID,
                'consent_window_id' => null,
                'included_max' => '200',
                'billable_max' => '0',
                'pool_granted' => '1000',
                'pool_mode' => 'grant',
                'pool_held' => '0',
                'pool_used' => '1000',
                'grant_free' => '0',
                'grant_expires_at' => null,
                'grant_voided_at' => null,
            ],
            [
                'id' => self::PART_BILL_ID,
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => self::CONSENT_WIN_ID,
                'included_max' => '0',
                'billable_max' => '300',
                'consent_cap_minor' => '300',
                'consent_held' => '0',
                'consent_used' => '300',
            ],
        ];
    }

    /** @return array<string, string> */
    private function prior(): array
    {
        return [
            self::PART_INC_ID => '200',
            self::PART_BILL_ID => '300',
        ];
    }
}
