<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\GrantTransferPlanner;

final class GrantTransferPlannerTest extends TestCase
{
    private const string SPACE = 'e3100000-0000-4000-8000-000000000001';

    private const string METER = 'e3100000-0000-4000-8000-000000000010';

    private const string OTHER_METER = 'e3100000-0000-4000-8000-000000000011';

    private const string DONOR_POOL = 'e3100000-0000-4000-8000-000000000100';

    private const string RECIPIENT_POOL = 'e3100000-0000-4000-8000-000000000200';

    private const string SINK_POOL = 'e3100000-0000-4000-8000-000000000300';

    private const string FOREIGN_POOL = 'e3100000-0000-4000-8000-000000000999';

    private const string GRANT_NOV = 'e3100000-0000-4000-8000-000000001001';

    private const string GRANT_PERM = 'e3100000-0000-4000-8000-000000001002';

    private const string GRANT_DEC = 'e3100000-0000-4000-8000-000000001003';

    private const string GRANT_FOREIGN = 'e3100000-0000-4000-8000-000000001999';

    public function test_z1_e31_eligibility_with_two_expiries_and_parent_limit_without_sql(): void
    {
        $grants = [
            [
                'id' => self::GRANT_NOV,
                'pool_id' => self::DONOR_POOL,
                'granted' => '100',
                'used' => '0',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => '2026-12-01T00:00:00Z',
            ],
            [
                'id' => self::GRANT_PERM,
                'pool_id' => self::DONOR_POOL,
                'granted' => '40',
                'used' => '0',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => null,
            ],
            [
                'id' => self::GRANT_DEC,
                'pool_id' => self::DONOR_POOL,
                'granted' => '60',
                'used' => '0',
                'starts_at' => '2026-12-01T00:00:00Z',
                'expires_at' => '2027-01-01T00:00:00Z',
            ],
        ];
        $parentLimit = [
            [
                'key' => 'school-month-limit',
                'limit' => '120',
                'held' => '0',
                'used' => '0',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => '2027-01-01T00:00:00Z',
            ],
        ];

        $nov = GrantTransferPlanner::planAvailability($grants, new DateTimeImmutable('2026-11-15T00:00:00Z'), $parentLimit);
        self::assertSame('known', $nov['status']);
        self::assertSame('140', $nov['eligible']);
        self::assertSame('120', $nov['parent_limit']);
        self::assertSame('120', $nov['parent_remaining']);
        self::assertSame('120', $nov['available']);

        $dec = GrantTransferPlanner::planAvailability($grants, new DateTimeImmutable('2026-12-02T00:00:00Z'), $parentLimit);
        self::assertSame('known', $dec['status']);
        self::assertSame('100', $dec['eligible']);
        self::assertSame('120', $dec['parent_limit']);
        self::assertSame('120', $dec['parent_remaining']);
        self::assertSame('100', $dec['available']);

        // Hierarchical ancestor limit tighter than school sublimit wins.
        $nestedLimits = [
            ['key' => 'school-month', 'limit' => '120', 'held' => '10', 'used' => '10'],
            ['key' => 'org-ancestor', 'limit' => '90', 'held' => '15', 'used' => '5'],
        ];
        $capped = GrantTransferPlanner::planAvailability($grants, new DateTimeImmutable('2026-11-15T00:00:00Z'), $nestedLimits);
        self::assertSame('140', $capped['eligible']);
        self::assertSame('90', $capped['parent_limit']);
        self::assertSame('70', $capped['parent_remaining']);
        self::assertSame('70', $capped['available']);

        // Reduced cap below existing commitments clamps parent remaining to 0 without going negative.
        $reduced = GrantTransferPlanner::planAvailability($grants, new DateTimeImmutable('2026-11-15T00:00:00Z'), [
            ['key' => 'reduced-cap', 'limit' => '50', 'held' => '25', 'used' => '55'],
        ]);
        self::assertSame('0', $reduced['parent_remaining']);
        self::assertSame('0', $reduced['available']);
    }

    public function test_z1_e31_transfer_70_25_preserves_expiry_and_is_idempotent(): void
    {
        $at = new DateTimeImmutable('2026-11-20T00:00:00Z');
        $expiry = new DateTimeImmutable('2026-12-01T00:00:00Z');
        $beneficiary = new Ref('acme', 'school', 'school-a');
        $grants = [
            [
                'id' => self::GRANT_NOV,
                'pool_id' => self::DONOR_POOL,
                'granted' => '100',
                'held' => '0',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'priority' => 0,
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => $expiry,
                'created_at' => '2026-11-01T00:00:00Z',
                'agreement_revision' => 'agr-v1',
                'schedule_ref' => 'commerce:schedule:monthly',
                'funding_evidence' => 'commerce:evidence:signed-funding',
            ],
        ];
        $snapshot = $grants;

        $plan = GrantTransferPlanner::planTransfer(
            donorPoolId: self::DONOR_POOL,
            recipientPoolId: self::RECIPIENT_POOL,
            donorPoolMeterId: self::METER,
            recipientPoolMeterId: self::METER,
            donorPoolMode: PoolMode::FiniteGrants->value,
            recipientPoolMode: PoolMode::FiniteGrants->value,
            donorPoolGranted: '100',
            recipientPoolGranted: '0',
            grants: $grants,
            quantity: '30',
            at: $at,
            beneficiary: $beneficiary,
            transferOperation: 'op-transfer-T',
            parentLimits: [['key' => 'parent', 'limit' => '120', 'held' => '0', 'used' => '0']],
            spaceId: self::SPACE,
            sourceRef: 'commerce:source:funding-service',
        );

        // Input array is untouched and repeating produces byte-identical output.
        self::assertSame($snapshot, $grants);
        $replay = GrantTransferPlanner::planTransfer(
            donorPoolId: self::DONOR_POOL,
            recipientPoolId: self::RECIPIENT_POOL,
            donorPoolMeterId: self::METER,
            recipientPoolMeterId: self::METER,
            donorPoolMode: PoolMode::FiniteGrants->value,
            recipientPoolMode: PoolMode::FiniteGrants->value,
            donorPoolGranted: '100',
            recipientPoolGranted: '0',
            grants: $grants,
            quantity: '30',
            at: $at,
            beneficiary: $beneficiary,
            transferOperation: 'op-transfer-T',
            parentLimits: [['key' => 'parent', 'limit' => '120', 'held' => '0', 'used' => '0']],
            spaceId: self::SPACE,
            sourceRef: 'commerce:source:funding-service',
        );
        self::assertSame($plan, $replay);

        self::assertTrue($plan['ok']);
        self::assertNull($plan['reason']);
        self::assertSame('100', $plan['total_pool_granted_before']);
        self::assertSame('100', $plan['total_pool_granted_after']);
        self::assertSame('70', $plan['donor_pool_granted_after']);
        self::assertSame('30', $plan['recipient_pool_granted_after']);
        self::assertSame('0', $plan['movement_delta_sum']);
        self::assertCount(1, $plan['parts']);
        self::assertCount(2, $plan['movements']);

        [$out, $in] = $plan['movements'];
        self::assertSame('transfer_out', $out['kind']);
        self::assertSame(self::DONOR_POOL, $out['pool_id']);
        self::assertSame(self::GRANT_NOV, $out['grant_id']);
        self::assertSame('-30', $out['delta_granted']);
        self::assertSame('transfer_in', $in['kind']);
        self::assertSame(self::RECIPIENT_POOL, $in['pool_id']);
        self::assertSame($plan['parts'][0]['grant_id'], $in['grant_id']);
        self::assertSame('30', $in['delta_granted']);
        self::assertSame($out['transfer_ref'], $in['transfer_ref']);

        // Recipient grant preserves expiry and provenance.
        $child = $plan['recipient_grants'][0];
        self::assertSame('2026-12-01T00:00:00.000000Z', $child['expires_at']);
        self::assertSame('2026-12-01T00:00:00.000000Z', $plan['parts'][0]['expires_at']);
        self::assertSame('commerce:evidence:signed-funding', $child['funding_evidence']);
        self::assertSame('agr-v1', $child['agreement_revision']);
        self::assertSame('commerce:schedule:monthly', $child['schedule_ref']);
        self::assertSame($beneficiary->key(), $child['beneficiary_ref']);

        // Consume 5 from recipient grant -> 70 donor + 25 school = 95 total remaining.
        $consume = GrantTransferPlanner::planTransfer(
            donorPoolId: self::RECIPIENT_POOL,
            recipientPoolId: self::SINK_POOL,
            donorPoolMeterId: self::METER,
            recipientPoolMeterId: self::METER,
            donorPoolMode: PoolMode::FiniteGrants->value,
            recipientPoolMode: PoolMode::FiniteGrants->value,
            donorPoolGranted: $plan['recipient_pool_granted_after'],
            recipientPoolGranted: '0',
            grants: $plan['recipient_grants'],
            quantity: '5',
            at: $at,
            beneficiary: new Ref('acme', 'school', 'sink'),
            transferOperation: 'op-consume-five',
        );
        self::assertTrue($consume['ok']);
        self::assertSame('70', $plan['donor_pool_granted_after']);
        self::assertSame('25', $consume['donor_pool_granted_after']);
        self::assertSame('95', bcadd($plan['donor_pool_granted_after'], $consume['donor_pool_granted_after'], 0));

        // At exact expiry boundary recipient grant has 0 available.
        $atExpiry = GrantTransferPlanner::planAvailability($plan['recipient_grants'], $expiry);
        self::assertSame('0', $atExpiry['available']);
    }

    public function test_split_transfer_is_order_invariant_and_preserves_38_digits(): void
    {
        $at = new DateTimeImmutable('2026-11-20T00:00:00Z');
        $permanent = [
            'id' => self::GRANT_PERM,
            'pool_id' => self::DONOR_POOL,
            'granted' => '90000000000000000000000000000000000000',
            'priority' => 0,
            'starts_at' => '2026-11-01T00:00:00Z',
            'expires_at' => null,
            'created_at' => '2026-11-01T00:00:00Z',
        ];
        $expiring = [
            'id' => self::GRANT_NOV,
            'pool_id' => self::DONOR_POOL,
            'granted' => '2',
            'priority' => 0,
            'starts_at' => '2026-11-01T00:00:00Z',
            'expires_at' => '2026-12-01T02:00:00+02:00',
            'created_at' => '2026-11-02T00:00:00Z',
        ];

        $a = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '90000000000000000000000000000000000002', '0',
            [$permanent, $expiring], '90000000000000000000000000000000000001',
            $at, 'acme:school:school-a', 'op-split',
        );
        $b = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '90000000000000000000000000000000000002', '0',
            [$expiring, $permanent], '90000000000000000000000000000000000001',
            $at, 'acme:school:school-a', 'op-split',
        );

        self::assertSame($a, $b);
        self::assertTrue($a['ok']);
        self::assertSame([self::GRANT_NOV, self::GRANT_PERM], array_column($a['parts'], 'source_grant_id'));
        self::assertSame(['2', '89999999999999999999999999999999999999'], array_column($a['parts'], 'quantity'));
        self::assertSame('2026-12-01T00:00:00.000000Z', $a['recipient_grants'][0]['expires_at']);
        self::assertNull($a['recipient_grants'][1]['expires_at']);
        self::assertCount(4, $a['movements']);
        self::assertSame('0', $a['movement_delta_sum']);
        self::assertSame('1', $a['donor_pool_granted_after']);
        self::assertSame('90000000000000000000000000000000000001', $a['recipient_pool_granted_after']);
    }

    public function test_shortage_parent_limit_and_foreign_pool_give_no_partial_plan_and_retain_previous(): void
    {
        $at = new DateTimeImmutable('2026-11-20T00:00:00Z');
        $previousPlan = ['operation_ref' => 'prev-plan-1', 'donor_pool_granted_after' => '35', 'recipient_pool_granted_after' => '0'];
        $grants = [
            [
                'id' => self::GRANT_NOV,
                'pool_id' => self::DONOR_POOL,
                'granted' => '20',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => '2026-12-01T00:00:00Z',
            ],
            [
                'id' => self::GRANT_PERM,
                'pool_id' => self::DONOR_POOL,
                'granted' => '15',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => null,
            ],
            [
                'id' => self::GRANT_FOREIGN,
                'pool_id' => self::FOREIGN_POOL,
                'granted' => '500',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => null,
            ],
        ];

        // Shortage of second part (20 + 15 = 35 < 40): zero partial parts, previous plan retained.
        $shortage = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '0', $grants, '40', $at, 'acme:school:school-a', 'op-shortage',
            previousPlan: $previousPlan,
        );
        self::assertFalse($shortage['ok']);
        self::assertSame('insufficient_grants', $shortage['reason']);
        self::assertSame([], $shortage['parts']);
        self::assertSame([], $shortage['donor_updates']);
        self::assertSame([], $shortage['recipient_grants']);
        self::assertSame([], $shortage['movements']);
        self::assertSame('35', $shortage['donor_pool_granted_after']);
        self::assertSame('0', $shortage['recipient_pool_granted_after']);
        self::assertTrue($shortage['retained_previous_plan']);
        self::assertSame($previousPlan, $shortage['effective_plan']);

        // Parent limit exceeded (requested 30 > remaining 25).
        $overParent = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '0', $grants, '30', $at, 'acme:school:school-a', 'op-parent',
            parentLimits: [['key' => 'school-month', 'limit' => '40', 'held' => '10', 'used' => '5']],
            previousPlan: $previousPlan,
        );
        self::assertFalse($overParent['ok']);
        self::assertSame('parent_limit_exceeded', $overParent['reason']);
        self::assertSame('25', $overParent['parent_remaining']);
        self::assertSame([], $overParent['movements']);
        self::assertSame($previousPlan, $overParent['effective_plan']);

        // Invalid/missing parent limit fails closed with zero movements.
        $invalidParent = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '0', $grants, '10', $at, 'acme:school:school-a', 'op-parent-null',
            parentLimits: [['key' => 'broken', 'limit' => null]],
            previousPlan: $previousPlan,
        );
        self::assertFalse($invalidParent['ok']);
        self::assertSame('parent_limit_invalid', $invalidParent['reason']);
        self::assertSame([], $invalidParent['movements']);
        self::assertSame($previousPlan, $invalidParent['effective_plan']);

        // Explicit source grant belonging to a foreign pool is rejected with zero movements.
        $foreign = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '0', $grants, '10', $at, 'acme:school:school-a', 'op-foreign',
            sourceGrantIds: [self::GRANT_FOREIGN],
            previousPlan: $previousPlan,
        );
        self::assertFalse($foreign['ok']);
        self::assertSame('source_grant_unavailable', $foreign['reason']);
        self::assertSame([], $foreign['movements']);
        self::assertSame($previousPlan, $foreign['effective_plan']);

        // Incompatible meter & non-finite mode & overflow & same pool.
        $meterMismatch = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::OTHER_METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '0', $grants, '10', $at, 'acme:school:school-a', 'op-meter',
            previousPlan: $previousPlan,
        );
        self::assertSame('transfer_pools_incompatible', $meterMismatch['reason']);
        self::assertSame([], $meterMismatch['movements']);

        $samePool = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::DONOR_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '35', $grants, '10', $at, 'acme:school:school-a', 'op-same',
            previousPlan: $previousPlan,
        );
        self::assertSame('transfer_same_pool', $samePool['reason']);
        self::assertSame([], $samePool['movements']);

        $overflow = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '35', '99999999999999999999999999999999999999', $grants, '1', $at, 'acme:school:school-a', 'op-overflow',
            previousPlan: $previousPlan,
        );
        self::assertSame('quantity_overflow', $overflow['reason']);
        self::assertSame([], $overflow['movements']);
    }

    #[TestWith(['0'])]
    #[TestWith(['-5'])]
    #[TestWith(['01'])]
    #[TestWith(['1e2'])]
    public function test_invalid_or_zero_transfer_quantity_is_rejected_without_movements(string $qty): void
    {
        $result = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '100', '0', [], $qty, new DateTimeImmutable('2026-11-20T00:00:00Z'), 'acme:school:school-a', 'op-bad',
        );
        self::assertFalse($result['ok']);
        self::assertSame('invalid_quantity', $result['reason']);
        self::assertSame([], $result['movements']);
    }

    public function test_z1_e31_replace_is_idempotent_and_rejects_foreign_pool_and_half_pair(): void
    {
        $existing = [
            ['id' => self::GRANT_NOV, 'pool_id' => self::DONOR_POOL],
            ['id' => self::GRANT_FOREIGN, 'pool_id' => self::FOREIGN_POOL],
        ];

        $first = GrantTransferPlanner::planReplacement(
            self::DONOR_POOL, '100', 'acme:school:school-a', 'original', '40',
            self::GRANT_NOV, 'A1', $existing,
        );
        self::assertTrue($first['ok']);
        self::assertFalse($first['replayed']);
        self::assertSame('140', $first['pool_granted_after']);
        self::assertCount(1, $first['movements']);
        self::assertNotNull($first['grant_id']);

        $withReplacement = [
            ...$existing,
            [
                'id' => $first['grant_id'],
                'pool_id' => self::DONOR_POOL,
                'replaced_grant_id' => self::GRANT_NOV,
                'amendment_ref' => 'A1',
                'occurrence_key' => $first['occurrence_key'],
            ],
        ];
        $replay = GrantTransferPlanner::planReplacement(
            self::DONOR_POOL, '140', 'acme:school:school-a', 'separate-delivery', '40',
            self::GRANT_NOV, 'A1', $withReplacement,
        );
        self::assertTrue($replay['ok']);
        self::assertTrue($replay['replayed']);
        self::assertSame($first['grant_id'], $replay['grant_id']);
        self::assertSame('140', $replay['pool_granted_after']);
        self::assertSame([], $replay['movements']);

        // Cross-pool replacement is rejected with zero movements.
        $foreign = GrantTransferPlanner::planReplacement(
            self::RECIPIENT_POOL, '0', 'acme:school:school-a', 'original', '40',
            self::GRANT_NOV, 'A1', $withReplacement,
        );
        self::assertFalse($foreign['ok']);
        self::assertSame('replacement_grant_pool_mismatch', $foreign['reason']);
        self::assertSame('0', $foreign['pool_granted_after']);
        self::assertSame([], $foreign['movements']);

        // Incomplete pair is rejected with zero movements.
        $halfPair = GrantTransferPlanner::planReplacement(
            self::DONOR_POOL, '100', 'acme:school:school-a', 'original', '40',
            self::GRANT_NOV, null, $existing,
        );
        self::assertFalse($halfPair['ok']);
        self::assertSame('invalid_replacement_pair', $halfPair['reason']);
        self::assertSame([], $halfPair['movements']);
    }

    public function test_rollback_parity_with_legacy_inline_depletion_on_same_snapshot(): void
    {
        $at = new DateTimeImmutable('2026-11-20T00:00:00Z');
        $snapshot = [
            [
                'id' => self::GRANT_NOV,
                'pool_id' => self::DONOR_POOL,
                'granted' => '100',
                'held' => '0',
                'used' => '0',
                'expired' => '0',
                'frozen' => '0',
                'priority' => 0,
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => '2026-12-01T00:00:00Z',
                'created_at' => '2026-11-01T00:00:00Z',
            ],
            [
                'id' => self::GRANT_PERM,
                'pool_id' => self::DONOR_POOL,
                'granted' => '40',
                'held' => '10',
                'used' => '5',
                'expired' => '0',
                'frozen' => '0',
                'priority' => 0,
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => null,
                'created_at' => '2026-11-01T00:00:00Z',
            ],
        ];
        $copy = $snapshot;

        // Pre-Q02 inline loop over already-sorted active grants.
        $left = '110';
        $legacyParts = [];
        foreach ($snapshot as $grant) {
            $committed = bcadd(bcadd(bcadd($grant['held'], $grant['used'], 0), $grant['expired'], 0), $grant['frozen'], 0);
            $free = bcsub($grant['granted'], $committed, 0);
            $take = bccomp($left, $free, 0) <= 0 ? $left : $free;
            if ($take !== '0') {
                $legacyParts[] = ['source_grant_id' => $grant['id'], 'quantity' => $take, 'expires_at' => $grant['expires_at']];
                $left = bcsub($left, $take, 0);
            }
            if ($left === '0') {
                break;
            }
        }
        $legacyDonorAfter = bcsub('140', '110', 0);
        $legacyRecipientAfter = bcadd('0', '110', 0);

        $planned = GrantTransferPlanner::planTransfer(
            self::DONOR_POOL, self::RECIPIENT_POOL, self::METER, self::METER,
            PoolMode::FiniteGrants->value, PoolMode::FiniteGrants->value,
            '140', '0', $copy, '110', $at, 'acme:school:school-a', 'op-parity',
        );

        self::assertTrue($planned['ok']);
        self::assertSame($snapshot, $copy);
        self::assertSame($legacyDonorAfter, $planned['donor_pool_granted_after']);
        self::assertSame($legacyRecipientAfter, $planned['recipient_pool_granted_after']);
        self::assertSame(array_column($legacyParts, 'source_grant_id'), array_column($planned['parts'], 'source_grant_id'));
        self::assertSame(array_column($legacyParts, 'quantity'), array_column($planned['parts'], 'quantity'));
        self::assertSame('2026-12-01T00:00:00.000000Z', $planned['parts'][0]['expires_at']);
        self::assertNull($planned['parts'][1]['expires_at']);
    }

    public function test_parent_limit_inactive_and_malformed_dates_fail_closed(): void
    {
        $at = new DateTimeImmutable('2026-11-20T00:00:00Z');
        $grants = [
            [
                'id' => self::GRANT_NOV,
                'pool_id' => self::DONOR_POOL,
                'granted' => '50',
                'starts_at' => '2026-11-01T00:00:00Z',
                'expires_at' => null,
            ],
        ];

        $badLimit = GrantTransferPlanner::planAvailability($grants, $at, [
            ['key' => 'bad-num', 'limit' => 'not-a-number', 'held' => '0', 'used' => '0'],
        ]);
        self::assertSame('parent_limit_invalid', $badLimit['status']);
        self::assertSame('0', $badLimit['available']);

        $badWindow = GrantTransferPlanner::planAvailability($grants, $at, [
            ['key' => 'inverted', 'limit' => '100', 'held' => '0', 'used' => '0', 'starts_at' => '2026-12-01T00:00:00Z', 'expires_at' => '2026-11-01T00:00:00Z'],
        ]);
        self::assertSame('parent_limit_invalid', $badWindow['status']);
        self::assertSame('parent_limit_invalid', $badWindow['reason']);

        $inactiveWindow = GrantTransferPlanner::planAvailability($grants, $at, [
            ['key' => 'future', 'limit' => '100', 'held' => '0', 'used' => '0', 'starts_at' => '2026-12-01T00:00:00Z', 'expires_at' => '2027-01-01T00:00:00Z'],
        ]);
        self::assertSame('parent_limit_invalid', $inactiveWindow['status']);
        self::assertSame('parent_limit_inactive', $inactiveWindow['reason']);

        $sourceUnavailable = GrantTransferPlanner::planAvailability(null, $at);
        self::assertSame('source_unavailable', $sourceUnavailable['status']);
        self::assertSame('0', $sourceUnavailable['eligible']);
        self::assertSame('0', $sourceUnavailable['available']);
    }
}
