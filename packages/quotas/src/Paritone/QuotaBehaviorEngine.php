<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Paritone;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Tariffler\Quotas\Enums\ReservationState;

/** Deterministic Paritone v1 behavioral engine for Tariffler quota flows. */
final class QuotaBehaviorEngine
{
    /**
     * @param  array<string, mixed>  $scenario
     * @return array{state: array<string, mixed>, results: list<string>, events: list<array<string, mixed>>, errors: list<string>}
     */
    public static function run(array $scenario): array
    {
        [$clock, $seed] = [self::str($scenario['clock'] ?? null), self::str($scenario['id_seed'] ?? null)];
        /** @var array<string, mixed> $init */
        $init = is_array($scenario['initialState'] ?? null) ? $scenario['initialState'] : throw new InvalidArgumentException('Missing initialState.');
        $state = [
            'active_plan' => self::str($init['active_plan'] ?? null), 'policy_epoch' => self::intVal($init['policy_epoch'] ?? null),
            'granted' => self::num($init['granted'] ?? null), 'held' => self::num($init['held'] ?? null),
            'used' => self::num($init['used'] ?? null), 'expired' => self::num($init['expired'] ?? null),
            'frozen' => self::num($init['frozen'] ?? null), 'reservations' => is_array($init['reservations'] ?? null) ? $init['reservations'] : [],
        ];
        /** @var list<array<string, mixed>> $commands */
        $commands = is_array($scenario['commands'] ?? null) ? $scenario['commands'] : throw new InvalidArgumentException('Missing commands.');
        /** @var array<string, string> $journal */
        [$journal, $results, $events, $errors, $seq] = [[], [], [], [], 0];

        foreach ($commands as $cmd) {
            $op = self::str($cmd['op'] ?? null);
            $committed = bcadd(bcadd(bcadd($state['held'], $state['used'], 0), $state['expired'], 0), $state['frozen'], 0);
            if ($op === 'reserve') {
                [$opKey, $digest, $amount, $leaseS] = [self::str($cmd['op_key'] ?? null), self::str($cmd['digest'] ?? null), self::num($cmd['amount'] ?? null), self::intVal($cmd['lease_seconds'] ?? 30)];
                if (isset($journal[$opKey])) {
                    $results[] = $journal[$opKey] === $digest ? 'noop' : 'reject';
                    if ($journal[$opKey] !== $digest) {
                        $errors[] = 'IDEMPOTENCY_CONFLICT';
                    }

                    continue;
                }
                if (bccomp($amount, '0', 0) <= 0 || bccomp($amount, bcsub($state['granted'], $committed, 0), 0) > 0) {
                    [$results[], $errors[]] = ['reject', bccomp($amount, '0', 0) <= 0 ? 'INVALID_AMOUNT' : 'INSUFFICIENT_QUOTA'];

                    continue;
                }
                $id = $seed.'-'.(++$seq);
                $state['held'] = bcadd($state['held'], $amount, 0);
                $state['reservations'][$id] = ['amount' => $amount, 'state' => ReservationState::Held->value, 'attempt' => null, 'lease_until' => self::addSec($clock, $leaseS), 'state_version' => 1, 'fence' => 1];
                $journal[$opKey] = $digest;
                $results[] = 'succeeded';
                $events[] = ['type' => 'reservation.held', 'reservation_id' => $id, 'amount' => $amount, 'at' => $clock];
            } elseif ($op === 'dispatch') {
                [$id, $attempt, $ver, $fence, $leaseS] = [self::str($cmd['reservation_id'] ?? null), self::str($cmd['attempt'] ?? null), self::intVal($cmd['expected_state_version'] ?? null), self::intVal($cmd['expected_fence'] ?? null), self::intVal($cmd['dispatch_lease_seconds'] ?? 60)];
                if (! isset($state['reservations'][$id]) || ! is_array($state['reservations'][$id])) {
                    [$results[], $errors[]] = ['reject', 'RESERVATION_NOT_FOUND'];

                    continue;
                }
                /** @var array{amount: numeric-string, state: string, attempt: ?string, lease_until: string, state_version: int, fence: int} $res */
                $res = $state['reservations'][$id];
                if ($res['state'] !== ReservationState::Held->value || $res['state_version'] !== $ver || $res['fence'] !== $fence || $clock >= $res['lease_until']) {
                    [$results[], $errors[]] = ['reject', 'CAS_CONFLICT'];

                    continue;
                }
                $state['reservations'][$id] = ['state' => ReservationState::Dispatching->value, 'attempt' => $attempt, 'lease_until' => self::addSec($clock, $leaseS), 'state_version' => $res['state_version'] + 1, 'fence' => $res['fence'] + 1] + $res;
                $results[] = 'succeeded';
                $events[] = ['type' => 'reservation.dispatching', 'reservation_id' => $id, 'attempt' => $attempt, 'at' => $clock];
            } elseif ($op === 'sweep') {
                $clock = self::str($cmd['now'] ?? null);
                ksort($state['reservations']);
                foreach ($state['reservations'] as $id => $res) {
                    if (! is_array($res)) {
                        continue;
                    }
                    /** @var array{amount: numeric-string, state: string, attempt: ?string, lease_until: string, state_version: int, fence: int} $res */
                    if ($res['lease_until'] > $clock || ! in_array($res['state'], [ReservationState::Held->value, ReservationState::Dispatching->value], true)) {
                        continue;
                    }
                    $held = $res['state'] === ReservationState::Held->value;
                    $next = $held ? ReservationState::Expired->value : ReservationState::PendingReconciliation->value;
                    if ($held) {
                        $state['held'] = bcsub($state['held'], $res['amount'], 0);
                    }
                    $state['reservations'][$id] = ['state' => $next, 'state_version' => $res['state_version'] + 1, 'fence' => $res['fence'] + 1] + $res;
                    $events[] = ['type' => "reservation.$next", 'reservation_id' => (string) $id, 'amount' => $res['amount'], 'at' => $clock];
                }
                $results[] = 'succeeded';
            } elseif ($op === 'switch_plan') {
                [$target, $limit, $exp] = [self::str($cmd['target_plan'] ?? null), self::num($cmd['new_limit_minor'] ?? null), self::intVal($cmd['expected_epoch'] ?? null)];
                if ($exp !== $state['policy_epoch'] || bccomp($limit, $committed, 0) < 0) {
                    [$results[], $errors[]] = ['reject', $exp !== $state['policy_epoch'] ? 'STALE_POLICY_EPOCH' : 'LIMIT_BELOW_COMMITTED'];

                    continue;
                }
                [$state['policy_epoch'], $state['active_plan'], $state['granted'], $results[]] = [$state['policy_epoch'] + 1, $target, $limit, 'succeeded'];
                $events[] = ['type' => 'assignment.plan_switched', 'plan' => $target, 'policy_epoch' => $state['policy_epoch'], 'at' => $clock];
            } else {
                throw new InvalidArgumentException("Unknown behavior command: $op");
            }
        }
        ksort($state['reservations']);

        return ['state' => $state, 'results' => $results, 'events' => $events, 'errors' => $errors];
    }

    private static function addSec(string $iso, int $secs): string
    {
        return (new DateTimeImmutable($iso, new DateTimeZone('UTC')))->modify("+{$secs} seconds")->format('Y-m-d\TH:i:s\Z');
    }

    private static function str(mixed $v): string
    {
        return is_string($v) && $v !== '' ? $v : throw new InvalidArgumentException('Expected non-empty string.');
    }

    private static function intVal(mixed $v): int
    {
        return is_int($v) ? $v : throw new InvalidArgumentException('Expected integer.');
    }

    /** @return numeric-string */
    private static function num(mixed $v): string
    {
        return is_string($v) && is_numeric($v) && preg_match('/^(0|[1-9][0-9]*)$/D', $v) === 1 ? $v : throw new InvalidArgumentException('Expected unsigned integer string.');
    }
}
