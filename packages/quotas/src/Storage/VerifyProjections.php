<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use Illuminate\Database\PostgresConnection;
use LogicException;
use stdClass;
use Tariffler\Quotas\Enums\PoolMode;

final readonly class VerifyProjections
{
    private const array BALANCE = [
        'granted' => 'delta_granted',
        'held' => 'delta_held',
        'used' => 'delta_used',
        'expired' => 'delta_expired',
        'frozen' => 'delta_frozen',
    ];

    private const array PROJECTIONS = [
        'trf_pool_balances' => ['pool_id', 'pool_id', self::BALANCE],
        'trf_grants' => ['id', 'grant_id', self::BALANCE],
        'trf_binding_windows' => ['id', 'binding_window_id', ['held' => 'limit_held_delta', 'used' => 'limit_used_delta']],
        'trf_consent_windows' => ['id', 'consent_window_id', ['held' => 'cap_held_delta', 'used' => 'cap_used_delta']],
    ];

    public function __construct(private QuotaStore $quotas) {}

    /** @return list<array{table: string, id: string, column: string, expected: ?string, actual: ?string}> */
    public function verify(string $space): array
    {
        $space = UsageStore::uuid($space);

        return $this->quotas->snapshot(function (PostgresConnection $db) use ($space): array {
            $replayed = [];
            /** @var object{pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string,
             *     delta_granted: numeric-string, delta_held: numeric-string, delta_used: numeric-string, delta_expired: numeric-string, delta_frozen: numeric-string,
             *     limit_held_delta: numeric-string, limit_used_delta: numeric-string, cap_held_delta: numeric-string, cap_used_delta: numeric-string} $movement
             */
            foreach ($this->quotas->query($db, 'trf_movements', $space)->cursor() as $movement) {
                foreach (self::PROJECTIONS as $table => [, $resource, $columns]) {
                    $id = $movement->{$resource};
                    if ($id === null) {
                        continue;
                    }
                    foreach ($columns as $column => $delta) {
                        $replayed[$table][$id][$column] = bcadd($replayed[$table][$id][$column] ?? '0', $movement->{$delta}, 0);
                    }
                }
            }
            $differences = [];
            foreach (self::PROJECTIONS as $table => [$key, , $columns]) {
                /** @var stdClass $row */
                foreach ($this->quotas->query($db, $table, $space)->orderBy($key)->cursor() as $row) {
                    $id = $row->{$key};
                    if (! is_string($id)) {
                        throw new LogicException('A quota projection must have a resource ID.');
                    }
                    foreach ($columns as $column => $_) {
                        $expected = $replayed[$table][$id][$column] ?? '0';
                        if ($column === 'granted' && $expected === '0' && ($row->mode ?? null) === PoolMode::Unlimited->value) {
                            $expected = null;
                        }
                        $actual = $row->{$column};
                        if ($actual !== null && ! is_string($actual)) {
                            throw new LogicException('A quota projection must return exact decimal strings.');
                        }
                        if ($actual !== $expected) {
                            $differences[] = compact('table', 'id', 'column', 'expected', 'actual');
                        }
                    }
                    unset($replayed[$table][$id]);
                }
                foreach ($replayed[$table] ?? [] as $id => $values) {
                    foreach ($values as $column => $expected) {
                        $differences[] = ['actual' => null] + compact('table', 'id', 'column', 'expected');
                    }
                }
            }

            return $differences;
        });
    }
}
