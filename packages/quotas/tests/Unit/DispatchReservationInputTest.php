<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Usage\DispatchReservation;

final class DispatchReservationInputTest extends TestCase
{
    private const string SPACE = 'e3200000-0000-4000-8000-000000000001';

    private const string RESERVATION = 'e3200000-0000-4000-8000-000000000099';

    #[TestWith([0, 1, 'attempt-1'])]
    #[TestWith([1, 0, 'attempt-1'])]
    #[TestWith([1, 1, ''])]
    #[TestWith([1, 1, '   '])]
    #[TestWith([1, 1, "\t\n"])]
    #[TestWith([1, 1, "att\x001"])]
    #[TestWith([1, 1, "\xFF"])]
    public function test_input_rejects_invalid_coordinates_and_attempt(int $stateVersion, int $fence, string $attempt): void
    {
        $this->expectException(InvalidArgumentException::class);
        DispatchReservation::input($this->query(), self::RESERVATION, $stateVersion, $fence, $attempt);
    }

    public function test_input_normalizes_uuid_attempt_and_keeps_renew_attempt_null(): void
    {
        $upper = 'AAAAAAAA-BBBB-4CCC-8DDD-EEEEEEEEEEEE';
        $auth = DispatchReservation::input($this->query(), self::RESERVATION, 2, 2, $upper);
        self::assertSame(strtolower($upper), $auth['attempt']);
        self::assertSame('2', $auth['state_version']);
        self::assertSame('2', $auth['fence']);
        self::assertNull($auth['lease_until']);

        $lease = new DateTimeImmutable('2026-12-25T10:00:00.000000Z');
        $renew = DispatchReservation::input($this->query(), self::RESERVATION, 1, 1, leaseUntil: $lease);
        self::assertNull($renew['attempt']);
        self::assertNotNull($renew['lease_until']);
    }

    #[TestWith([false, false, CommandResultCode::Succeeded, ReservationState::Dispatching, false])]
    #[TestWith([true, true, CommandResultCode::Succeeded, ReservationState::Dispatching, false])]
    #[TestWith([true, false, CommandResultCode::Rejected, ReservationState::Dispatching, false])]
    #[TestWith([true, false, CommandResultCode::IdempotencyConflict, ReservationState::Dispatching, false])]
    #[TestWith([true, false, CommandResultCode::Succeeded, ReservationState::Held, false])]
    #[TestWith([true, false, CommandResultCode::Succeeded, ReservationState::PendingReconciliation, false])]
    #[TestWith([true, false, CommandResultCode::Succeeded, ReservationState::Dispatching, true])]
    public function test_reservation_receipt_authorizes_send_only_for_fresh_committed_dispatch(
        bool $committedDispatch,
        bool $replayed,
        CommandResultCode $code,
        ReservationState $state,
        bool $expectedAuthorized,
    ): void {
        $command = new CommandReceipt(
            self::SPACE,
            new Ref('fixture', 'source', 'worker'),
            $state === ReservationState::Held ? DispatchReservation::RENEW : DispatchReservation::AUTHORIZE,
            'op-1',
            str_repeat('a', 64),
            $code,
            $replayed,
            self::RESERVATION,
            [
                'state' => $state->value,
                'snapshot_id' => 'e3200000-0000-4000-8000-000000000055',
                'lease_until' => '2026-12-25T10:01:00.000000Z',
                'fence' => 3,
                'state_version' => 3,
                'attempt' => $state === ReservationState::Held ? null : 'attempt-1',
            ],
            new DateTimeImmutable('2026-12-25T10:00:00.000000Z'),
        );

        $receipt = new ReservationReceipt($command, committedDispatch: $committedDispatch);
        self::assertSame($expectedAuthorized, $receipt->dispatchAuthorized);
    }

    private function query(): AccessQuery
    {
        $subject = new Ref('fixture', 'school', 'A');

        return new AccessQuery(new Ref('fixture', 'space', self::SPACE), $subject, $subject, 'tokens');
    }
}
