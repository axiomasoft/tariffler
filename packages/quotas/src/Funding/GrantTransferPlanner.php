<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Funding;

use DateMalformedStringException;
use DateTimeImmutable;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Enums\PoolMode;

/**
 * Pure, lock-free grant eligibility, parent-limit, transfer, and replacement planner.
 *
 * Operates strictly on explicit immutable values with canonical numeric(38,0) bcmath
 * arithmetic and half-open UTC grant terms [$starts_at, $expires_at). Performs no SQL,
 * acquires no locks, and never mutates input arrays or a supplied previous plan.
 *
 * @phpstan-type GrantInput array{
 *     id: string,
 *     pool_id?: string,
 *     granted: ?string,
 *     held?: ?string,
 *     used?: ?string,
 *     expired?: ?string,
 *     frozen?: ?string,
 *     priority?: int,
 *     starts_at: DateTimeImmutable|string|null,
 *     expires_at: DateTimeImmutable|string|null,
 *     voided_at?: DateTimeImmutable|string|null,
 *     created_at?: DateTimeImmutable|string|null,
 *     beneficiary_ref?: string,
 *     agreement_revision?: string,
 *     schedule_ref?: ?string,
 *     funding_evidence?: string
 * }
 * @phpstan-type ParentLimitInput array{
 *     key?: string,
 *     limit: ?string,
 *     held?: ?string,
 *     used?: ?string,
 *     starts_at?: DateTimeImmutable|string|null,
 *     expires_at?: DateTimeImmutable|string|null
 * }
 * @phpstan-type TransferPartResult array{source_grant_id: string, grant_id: string, quantity: numeric-string, transfer_ref: string, expires_at: ?string}
 * @phpstan-type DonorUpdate array{grant_id: string, granted_before: numeric-string, granted_after: numeric-string, taken: numeric-string}
 * @phpstan-type RecipientGrantRow array{
 *     space_id: string,
 *     id: string,
 *     pool_id: string,
 *     occurrence_key: string,
 *     beneficiary_ref: string,
 *     agreement_revision: string,
 *     schedule_ref: ?string,
 *     funding_evidence: string,
 *     initial_minor: numeric-string,
 *     granted: numeric-string,
 *     priority: int,
 *     starts_at: string,
 *     expires_at: ?string,
 *     created_at: string
 * }
 * @phpstan-type TransferMovementRow array{
 *     space_id: string,
 *     transfer_ref: string,
 *     source_ref: string,
 *     effective_at: string,
 *     effect_key: string,
 *     kind: 'transfer_out'|'transfer_in',
 *     pool_id: string,
 *     grant_id: string,
 *     delta_granted: numeric-string
 * }
 * @phpstan-type TransferPlan array{
 *     ok: bool,
 *     reason: ?string,
 *     operation_ref: string,
 *     donor_pool_id: string,
 *     recipient_pool_id: string,
 *     requested_quantity: string,
 *     at: string,
 *     donor_pool_granted_before: ?numeric-string,
 *     donor_pool_granted_after: ?numeric-string,
 *     recipient_pool_granted_before: ?numeric-string,
 *     recipient_pool_granted_after: ?numeric-string,
 *     total_pool_granted_before: ?numeric-string,
 *     total_pool_granted_after: ?numeric-string,
 *     parent_limit: ?numeric-string,
 *     parent_remaining: ?numeric-string,
 *     parts: list<TransferPartResult>,
 *     donor_updates: list<DonorUpdate>,
 *     recipient_grants: list<RecipientGrantRow>,
 *     movements: list<TransferMovementRow>,
 *     movement_delta_sum: numeric-string,
 *     retained_previous_plan: bool,
 *     effective_plan: ?array<string, mixed>
 * }
 */
final class GrantTransferPlanner
{
    /**
     * Evaluate parent/ancestor sublimit windows at explicit instant $at.
     * Empty $parentLimits means no parent cap is configured (null limit/remaining).
     *
     * @param  list<ParentLimitInput>  $parentLimits
     * @return array{
     *     valid: bool,
     *     reason: ?string,
     *     limit: ?numeric-string,
     *     remaining: ?numeric-string,
     *     windows: list<array{key: ?string, valid: bool, limit: ?numeric-string, remaining: ?numeric-string, reason: ?string}>
     * }
     */
    public static function evaluateParentLimits(array $parentLimits, ?DateTimeImmutable $at = null): array
    {
        if ($parentLimits === []) {
            return [
                'valid' => true,
                'reason' => null,
                'limit' => null,
                'remaining' => null,
                'windows' => [],
            ];
        }

        $minLimit = null;
        $minRemaining = null;
        $windows = [];

        foreach ($parentLimits as $entry) {
            $key = $entry['key'] ?? null;
            $rawLimit = $entry['limit'];
            $rawHeld = array_key_exists('held', $entry) ? $entry['held'] : '0';
            $rawUsed = array_key_exists('used', $entry) ? $entry['used'] : '0';

            if ($rawLimit === null || $rawHeld === null || $rawUsed === null) {
                $windows[] = ['key' => $key, 'valid' => false, 'limit' => null, 'remaining' => '0', 'reason' => 'parent_limit_invalid'];

                return [
                    'valid' => false,
                    'reason' => 'parent_limit_invalid',
                    'limit' => null,
                    'remaining' => '0',
                    'windows' => $windows,
                ];
            }

            $limit = self::parseQuantity($rawLimit);
            $held = self::parseQuantity($rawHeld);
            $used = self::parseQuantity($rawUsed);
            if ($limit === null || $held === null || $used === null) {
                $windows[] = ['key' => $key, 'valid' => false, 'limit' => null, 'remaining' => '0', 'reason' => 'parent_limit_invalid'];

                return [
                    'valid' => false,
                    'reason' => 'parent_limit_invalid',
                    'limit' => null,
                    'remaining' => '0',
                    'windows' => $windows,
                ];
            }

            $hasStarts = array_key_exists('starts_at', $entry) && $entry['starts_at'] !== null;
            $hasExpires = array_key_exists('expires_at', $entry) && $entry['expires_at'] !== null;
            $startsAt = $hasStarts ? self::parseInstant($entry['starts_at']) : null;
            $expiresAt = $hasExpires ? self::parseInstant($entry['expires_at']) : null;
            if ($startsAt === false || $expiresAt === false || ($startsAt !== null && $expiresAt !== null && $startsAt >= $expiresAt)) {
                $windows[] = ['key' => $key, 'valid' => false, 'limit' => $limit, 'remaining' => '0', 'reason' => 'parent_limit_invalid'];

                return [
                    'valid' => false,
                    'reason' => 'parent_limit_invalid',
                    'limit' => null,
                    'remaining' => '0',
                    'windows' => $windows,
                ];
            }

            if ($at !== null && (($startsAt !== null && $at < $startsAt) || ($expiresAt !== null && $at >= $expiresAt))) {
                $windows[] = ['key' => $key, 'valid' => false, 'limit' => $limit, 'remaining' => '0', 'reason' => 'parent_limit_inactive'];

                return [
                    'valid' => false,
                    'reason' => 'parent_limit_inactive',
                    'limit' => null,
                    'remaining' => '0',
                    'windows' => $windows,
                ];
            }

            $remaining = MinorUnits::max('0', bcsub($limit, bcadd($held, $used, 0), 0));
            $minLimit = $minLimit === null ? $limit : MinorUnits::min($minLimit, $limit);
            $minRemaining = $minRemaining === null ? $remaining : MinorUnits::min($minRemaining, $remaining);
            $windows[] = ['key' => $key, 'valid' => true, 'limit' => $limit, 'remaining' => $remaining, 'reason' => null];
        }

        return [
            'valid' => true,
            'reason' => null,
            'limit' => $minLimit,
            'remaining' => $minRemaining,
            'windows' => $windows,
        ];
    }

    /**
     * Pure pool eligibility calculation combining half-open grant terms and optional parent limits.
     *
     * @param  list<GrantInput>|null  $grants
     * @param  list<ParentLimitInput>  $parentLimits
     * @return array{
     *     status: 'known'|'source_unavailable'|'parent_limit_invalid',
     *     eligible: numeric-string,
     *     available: numeric-string,
     *     parent_limit: ?numeric-string,
     *     parent_remaining: ?numeric-string,
     *     active_count: int,
     *     inactive_count: int,
     *     invalid_count: int,
     *     reason: ?string,
     *     results: list<array{id: ?string, status: string, valid: bool, active: bool, available: numeric-string, reason: ?string}>
     * }
     */
    public static function planAvailability(
        ?array $grants,
        DateTimeImmutable $at,
        array $parentLimits = [],
        bool $requireExpiry = false,
    ): array {
        $normalizedGrants = $grants === null ? null : array_map(
            static fn (array $grant): array => [
                'used' => array_key_exists('used', $grant) ? $grant['used'] : '0',
            ] + $grant,
            $grants,
        );
        $pool = GrantLedger::poolRemainingPure($normalizedGrants, $at, $requireExpiry);
        $parents = self::evaluateParentLimits($parentLimits, $at);

        if ($pool['status'] !== 'known') {
            return [
                'status' => 'source_unavailable',
                'eligible' => '0',
                'available' => '0',
                'parent_limit' => $parents['limit'],
                'parent_remaining' => $parents['remaining'],
                'active_count' => $pool['active_count'],
                'inactive_count' => $pool['inactive_count'],
                'invalid_count' => $pool['invalid_count'],
                'reason' => $pool['reason'],
                'results' => $pool['results'],
            ];
        }

        if (! $parents['valid']) {
            return [
                'status' => 'parent_limit_invalid',
                'eligible' => $pool['available'],
                'available' => '0',
                'parent_limit' => null,
                'parent_remaining' => '0',
                'active_count' => $pool['active_count'],
                'inactive_count' => $pool['inactive_count'],
                'invalid_count' => $pool['invalid_count'],
                'reason' => $parents['reason'],
                'results' => $pool['results'],
            ];
        }

        $eligible = $pool['available'];
        $available = $parents['remaining'] === null ? $eligible : MinorUnits::min($eligible, $parents['remaining']);

        return [
            'status' => 'known',
            'eligible' => $eligible,
            'available' => $available,
            'parent_limit' => $parents['limit'],
            'parent_remaining' => $parents['remaining'],
            'active_count' => $pool['active_count'],
            'inactive_count' => $pool['inactive_count'],
            'invalid_count' => $pool['invalid_count'],
            'reason' => null,
            'results' => $pool['results'],
        ];
    }

    /**
     * Plan both sides of a finite-grant transfer without DB reads or locks.
     *
     * On any rejection (incompatible pools, invalid/exceeded parent limit, unavailable or
     * foreign source grant, insufficient eligible quantity, or overflow), returns zero parts,
     * zero movements, unchanged pool balances, and the supplied $previousPlan intact.
     *
     * @param  list<GrantInput>  $grants
     * @param  list<string>  $sourceGrantIds
     * @param  list<ParentLimitInput>  $parentLimits
     * @param  array<string, mixed>|null  $previousPlan
     * @param  (callable(string): string)|null  $idGenerator
     * @return TransferPlan
     */
    public static function planTransfer(
        string $donorPoolId,
        string $recipientPoolId,
        string $donorPoolMeterId,
        string $recipientPoolMeterId,
        string $donorPoolMode,
        string $recipientPoolMode,
        string $donorPoolGranted,
        string $recipientPoolGranted,
        array $grants,
        string $quantity,
        DateTimeImmutable $at,
        Ref|string $beneficiary,
        string $transferOperation,
        array $sourceGrantIds = [],
        array $parentLimits = [],
        string $spaceId = '',
        string $sourceRef = '',
        ?DateTimeImmutable $recordedAt = null,
        ?array $previousPlan = null,
        ?callable $idGenerator = null,
    ): array {
        $donor = strtolower($donorPoolId);
        $recipient = strtolower($recipientPoolId);
        $atStamp = CatalogStore::timestamp($at);
        $recordedStamp = CatalogStore::timestamp($recordedAt ?? $at);
        $beneficiaryKey = $beneficiary instanceof Ref ? $beneficiary->key() : $beneficiary;

        $donorGranted = self::parseQuantity($donorPoolGranted);
        $recipientGranted = self::parseQuantity($recipientPoolGranted);
        $totalBefore = $donorGranted !== null && $recipientGranted !== null
            ? bcadd($donorGranted, $recipientGranted, 0)
            : null;

        $reject = static fn (string $reason, ?string $parentLimit = null, ?string $parentRemaining = null): array => self::rejectedTransfer(
            $reason, $transferOperation, $donor, $recipient, $quantity, $atStamp,
            $donorGranted, $recipientGranted, $totalBefore,
            $parentLimit === null ? null : self::parseQuantity($parentLimit),
            $parentRemaining === null ? null : self::parseQuantity($parentRemaining),
            $previousPlan,
        );

        if ($donor === $recipient) {
            return $reject('transfer_same_pool', null, null);
        }
        if ($donorPoolMeterId !== $recipientPoolMeterId
            || $donorPoolMode !== PoolMode::FiniteGrants->value
            || $recipientPoolMode !== PoolMode::FiniteGrants->value) {
            return $reject('transfer_pools_incompatible', null, null);
        }
        if ($donorGranted === null || $recipientGranted === null) {
            return $reject('invalid_pool_balance', null, null);
        }

        $parsedQuantity = self::parseQuantity($quantity);
        if ($parsedQuantity === null || $parsedQuantity === '0') {
            return $reject('invalid_quantity', null, null);
        }

        $parents = self::evaluateParentLimits($parentLimits, $at);
        if (! $parents['valid']) {
            return $reject($parents['reason'] ?? 'parent_limit_invalid', $parents['limit'], $parents['remaining']);
        }
        if ($parents['remaining'] !== null && bccomp($parsedQuantity, $parents['remaining'], 0) > 0) {
            return $reject('parent_limit_exceeded', $parents['limit'], $parents['remaining']);
        }

        $requestedIds = [];
        foreach ($sourceGrantIds as $id) {
            $normalized = strtolower(Ref::normalizeId($id));
            if ($normalized !== '') {
                $requestedIds[$normalized] = true;
            }
        }
        $requestedList = array_keys($requestedIds);
        sort($requestedList, SORT_STRING);

        $eligible = [];
        $matchedRequested = [];
        foreach ($grants as $grant) {
            $grantId = strtolower($grant['id']);
            $grantPoolId = isset($grant['pool_id']) ? strtolower($grant['pool_id']) : $donor;
            if ($grantPoolId !== $donor) {
                continue;
            }
            if ($requestedList !== [] && ! isset($requestedIds[$grantId])) {
                continue;
            }

            $startsAt = self::parseInstant($grant['starts_at']);
            $expiresAt = self::parseInstant($grant['expires_at']);
            $voidedAt = self::parseInstant($grant['voided_at'] ?? null);
            if ($startsAt === false || $expiresAt === false || $voidedAt === false) {
                continue;
            }

            $remaining = GrantLedger::remainingPure(
                $grant['granted'],
                array_key_exists('used', $grant) ? $grant['used'] : '0',
                $at,
                $startsAt,
                $expiresAt,
                array_key_exists('held', $grant) ? $grant['held'] : '0',
                array_key_exists('expired', $grant) ? $grant['expired'] : '0',
                array_key_exists('frozen', $grant) ? $grant['frozen'] : '0',
                $voidedAt,
            );
            if (! $remaining['valid'] || ! $remaining['active'] || $remaining['granted'] === null) {
                continue;
            }

            if ($requestedList !== []) {
                $matchedRequested[$grantId] = true;
            }
            $eligible[] = [
                'grant' => $grant,
                'id' => $grant['id'],
                'id_lower' => $grantId,
                'priority' => $grant['priority'] ?? 0,
                'granted' => $remaining['granted'],
                'available' => $remaining['available'],
                'expires_at' => $expiresAt,
                'expires_stamp' => $expiresAt === null ? null : CatalogStore::timestamp($expiresAt),
                'created_at' => self::parseInstant($grant['created_at'] ?? null),
                'created_raw' => is_string($grant['created_at'] ?? null) ? $grant['created_at'] : '',
            ];
        }

        if ($requestedList !== [] && count($matchedRequested) !== count($requestedList)) {
            return $reject('source_grant_unavailable', $parents['limit'], $parents['remaining']);
        }

        // Contractual depletion order matches QuotaStore::activeGrants():
        // priority ASC, expires_at ASC NULLS LAST, created_at ASC, id ASC.
        usort($eligible, static function (array $left, array $right): int {
            $byPriority = $left['priority'] <=> $right['priority'];
            if ($byPriority !== 0) {
                return $byPriority;
            }

            if ($left['expires_at'] === null && $right['expires_at'] !== null) {
                return 1;
            }
            if ($left['expires_at'] !== null && $right['expires_at'] === null) {
                return -1;
            }
            if ($left['expires_at'] !== null) {
                $byExpiry = $left['expires_at'] <=> $right['expires_at'];
                if ($byExpiry !== 0) {
                    return $byExpiry;
                }
            }

            if ($left['created_at'] instanceof DateTimeImmutable && $right['created_at'] instanceof DateTimeImmutable) {
                $byCreated = $left['created_at'] <=> $right['created_at'];
                if ($byCreated !== 0) {
                    return $byCreated;
                }
            } else {
                $byCreatedRaw = strcmp($left['created_raw'], $right['created_raw']);
                if ($byCreatedRaw !== 0) {
                    return $byCreatedRaw;
                }
            }

            return strcmp($left['id_lower'], $right['id_lower']);
        });

        $left = $parsedQuantity;
        $selected = [];
        foreach ($eligible as $candidate) {
            $take = MinorUnits::min($left, $candidate['available']);
            if ($take !== '0') {
                $selected[] = ['candidate' => $candidate, 'take' => $take];
                $left = bcsub($left, $take, 0);
            }
            if ($left === '0') {
                break;
            }
        }

        if ($left !== '0' || bccomp($donorGranted, $parsedQuantity, 0) < 0) {
            return $reject('insufficient_grants', $parents['limit'], $parents['remaining']);
        }

        $donorAfter = bcsub($donorGranted, $parsedQuantity, 0);
        $recipientAfter = bcadd($recipientGranted, $parsedQuantity, 0);
        if (strlen($recipientAfter) > 38) {
            return $reject('quantity_overflow', $parents['limit'], $parents['remaining']);
        }

        $parts = [];
        $donorUpdates = [];
        $recipientGrants = [];
        $movements = [];
        $deltaSum = '0';

        foreach ($selected as $entry) {
            $candidate = $entry['candidate'];
            $grant = $candidate['grant'];
            $take = $entry['take'];
            $pair = CanonicalJson::commandDigest(['transfer' => $transferOperation, 'source_grant' => $candidate['id']]);
            $recipientGrantId = $idGenerator !== null ? $idGenerator($pair) : self::deterministicUuid($pair);
            $negativeTake = bcsub('0', $take, 0);

            $donorUpdates[] = [
                'grant_id' => $candidate['id'],
                'granted_before' => $candidate['granted'],
                'granted_after' => bcsub($candidate['granted'], $take, 0),
                'taken' => $take,
            ];

            $recipientGrants[] = [
                'space_id' => $spaceId,
                'id' => $recipientGrantId,
                'pool_id' => $recipient,
                'occurrence_key' => 'transfer:'.$pair,
                'beneficiary_ref' => $beneficiaryKey,
                'agreement_revision' => $grant['agreement_revision'] ?? '',
                'schedule_ref' => $grant['schedule_ref'] ?? null,
                'funding_evidence' => $grant['funding_evidence'] ?? '',
                'initial_minor' => $take,
                'granted' => $take,
                'priority' => $candidate['priority'],
                'starts_at' => $atStamp,
                'expires_at' => $candidate['expires_stamp'],
                'created_at' => $recordedStamp,
            ];

            $movements[] = [
                'space_id' => $spaceId,
                'transfer_ref' => $pair,
                'source_ref' => $sourceRef,
                'effective_at' => $atStamp,
                'effect_key' => 'transfer_out:'.$pair,
                'kind' => 'transfer_out',
                'pool_id' => $donor,
                'grant_id' => $candidate['id'],
                'delta_granted' => $negativeTake,
            ];
            $movements[] = [
                'space_id' => $spaceId,
                'transfer_ref' => $pair,
                'source_ref' => $sourceRef,
                'effective_at' => $atStamp,
                'effect_key' => 'transfer_in:'.$pair,
                'kind' => 'transfer_in',
                'pool_id' => $recipient,
                'grant_id' => $recipientGrantId,
                'delta_granted' => $take,
            ];
            $deltaSum = bcadd(bcadd($deltaSum, $negativeTake, 0), $take, 0);

            $parts[] = [
                'source_grant_id' => $candidate['id'],
                'grant_id' => $recipientGrantId,
                'quantity' => $take,
                'transfer_ref' => $pair,
                'expires_at' => $candidate['expires_stamp'],
            ];
        }

        $totalAfter = bcadd($donorAfter, $recipientAfter, 0);
        $effectivePlan = [
            'operation_ref' => $transferOperation,
            'donor_pool_id' => $donor,
            'recipient_pool_id' => $recipient,
            'quantity' => $parsedQuantity,
            'at' => $atStamp,
            'parts' => $parts,
            'donor_pool_granted_after' => $donorAfter,
            'recipient_pool_granted_after' => $recipientAfter,
        ];

        return [
            'ok' => true,
            'reason' => null,
            'operation_ref' => $transferOperation,
            'donor_pool_id' => $donor,
            'recipient_pool_id' => $recipient,
            'requested_quantity' => $parsedQuantity,
            'at' => $atStamp,
            'donor_pool_granted_before' => $donorGranted,
            'donor_pool_granted_after' => $donorAfter,
            'recipient_pool_granted_before' => $recipientGranted,
            'recipient_pool_granted_after' => $recipientAfter,
            'total_pool_granted_before' => $totalBefore,
            'total_pool_granted_after' => $totalAfter,
            'parent_limit' => $parents['limit'],
            'parent_remaining' => $parents['remaining'],
            'parts' => $parts,
            'donor_updates' => $donorUpdates,
            'recipient_grants' => $recipientGrants,
            'movements' => $movements,
            'movement_delta_sum' => $deltaSum,
            'retained_previous_plan' => false,
            'effective_plan' => $effectivePlan,
        ];
    }

    /**
     * Pure replacement-grant validation without DB reads or locks.
     *
     * Verifies pair completeness ($replacedGrantId, $amendmentRef), same-pool ownership
     * of the replaced grant, idempotent replay by replacement pair or occurrence key,
     * and 38-digit pool granted overflow.
     *
     * @param  list<array{id: string, pool_id: string, replaced_grant_id?: ?string, amendment_ref?: ?string, occurrence_key?: ?string}>  $existingGrants
     * @return array{
     *     ok: bool,
     *     replayed: bool,
     *     reason: ?string,
     *     grant_id: ?string,
     *     occurrence_key: ?string,
     *     pool_granted_before: ?numeric-string,
     *     pool_granted_after: ?numeric-string,
     *     movements: list<array{kind: 'grant_issue', pool_id: string, delta_granted: numeric-string}>
     * }
     */
    public static function planReplacement(
        string $targetPoolId,
        string $poolGranted,
        string $beneficiaryRef,
        string $occurrence,
        string $quantity,
        ?string $replacedGrantId,
        ?string $amendmentRef,
        array $existingGrants,
    ): array {
        $pool = strtolower($targetPoolId);
        $grantedBefore = self::parseQuantity($poolGranted);
        $parsedQuantity = self::parseQuantity($quantity);
        $reject = static fn (string $reason): array => [
            'ok' => false,
            'replayed' => false,
            'reason' => $reason,
            'grant_id' => null,
            'occurrence_key' => null,
            'pool_granted_before' => $grantedBefore,
            'pool_granted_after' => $grantedBefore,
            'movements' => [],
        ];

        if ($occurrence === '' || $amendmentRef === '' || (($replacedGrantId === null) !== ($amendmentRef === null))) {
            return $reject('invalid_replacement_pair');
        }
        if ($grantedBefore === null || $parsedQuantity === null) {
            return $reject('invalid_quantity');
        }

        $normalizedReplaced = $replacedGrantId === null ? null : strtolower($replacedGrantId);
        $normalizedAmendment = Ref::normalizeId($amendmentRef);
        $normalizedOccurrence = Ref::normalizeId($occurrence);

        if ($normalizedReplaced !== null) {
            $originalFoundInPool = false;
            $existingReplacementId = null;
            foreach ($existingGrants as $row) {
                $rowPool = strtolower($row['pool_id']);
                $rowId = strtolower($row['id']);
                if ($rowId === $normalizedReplaced && $rowPool === $pool) {
                    $originalFoundInPool = true;
                }
                if ($rowPool === $pool
                    && isset($row['replaced_grant_id']) && strtolower($row['replaced_grant_id']) === $normalizedReplaced
                    && ($row['amendment_ref'] ?? null) === $normalizedAmendment) {
                    $existingReplacementId = $row['id'];
                }
            }
            if (! $originalFoundInPool) {
                return $reject('replacement_grant_pool_mismatch');
            }
            if ($existingReplacementId !== null) {
                return [
                    'ok' => true,
                    'replayed' => true,
                    'reason' => null,
                    'grant_id' => $existingReplacementId,
                    'occurrence_key' => null,
                    'pool_granted_before' => $grantedBefore,
                    'pool_granted_after' => $grantedBefore,
                    'movements' => [],
                ];
            }
        }

        $occurrenceKey = CanonicalJson::commandDigest([
            'pool_id' => $pool,
            'beneficiary_ref' => $beneficiaryRef,
            'occurrence' => $normalizedOccurrence,
            'replaced_grant_id' => $normalizedReplaced,
            'amendment_ref' => $normalizedAmendment,
        ]);

        foreach ($existingGrants as $row) {
            if (strtolower($row['pool_id']) === $pool && ($row['occurrence_key'] ?? null) === $occurrenceKey) {
                return [
                    'ok' => true,
                    'replayed' => true,
                    'reason' => null,
                    'grant_id' => $row['id'],
                    'occurrence_key' => $occurrenceKey,
                    'pool_granted_before' => $grantedBefore,
                    'pool_granted_after' => $grantedBefore,
                    'movements' => [],
                ];
            }
        }

        $totalAfter = bcadd($grantedBefore, $parsedQuantity, 0);
        if (strlen($totalAfter) > 38) {
            return $reject('quantity_overflow');
        }

        return [
            'ok' => true,
            'replayed' => false,
            'reason' => null,
            'grant_id' => self::deterministicUuid($occurrenceKey),
            'occurrence_key' => $occurrenceKey,
            'pool_granted_before' => $grantedBefore,
            'pool_granted_after' => $totalAfter,
            'movements' => [
                ['kind' => 'grant_issue', 'pool_id' => $pool, 'delta_granted' => $parsedQuantity],
            ],
        ];
    }

    /**
     * @param  ?numeric-string  $donorGranted
     * @param  ?numeric-string  $recipientGranted
     * @param  ?numeric-string  $totalBefore
     * @param  ?numeric-string  $parentLimit
     * @param  ?numeric-string  $parentRemaining
     * @param  array<string, mixed>|null  $previousPlan
     * @return TransferPlan
     */
    private static function rejectedTransfer(
        string $reason,
        string $transferOperation,
        string $donor,
        string $recipient,
        string $quantity,
        string $atStamp,
        ?string $donorGranted,
        ?string $recipientGranted,
        ?string $totalBefore,
        ?string $parentLimit,
        ?string $parentRemaining,
        ?array $previousPlan,
    ): array {
        return [
            'ok' => false,
            'reason' => $reason,
            'operation_ref' => $transferOperation,
            'donor_pool_id' => $donor,
            'recipient_pool_id' => $recipient,
            'requested_quantity' => $quantity,
            'at' => $atStamp,
            'donor_pool_granted_before' => $donorGranted,
            'donor_pool_granted_after' => $donorGranted,
            'recipient_pool_granted_before' => $recipientGranted,
            'recipient_pool_granted_after' => $recipientGranted,
            'total_pool_granted_before' => $totalBefore,
            'total_pool_granted_after' => $totalBefore,
            'parent_limit' => $parentLimit,
            'parent_remaining' => $parentRemaining,
            'parts' => [],
            'donor_updates' => [],
            'recipient_grants' => [],
            'movements' => [],
            'movement_delta_sum' => '0',
            'retained_previous_plan' => $previousPlan !== null,
            'effective_plan' => $previousPlan,
        ];
    }

    /** @return numeric-string|null */
    private static function parseQuantity(string $value): ?string
    {
        try {
            return MinorUnits::validate($value);
        } catch (\InvalidArgumentException) {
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

    private static function deterministicUuid(string $digest): string
    {
        $hex = hash('sha256', 'tariffler:grant:'.$digest);
        $timeHi = sprintf('%04x', (hexdec(substr($hex, 12, 4)) & 0x0FFF) | 0x5000);
        $clockSeq = sprintf('%04x', (hexdec(substr($hex, 16, 4)) & 0x3FFF) | 0x8000);

        return substr($hex, 0, 8).'-'.substr($hex, 8, 4).'-'.$timeHi.'-'.$clockSeq.'-'.substr($hex, 20, 12);
    }
}
