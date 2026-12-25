<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Quotas\Funding\GrantLedger;

final class FiniteGrantS02cTest extends TestCase
{
    public function test_y2_finite_grant_boundaries_before_at_and_after_expiry(): void
    {
        $startsAt = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-04-15T11:00:00Z');

        // Before start boundary (exclusive left outside [$startsAt, $expiresAt)).
        $beforeStart = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T09:59:59.999999Z'), $startsAt, $expiresAt);
        self::assertSame('not_started', $beforeStart['status']);
        self::assertTrue($beforeStart['valid']);
        self::assertFalse($beforeStart['active']);
        self::assertFalse($beforeStart['unlimited']);
        self::assertSame('0', $beforeStart['available']);
        self::assertSame('grant_not_started', $beforeStart['reason']);

        // Inclusive left boundary: available = 5 - 3 = 2.
        $atStart = GrantLedger::remainingPure('5', '3', $startsAt, $startsAt, $expiresAt);
        self::assertSame('active', $atStart['status']);
        self::assertTrue($atStart['valid']);
        self::assertTrue($atStart['active']);
        self::assertFalse($atStart['unlimited']);
        self::assertSame('2', $atStart['available']);
        self::assertNull($atStart['reason']);

        // Just before exclusive right boundary (microsecond precision).
        $beforeEnd = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T10:59:59.999999Z'), $startsAt, $expiresAt);
        self::assertSame('active', $beforeEnd['status']);
        self::assertTrue($beforeEnd['active']);
        self::assertFalse($beforeEnd['unlimited']);
        self::assertSame('2', $beforeEnd['available']);

        // Exact exclusive right boundary: available = 0.
        $atEnd = GrantLedger::remainingPure('5', '3', $expiresAt, $startsAt, $expiresAt);
        self::assertSame('expired', $atEnd['status']);
        self::assertTrue($atEnd['valid']);
        self::assertFalse($atEnd['active']);
        self::assertFalse($atEnd['unlimited']);
        self::assertSame('0', $atEnd['available']);
        self::assertSame('grant_expired', $atEnd['reason']);

        // After expiry boundary: available = 0.
        $afterEnd = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T11:00:00.000001Z'), $startsAt, $expiresAt);
        self::assertSame('expired', $afterEnd['status']);
        self::assertFalse($afterEnd['active']);
        self::assertFalse($afterEnd['unlimited']);
        self::assertSame('0', $afterEnd['available']);

        // Equivalent instant in a different timezone honors the exact UTC boundary.
        $tzBefore = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T12:59:59+02:00'), $startsAt, $expiresAt);
        $tzAt = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T13:00:00+02:00'), $startsAt, $expiresAt);
        self::assertSame('2', $tzBefore['available']);
        self::assertSame('0', $tzAt['available']);

        // Repeating historical boundary evaluation preserves used and term unchanged.
        $replay = GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T10:30:00Z'), $startsAt, $expiresAt);
        self::assertSame('2', $replay['available']);
        self::assertSame('5', $replay['granted']);
        self::assertSame('3', $replay['used']);
        self::assertSame($atStart['starts_at'], $replay['starts_at']);
        self::assertSame($atStart['expires_at'], $replay['expires_at']);
    }

    #[TestWith(['-5', '3', '0', '0', '0'])]
    #[TestWith(['5', '-3', '0', '0', '0'])]
    #[TestWith(['5', '3', '-1', '0', '0'])]
    #[TestWith(['5', '3', '0', '-1', '0'])]
    #[TestWith(['5', '3', '0', '0', '-1'])]
    #[TestWith(['', '3', '0', '0', '0'])]
    #[TestWith(['00', '3', '0', '0', '0'])]
    #[TestWith(['+5', '3', '0', '0', '0'])]
    #[TestWith(['5.0', '3', '0', '0', '0'])]
    #[TestWith(['1e2', '3', '0', '0', '0'])]
    #[TestWith(["5\n", '3', '0', '0', '0'])]
    #[TestWith(['100000000000000000000000000000000000000', '0', '0', '0', '0'])]
    public function test_invalid_or_negative_quantity_fails_closed_without_becoming_unlimited(
        string $granted,
        string $used,
        string $held,
        string $expired,
        string $frozen,
    ): void {
        $startsAt = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-04-15T11:00:00Z');
        $at = new DateTimeImmutable('2026-04-15T10:30:00Z');

        $result = GrantLedger::remainingPure($granted, $used, $at, $startsAt, $expiresAt, $held, $expired, $frozen);
        self::assertSame('invalid_quantity', $result['status']);
        self::assertFalse($result['valid']);
        self::assertFalse($result['active']);
        self::assertFalse($result['unlimited']);
        self::assertSame('0', $result['available']);
        self::assertSame('grant_quantity_invalid', $result['reason']);
    }

    #[TestWith([null, '3', '0', '0', '0'])]
    #[TestWith(['5', null, '0', '0', '0'])]
    #[TestWith(['5', '3', null, '0', '0'])]
    #[TestWith(['5', '3', '0', null, '0'])]
    #[TestWith(['5', '3', '0', '0', null])]
    public function test_missing_quantity_fails_closed_without_becoming_unlimited(
        ?string $granted,
        ?string $used,
        ?string $held,
        ?string $expired,
        ?string $frozen,
    ): void {
        $startsAt = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-04-15T11:00:00Z');
        $at = new DateTimeImmutable('2026-04-15T10:30:00Z');

        $result = GrantLedger::remainingPure($granted, $used, $at, $startsAt, $expiresAt, $held, $expired, $frozen);
        self::assertSame('missing_basis', $result['status']);
        self::assertFalse($result['valid']);
        self::assertFalse($result['active']);
        self::assertFalse($result['unlimited']);
        self::assertSame('0', $result['available']);
        self::assertSame('grant_quantity_missing', $result['reason']);
    }

    public function test_over_consumed_voided_invalid_term_and_missing_expiry_rules(): void
    {
        $startsAt = new DateTimeImmutable('2026-04-15T10:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-04-15T11:00:00Z');
        $at = new DateTimeImmutable('2026-04-15T10:30:00Z');

        $overConsumed = GrantLedger::remainingPure('5', '6', $at, $startsAt, $expiresAt);
        self::assertSame('over_consumed', $overConsumed['status']);
        self::assertFalse($overConsumed['valid']);
        self::assertFalse($overConsumed['active']);
        self::assertFalse($overConsumed['unlimited']);
        self::assertSame('0', $overConsumed['available']);

        $overCommitted = GrantLedger::remainingPure('5', '3', $at, $startsAt, $expiresAt, held: '2', frozen: '1');
        self::assertSame('over_consumed', $overCommitted['status']);
        self::assertSame('0', $overCommitted['available']);

        $missingStart = GrantLedger::remainingPure('5', '3', $at, null, $expiresAt);
        self::assertSame('missing_basis', $missingStart['status']);
        self::assertSame('grant_start_missing', $missingStart['reason']);
        self::assertSame('0', $missingStart['available']);
        self::assertFalse($missingStart['unlimited']);

        $emptyTerm = GrantLedger::remainingPure('5', '3', $at, $startsAt, $startsAt);
        self::assertSame('invalid_term', $emptyTerm['status']);
        self::assertSame('0', $emptyTerm['available']);

        $reversedTerm = GrantLedger::remainingPure('5', '3', $at, $expiresAt, $startsAt);
        self::assertSame('invalid_term', $reversedTerm['status']);
        self::assertSame('0', $reversedTerm['available']);

        $voidedAt = new DateTimeImmutable('2026-04-15T10:30:00Z');
        self::assertSame('2', GrantLedger::remainingPure('5', '3', new DateTimeImmutable('2026-04-15T10:29:59.999999Z'), $startsAt, $expiresAt, voidedAt: $voidedAt)['available']);
        $voided = GrantLedger::remainingPure('5', '3', $voidedAt, $startsAt, $expiresAt, voidedAt: $voidedAt);
        self::assertSame('voided', $voided['status']);
        self::assertFalse($voided['active']);
        self::assertSame('0', $voided['available']);

        // Permanent finite grant stays quantity-bounded unless requireExpiry=true.
        $permanent = GrantLedger::remainingPure('5', '3', $at, $startsAt, null);
        self::assertSame('active', $permanent['status']);
        self::assertFalse($permanent['unlimited']);
        self::assertSame('2', $permanent['available']);
        self::assertNull($permanent['expires_at']);

        $missingExpiry = GrantLedger::remainingPure('5', '3', $at, $startsAt, null, requireExpiry: true);
        self::assertSame('missing_basis', $missingExpiry['status']);
        self::assertSame('grant_expiry_missing', $missingExpiry['reason']);
        self::assertFalse($missingExpiry['unlimited']);
        self::assertSame('0', $missingExpiry['available']);

        // Exact 38-digit precision preserved without float rounding.
        $large = GrantLedger::remainingPure(
            '99999999999999999999999999999999999999',
            '99999999999999999999999999999999999997',
            $at,
            $startsAt,
            $expiresAt,
        );
        self::assertSame('2', $large['available']);
        self::assertFalse($large['unlimited']);
    }

    public function test_pool_remaining_excludes_expired_voided_and_invalid_grants_and_handles_missing_source(): void
    {
        $startsAt = '2026-04-15T10:00:00Z';
        $expiresAt = '2026-04-15T11:00:00Z';

        $missingSource = GrantLedger::poolRemainingPure(null, new DateTimeImmutable('2026-04-15T10:30:00Z'));
        self::assertSame('source_unavailable', $missingSource['status']);
        self::assertFalse($missingSource['unlimited']);
        self::assertSame('0', $missingSource['available']);
        self::assertSame('grant_source_unavailable', $missingSource['reason']);

        $grants = [
            ['id' => 'valid-2', 'granted' => '5', 'used' => '3', 'starts_at' => $startsAt, 'expires_at' => $expiresAt],
            ['id' => 'expired-100', 'granted' => '100', 'used' => '0', 'starts_at' => '2026-04-15T08:00:00Z', 'expires_at' => '2026-04-15T10:00:00Z'],
            ['id' => 'voided-50', 'granted' => '50', 'used' => '0', 'starts_at' => $startsAt, 'expires_at' => $expiresAt, 'voided_at' => '2026-04-15T10:15:00Z'],
            ['id' => 'future-25', 'granted' => '25', 'used' => '0', 'starts_at' => '2026-04-15T12:00:00Z', 'expires_at' => '2026-04-15T13:00:00Z'],
            ['id' => 'negative', 'granted' => '-10', 'used' => '0', 'starts_at' => $startsAt, 'expires_at' => $expiresAt],
            ['id' => 'missing-qty', 'granted' => null, 'used' => '0', 'starts_at' => $startsAt, 'expires_at' => $expiresAt],
            ['id' => 'over-consumed', 'granted' => '5', 'used' => '9', 'starts_at' => $startsAt, 'expires_at' => $expiresAt],
            ['id' => 'bad-date', 'granted' => '10', 'used' => '0', 'starts_at' => 'not-a-date', 'expires_at' => $expiresAt],
        ];

        $beforeExpiry = GrantLedger::poolRemainingPure($grants, new DateTimeImmutable('2026-04-15T10:59:59Z'));
        self::assertSame('known', $beforeExpiry['status']);
        self::assertFalse($beforeExpiry['unlimited']);
        self::assertSame('2', $beforeExpiry['available']);
        self::assertSame(1, $beforeExpiry['active_count']);
        self::assertSame(3, $beforeExpiry['inactive_count']);
        self::assertSame(4, $beforeExpiry['invalid_count']);

        $atExpiry = GrantLedger::poolRemainingPure($grants, new DateTimeImmutable('2026-04-15T11:00:00Z'));
        self::assertSame('known', $atExpiry['status']);
        self::assertFalse($atExpiry['unlimited']);
        self::assertSame('0', $atExpiry['available']);
        self::assertSame(0, $atExpiry['active_count']);
        self::assertSame(4, $atExpiry['inactive_count']);
        self::assertSame(4, $atExpiry['invalid_count']);
    }
}
