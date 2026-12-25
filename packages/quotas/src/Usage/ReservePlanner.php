<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Usage;

use DateMalformedStringException;
use DateTimeImmutable;
use InvalidArgumentException;
use stdClass;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\LockOrder;

/**
 * Pure, lock-free reservation split, version-guard, qualification, and movement planner.
 *
 * Operates strictly on explicit immutable values with canonical numeric(38,0) bcmath
 * arithmetic. Performs no SQL, acquires no locks, boots no framework services, and
 * never mutates input arrays or a supplied previous plan.
 *
 * @phpstan-type BalanceSnapshot array{
 *     pool_id: string,
 *     mode: string,
 *     granted: ?string,
 *     held: string,
 *     used: string,
 *     expired?: string,
 *     frozen?: string
 * }
 * @phpstan-type GrantSnapshot array{
 *     id: string,
 *     pool_id: string,
 *     granted: string,
 *     held: string,
 *     used: string,
 *     expired: string,
 *     frozen?: string,
 *     expires_at: ?string,
 *     voided_at?: ?string,
 *     agreement_revision?: ?string
 * }
 * @phpstan-type BindingWindowSnapshot array{
 *     limit: string,
 *     available: string,
 *     binding_ids: list<string>
 * }
 * @phpstan-type ConsentSnapshot array{
 *     id: string,
 *     revision?: int,
 *     mode: string,
 *     unit: string,
 *     billing_route_version: ?string,
 *     cap_id: ?string,
 *     cap_available: ?string,
 *     cap_limit?: ?string
 * }
 * @phpstan-type BillingProofSnapshot array{
 *     consent_id: ?string,
 *     version: string,
 *     valid_until: DateTimeImmutable|string
 * }
 * @phpstan-type PlannedPart array{
 *     ordinal: int,
 *     rank: ?int,
 *     role: string,
 *     grant_expires_at: ?string,
 *     grant_version: ?string,
 *     ancestor_binding_window_ids: list<string>,
 *     meter_id: string,
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string,
 *     included_max: numeric-string,
 *     billable_max: numeric-string
 * }
 * @phpstan-type PlannedMovement array{
 *     match_key: string,
 *     kind: 'reserve',
 *     pool_id: ?string,
 *     grant_id: ?string,
 *     binding_window_id: ?string,
 *     consent_window_id: ?string,
 *     delta_held: numeric-string,
 *     delta_used: '0',
 *     delta_expired: '0',
 *     cap_held_delta: numeric-string,
 *     cap_used_delta: '0',
 *     limit_held_delta: numeric-string,
 *     limit_used_delta: '0'
 * }
 * @phpstan-type ReservePlan array{
 *     ok: bool,
 *     reason: ?string,
 *     balance_version: string,
 *     expected_balance_version: ?string,
 *     policy_epoch: int,
 *     included_basis_key: string,
 *     paid_basis_key: ?string,
 *     requested_maximum: string,
 *     included_max: numeric-string,
 *     billable_max: numeric-string,
 *     parts: list<PlannedPart>,
 *     movements: list<PlannedMovement>,
 *     retained_previous_plan: bool,
 *     effective_plan: ?array<string, mixed>
 * }
 */
final class ReservePlanner
{
    /**
     * Compute a deterministic canonical version digest of the locked reservation balance state.
     *
     * @param  array<string, BalanceSnapshot|stdClass>  $balances
     * @param  array<string, list<GrantSnapshot|stdClass>>  $grantsByPool
     * @param  array<int|string, BindingWindowSnapshot>  $bindingWindows
     * @param  ConsentSnapshot|null  $consent
     */
    public static function balanceVersion(
        int $policyEpoch,
        string $bindingId,
        int $bindingRevision,
        array $balances,
        array $grantsByPool,
        array $bindingWindows,
        ?array $consent = null,
    ): string {
        $normalizedPools = [];
        $poolKeys = LockOrder::sortIds(array_keys($balances));
        foreach ($poolKeys as $poolId) {
            $bal = self::normalizeBalance($balances[$poolId]);
            $normalizedPools[$poolId] = [
                'mode' => $bal['mode'],
                'granted' => $bal['granted'],
                'held' => $bal['held'],
                'used' => $bal['used'],
                'expired' => $bal['expired'],
                'frozen' => $bal['frozen'],
            ];
        }

        $normalizedGrants = [];
        foreach (LockOrder::sortIds(array_keys($grantsByPool)) as $poolId) {
            $rows = [];
            foreach ($grantsByPool[$poolId] as $grant) {
                $g = self::normalizeGrant($grant);
                $rows[$g['id']] = [
                    'pool_id' => $g['pool_id'],
                    'granted' => $g['granted'],
                    'held' => $g['held'],
                    'used' => $g['used'],
                    'expired' => $g['expired'],
                    'frozen' => $g['frozen'],
                    'expires_at' => $g['expires_at'],
                    'voided_at' => $g['voided_at'],
                ];
            }
            ksort($rows, SORT_STRING);
            $normalizedGrants[$poolId] = array_values($rows);
        }

        $normalizedWindows = [];
        foreach ($bindingWindows as $win) {
            $normalizedWindows[] = [
                'binding_ids' => LockOrder::sortIds($win['binding_ids']),
                'limit' => MinorUnits::validate($win['limit']),
                'available' => MinorUnits::validate($win['available']),
            ];
        }
        usort($normalizedWindows, static function (array $left, array $right): int {
            $leftKey = implode(',', $left['binding_ids']).'|'.$left['limit'].'|'.$left['available'];
            $rightKey = implode(',', $right['binding_ids']).'|'.$right['limit'].'|'.$right['available'];

            return strcmp($leftKey, $rightKey);
        });

        $normalizedConsent = $consent === null ? null : [
            'id' => $consent['id'],
            'revision' => $consent['revision'] ?? null,
            'mode' => $consent['mode'],
            'unit' => $consent['unit'],
            'billing_route_version' => $consent['billing_route_version'],
            'cap_limit' => isset($consent['cap_limit']) ? MinorUnits::validate($consent['cap_limit']) : null,
            'cap_available' => $consent['cap_available'] !== null ? MinorUnits::validate($consent['cap_available']) : null,
        ];

        return CanonicalJson::commandDigest([
            'policy_epoch' => $policyEpoch,
            'binding_id' => $bindingId,
            'binding_revision' => $bindingRevision,
            'pools' => $normalizedPools,
            'grants' => $normalizedGrants,
            'binding_windows' => $normalizedWindows,
            'consent' => $normalizedConsent,
        ]);
    }

    /**
     * Plan all reservation parts and their corresponding reserve movements without DB access or locks.
     *
     * Checks expected balance version, policy epoch, basis, primary pool availability, included
     * pool/grant/binding-window capacity, and overage consent + billing route qualification.
     * On any conflict or rejection, returns zero parts, zero movements, and retains $previousPlan.
     *
     * @param  array<int, string>  $rankedPools  1-based rank => pool_id
     * @param  array<string, BalanceSnapshot|stdClass>  $balances
     * @param  array<string, list<GrantSnapshot|stdClass>>  $grantsByPool
     * @param  array<string, BindingWindowSnapshot>  $bindingWindows
     * @param  list<string>  $applicableWindowIds
     * @param  list<string>  $ancestorWindowIds
     * @param  ConsentSnapshot|null  $consent
     * @param  BillingProofSnapshot|null  $billingProof
     * @param  array<string, mixed>|null  $previousPlan
     * @return ReservePlan
     */
    public static function plan(
        string $meter,
        string $meterUnit,
        string $maximum,
        DateTimeImmutable $now,
        int $policyEpoch,
        ?string $limitMinor,
        string $bindingId,
        int $bindingRevision,
        string $primaryPoolId,
        array $rankedPools,
        ?string $primaryWindowId,
        array $applicableWindowIds,
        array $ancestorWindowIds,
        array $balances,
        array $grantsByPool,
        array $bindingWindows,
        string $includedBasisKey,
        ?string $paidBasisKey = null,
        ?array $consent = null,
        ?array $billingProof = null,
        ?string $expectedBalanceVersion = null,
        ?int $expectedPolicyEpoch = null,
        ?string $expectedBasisKey = null,
        ?array $previousPlan = null,
    ): array {
        $actualVersion = self::balanceVersion(
            $policyEpoch,
            $bindingId,
            $bindingRevision,
            $balances,
            $grantsByPool,
            $bindingWindows,
            $consent,
        );

        $reject = static fn (string $reason): array => [
            'ok' => false,
            'reason' => $reason,
            'balance_version' => $actualVersion,
            'expected_balance_version' => $expectedBalanceVersion,
            'policy_epoch' => $policyEpoch,
            'included_basis_key' => $includedBasisKey,
            'paid_basis_key' => $paidBasisKey,
            'requested_maximum' => $maximum,
            'included_max' => '0',
            'billable_max' => '0',
            'parts' => [],
            'movements' => [],
            'retained_previous_plan' => $previousPlan !== null,
            'effective_plan' => $previousPlan,
        ];

        $parsedMax = self::parseQuantity($maximum);
        if ($parsedMax === null) {
            return $reject('invalid_quantity');
        }
        $parsedLimit = $limitMinor === null ? $parsedMax : self::parseQuantity($limitMinor);
        if ($parsedLimit === null) {
            return $reject('invalid_limit');
        }

        if ($expectedBasisKey !== null && $expectedBasisKey !== $includedBasisKey) {
            return $reject('basis_mismatch');
        }
        if ($expectedPolicyEpoch !== null && $expectedPolicyEpoch !== $policyEpoch) {
            return $reject('policy_epoch_conflict');
        }
        if ($expectedBalanceVersion !== null && ! hash_equals($expectedBalanceVersion, $actualVersion)) {
            return $reject('balance_version_conflict');
        }

        $poolIds = array_values($rankedPools);
        $firstPoolId = $poolIds[0] ?? $primaryPoolId;
        $primaryBalanceRaw = $balances[$firstPoolId] ?? null;
        if ($primaryBalanceRaw === null) {
            return $reject('pool_unavailable');
        }
        $primaryBalance = self::normalizeBalance($primaryBalanceRaw);
        if ($primaryBalance['mode'] === PoolMode::Seats->value) {
            return $reject('pool_unavailable');
        }

        $target = MinorUnits::min($parsedMax, $parsedLimit);
        foreach ($bindingWindows as $win) {
            $winAvailable = self::parseQuantity($win['available']);
            if ($winAvailable === null) {
                return $reject('binding_window_invalid');
            }
            $target = MinorUnits::min($target, $winAvailable);
        }

        $normalizedBalances = [];
        foreach ($balances as $poolId => $balance) {
            $normalizedBalances[$poolId] = self::normalizeBalance($balance);
        }

        $normalizedGrants = [];
        $grantSnapshots = [];
        foreach ($grantsByPool as $poolId => $grants) {
            $normalizedGrants[$poolId] = [];
            foreach ($grants as $grant) {
                $g = self::normalizeGrant($grant);
                $normalizedGrants[$poolId][] = $g;
                $grantSnapshots[$g['id']] = $g;
            }
        }

        $rawParts = [];
        $remaining = $target;
        foreach ($poolIds as $poolId) {
            if ($remaining === '0') {
                break;
            }
            $balance = $normalizedBalances[$poolId] ?? null;
            if ($balance === null || $balance['mode'] === PoolMode::Seats->value) {
                continue;
            }
            $windowId = $poolId === $primaryPoolId ? $primaryWindowId : null;
            if ($balance['mode'] === PoolMode::Unlimited->value) {
                $rawParts[] = [
                    'meter_id' => $meter,
                    'pool_id' => $poolId,
                    'grant_id' => null,
                    'binding_window_id' => $windowId,
                    'consent_window_id' => null,
                    'included_max' => $remaining,
                    'billable_max' => '0',
                ];
                $remaining = '0';

                break;
            }
            if ($balance['mode'] === PoolMode::Capacity->value) {
                $free = MinorUnits::max('0', bcsub($balance['granted'] ?? '0', bcadd($balance['held'], $balance['used'], 0), 0));
                $take = MinorUnits::min($remaining, $free);
                if ($take !== '0') {
                    $rawParts[] = [
                        'meter_id' => $meter,
                        'pool_id' => $poolId,
                        'grant_id' => null,
                        'binding_window_id' => $windowId,
                        'consent_window_id' => null,
                        'included_max' => $take,
                        'billable_max' => '0',
                    ];
                    $remaining = bcsub($remaining, $take, 0);
                }

                continue;
            }
            foreach ($normalizedGrants[$poolId] ?? [] as $grant) {
                if ($remaining === '0') {
                    break;
                }
                $expiresAt = self::parseInstant($grant['expires_at']);
                $voidedAt = self::parseInstant($grant['voided_at']);
                if ($expiresAt === false || $voidedAt === false
                    || ($expiresAt instanceof DateTimeImmutable && $expiresAt <= $now)
                    || ($voidedAt instanceof DateTimeImmutable && $voidedAt <= $now)) {
                    continue;
                }
                $committed = bcadd(bcadd(bcadd($grant['held'], $grant['used'], 0), $grant['expired'], 0), $grant['frozen'], 0);
                $free = MinorUnits::max('0', bcsub($grant['granted'], $committed, 0));
                $take = MinorUnits::min($remaining, $free);
                if ($take !== '0') {
                    $rawParts[] = [
                        'meter_id' => $meter,
                        'pool_id' => $poolId,
                        'grant_id' => $grant['id'],
                        'binding_window_id' => $windowId,
                        'consent_window_id' => null,
                        'included_max' => $take,
                        'billable_max' => '0',
                    ];
                    $remaining = bcsub($remaining, $take, 0);
                }
            }
        }

        /** @var numeric-string $included */
        $included = '0';
        /** @var array<string, numeric-string> $heldByPool */
        $heldByPool = [];
        foreach ($rawParts as $part) {
            $included = bcadd($included, $part['included_max'], 0);
            $heldByPool[$part['pool_id']] = bcadd($heldByPool[$part['pool_id']] ?? '0', $part['included_max'], 0);
        }
        foreach ($heldByPool as $poolId => $poolDelta) {
            $bal = $normalizedBalances[$poolId] ?? null;
            if ($bal !== null && $bal['mode'] === PoolMode::Unlimited->value && strlen(bcadd($bal['held'], $poolDelta, 0)) > 38) {
                return $reject('quantity_overflow');
            }
        }

        /** @var numeric-string $billable */
        $billable = bcsub($parsedMax, $included, 0);
        if ($billable !== '0') {
            if ($consent === null) {
                return $reject('overage_not_permitted');
            }
            $proofValidUntil = $billingProof === null ? null : self::parseInstant($billingProof['valid_until']);
            $qualified = $billingProof !== null
                && $proofValidUntil instanceof DateTimeImmutable
                && $proofValidUntil > $now
                && $consent['id'] === $billingProof['consent_id']
                && $consent['billing_route_version'] !== null
                && $consent['billing_route_version'] === $billingProof['version']
                && $consent['unit'] === $meterUnit
                && $consent['mode'] === 'postpaid'
                && $consent['cap_id'] !== null
                && $consent['cap_available'] !== null;
            if (! $qualified) {
                return $reject('billing_route_unqualified');
            }
            $capAvailable = self::parseQuantity($consent['cap_available']);
            if ($capAvailable === null || bccomp($billable, $capAvailable, 0) > 0) {
                return $reject('consent_cap_exceeded');
            }
            $rawParts[] = [
                'meter_id' => $meter,
                'pool_id' => null,
                'grant_id' => null,
                'binding_window_id' => null,
                'consent_window_id' => $consent['cap_id'],
                'included_max' => '0',
                'billable_max' => $billable,
            ];
        }

        $ranks = array_flip($rankedPools);
        $parts = [];
        $movements = [];
        /** @var array<string, numeric-string> $partsHeldByWindow */
        $partsHeldByWindow = [];

        foreach ($rawParts as $index => $part) {
            $ordinal = $index + 1;
            $rank = $part['pool_id'] === null ? null : ($ranks[$part['pool_id']] ?? null);
            $grant = $part['grant_id'] === null ? null : ($grantSnapshots[$part['grant_id']] ?? null);
            $plannedPart = [
                'ordinal' => $ordinal,
                'rank' => $rank,
                'role' => match ($rank) {
                    null => 'overage_consent',
                    1 => 'primary_included',
                    default => 'secondary_topup',
                },
                'grant_expires_at' => $grant['expires_at'] ?? null,
                'grant_version' => $grant['agreement_revision'] ?? null,
                'ancestor_binding_window_ids' => $ancestorWindowIds,
                'meter_id' => $part['meter_id'],
                'pool_id' => $part['pool_id'],
                'grant_id' => $part['grant_id'],
                'binding_window_id' => $part['binding_window_id'],
                'consent_window_id' => $part['consent_window_id'],
                'included_max' => $part['included_max'],
                'billable_max' => $part['billable_max'],
            ];
            $parts[] = $plannedPart;

            $movements[] = [
                'match_key' => self::movementMatchKey(
                    'reserve',
                    $part['pool_id'],
                    $part['grant_id'],
                    $part['binding_window_id'],
                    $part['consent_window_id'],
                    $part['included_max'],
                    $part['billable_max'],
                    $part['binding_window_id'] === null ? '0' : $part['included_max'],
                ),
                'kind' => 'reserve',
                'pool_id' => $part['pool_id'],
                'grant_id' => $part['grant_id'],
                'binding_window_id' => $part['binding_window_id'],
                'consent_window_id' => $part['consent_window_id'],
                'delta_held' => $part['included_max'],
                'delta_used' => '0',
                'delta_expired' => '0',
                'cap_held_delta' => $part['billable_max'],
                'cap_used_delta' => '0',
                'limit_held_delta' => $part['binding_window_id'] === null ? '0' : $part['included_max'],
                'limit_used_delta' => '0',
            ];

            if ($part['binding_window_id'] !== null) {
                $partsHeldByWindow[$part['binding_window_id']] = bcadd(
                    $partsHeldByWindow[$part['binding_window_id']] ?? '0',
                    $part['included_max'],
                    0,
                );
            }
        }

        if ($applicableWindowIds !== [] && $included !== '0') {
            foreach (LockOrder::sortIds($applicableWindowIds) as $winId) {
                $missingHeld = bcsub($included, $partsHeldByWindow[$winId] ?? '0', 0);
                if ($missingHeld === '0') {
                    continue;
                }
                $movements[] = [
                    'match_key' => self::movementMatchKey('reserve', null, null, $winId, null, '0', '0', $missingHeld),
                    'kind' => 'reserve',
                    'pool_id' => null,
                    'grant_id' => null,
                    'binding_window_id' => $winId,
                    'consent_window_id' => null,
                    'delta_held' => '0',
                    'delta_used' => '0',
                    'delta_expired' => '0',
                    'cap_held_delta' => '0',
                    'cap_used_delta' => '0',
                    'limit_held_delta' => $missingHeld,
                    'limit_used_delta' => '0',
                ];
            }
        }

        $effectivePlan = [
            'balance_version' => $actualVersion,
            'policy_epoch' => $policyEpoch,
            'included_basis_key' => $includedBasisKey,
            'paid_basis_key' => $billable !== '0' ? $paidBasisKey : null,
            'included_max' => $included,
            'billable_max' => $billable,
            'parts' => $parts,
            'movements' => $movements,
        ];

        return [
            'ok' => true,
            'reason' => null,
            'balance_version' => $actualVersion,
            'expected_balance_version' => $expectedBalanceVersion,
            'policy_epoch' => $policyEpoch,
            'included_basis_key' => $includedBasisKey,
            'paid_basis_key' => $billable !== '0' ? $paidBasisKey : null,
            'requested_maximum' => $parsedMax,
            'included_max' => $included,
            'billable_max' => $billable,
            'parts' => $parts,
            'movements' => $movements,
            'retained_previous_plan' => false,
            'effective_plan' => $effectivePlan,
        ];
    }

    /**
     * Match planned movements against persisted trf_movements rows by canonical key.
     *
     * @param  list<PlannedMovement>  $plannedMovements
     * @param  list<array<string, mixed>|stdClass>  $persistedMovements
     * @return array{
     *     matched: bool,
     *     planned_count: int,
     *     persisted_count: int,
     *     missing_in_persisted: list<string>,
     *     unexpected_in_persisted: list<string>
     * }
     */
    public static function matchMovements(array $plannedMovements, array $persistedMovements): array
    {
        $plannedKeys = [];
        foreach ($plannedMovements as $m) {
            $plannedKeys[] = $m['match_key'];
        }
        sort($plannedKeys, SORT_STRING);

        $persistedKeys = [];
        foreach ($persistedMovements as $row) {
            $r = is_array($row) ? $row : (array) $row;
            $persistedKeys[] = self::movementMatchKey(
                self::str($r['kind'] ?? ''),
                self::nullableStr($r['pool_id'] ?? null),
                self::nullableStr($r['grant_id'] ?? null),
                self::nullableStr($r['binding_window_id'] ?? null),
                self::nullableStr($r['consent_window_id'] ?? null),
                self::str($r['delta_held'] ?? '0'),
                self::str($r['cap_held_delta'] ?? '0'),
                self::str($r['limit_held_delta'] ?? '0'),
            );
        }
        sort($persistedKeys, SORT_STRING);

        $missing = [];
        $unexpected = [];
        $plannedCounts = array_count_values($plannedKeys);
        $persistedCounts = array_count_values($persistedKeys);
        $allKeys = array_unique([...array_keys($plannedCounts), ...array_keys($persistedCounts)]);
        sort($allKeys, SORT_STRING);
        foreach ($allKeys as $key) {
            $pCount = $plannedCounts[$key] ?? 0;
            $sCount = $persistedCounts[$key] ?? 0;
            for ($i = 0; $i < $pCount - $sCount; $i++) {
                $missing[] = $key;
            }
            for ($i = 0; $i < $sCount - $pCount; $i++) {
                $unexpected[] = $key;
            }
        }

        return [
            'matched' => $missing === [] && $unexpected === [],
            'planned_count' => count($plannedKeys),
            'persisted_count' => count($persistedKeys),
            'missing_in_persisted' => $missing,
            'unexpected_in_persisted' => $unexpected,
        ];
    }

    public static function movementMatchKey(
        string $kind,
        ?string $poolId,
        ?string $grantId,
        ?string $bindingWindowId,
        ?string $consentWindowId,
        string $deltaHeld,
        string $capHeldDelta,
        string $limitHeldDelta,
    ): string {
        return CanonicalJson::encode([
            'kind' => $kind,
            'pool_id' => $poolId === null ? null : strtolower($poolId),
            'grant_id' => $grantId === null ? null : strtolower($grantId),
            'binding_window_id' => $bindingWindowId === null ? null : strtolower($bindingWindowId),
            'consent_window_id' => $consentWindowId === null ? null : strtolower($consentWindowId),
            'delta_held' => $deltaHeld,
            'cap_held_delta' => $capHeldDelta,
            'limit_held_delta' => $limitHeldDelta,
        ]);
    }

    /**
     * @param  BalanceSnapshot|stdClass  $balance
     * @return array{pool_id: string, mode: string, granted: ?numeric-string, held: numeric-string, used: numeric-string, expired: numeric-string, frozen: numeric-string}
     */
    private static function normalizeBalance(array|stdClass $balance): array
    {
        $row = is_array($balance) ? $balance : (array) $balance;
        $granted = self::nullableStr($row['granted'] ?? null);

        return [
            'pool_id' => self::str($row['pool_id'] ?? ''),
            'mode' => self::str($row['mode'] ?? ''),
            'granted' => $granted !== null ? MinorUnits::validate($granted) : null,
            'held' => MinorUnits::validate(self::str($row['held'] ?? '0')),
            'used' => MinorUnits::validate(self::str($row['used'] ?? '0')),
            'expired' => MinorUnits::validate(self::str($row['expired'] ?? '0')),
            'frozen' => MinorUnits::validate(self::str($row['frozen'] ?? '0')),
        ];
    }

    /**
     * @param  GrantSnapshot|stdClass  $grant
     * @return array{id: string, pool_id: string, granted: numeric-string, held: numeric-string, used: numeric-string, expired: numeric-string, frozen: numeric-string, expires_at: ?string, voided_at: ?string, agreement_revision: ?string}
     */
    private static function normalizeGrant(array|stdClass $grant): array
    {
        $row = is_array($grant) ? $grant : (array) $grant;

        return [
            'id' => self::str($row['id'] ?? ''),
            'pool_id' => self::str($row['pool_id'] ?? ''),
            'granted' => MinorUnits::validate(self::str($row['granted'] ?? '0')),
            'held' => MinorUnits::validate(self::str($row['held'] ?? '0')),
            'used' => MinorUnits::validate(self::str($row['used'] ?? '0')),
            'expired' => MinorUnits::validate(self::str($row['expired'] ?? '0')),
            'frozen' => MinorUnits::validate(self::str($row['frozen'] ?? '0')),
            'expires_at' => self::nullableStamp($row['expires_at'] ?? null),
            'voided_at' => self::nullableStamp($row['voided_at'] ?? null),
            'agreement_revision' => self::nullableStr($row['agreement_revision'] ?? null),
        ];
    }

    private static function str(mixed $value): string
    {
        if (is_string($value)) {
            return $value;
        }
        if (is_int($value) || is_float($value)) {
            return (string) $value;
        }

        throw new InvalidArgumentException('Expected scalar string value.');
    }

    private static function nullableStr(mixed $value): ?string
    {
        return $value === null ? null : self::str($value);
    }

    private static function nullableStamp(mixed $value): ?string
    {
        if ($value === null) {
            return null;
        }
        if ($value instanceof DateTimeImmutable) {
            return CatalogStore::timestamp($value);
        }
        $raw = self::str($value);
        if ($raw === '') {
            return '';
        }
        try {
            return CatalogStore::timestamp(new DateTimeImmutable($raw));
        } catch (DateMalformedStringException) {
            return $raw;
        }
    }

    /** @return numeric-string|null */
    private static function parseQuantity(string $value): ?string
    {
        try {
            return MinorUnits::validate($value);
        } catch (InvalidArgumentException) {
            return null;
        }
    }

    private static function parseInstant(DateTimeImmutable|string|null $value): DateTimeImmutable|false|null
    {
        if ($value === null || $value instanceof DateTimeImmutable) {
            return $value;
        }
        if ($value === '') {
            return false;
        }
        try {
            return new DateTimeImmutable($value);
        } catch (DateMalformedStringException) {
            return false;
        }
    }
}
