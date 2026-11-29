<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\Query\Builder;
use Illuminate\Support\Str;
use InvalidArgumentException;
use LogicException;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AuthorityProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandEffect;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Enums\ReservationState;

/**
 * @internal
 *
 * @phpstan-import-type Consent from QuotaStore
 * @phpstan-import-type Grant from QuotaStore
 *
 * @phpstan-type Reservation stdClass&object{id: string, space_id: string, source_ref: string, operation_key: string, work_ref: string, snapshot_id: string, state: string, lease_until: string, fence: int, state_version: int, dispatch_attempt: ?string}
 * @phpstan-type Part array{meter_id: string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: numeric-string, billable_max: numeric-string}
 * @phpstan-type StoredPart stdClass&object{id: string, pool_id: ?string, grant_id: ?string, binding_window_id: ?string, consent_window_id: ?string, included_max: numeric-string, billable_max: numeric-string}
 * @phpstan-type Window stdClass&object{id: string, export_partition: string, period_ref: string, starts_at: string, ends_at: string, status: string, basis_refs: string}
 * @phpstan-type Snapshot stdClass&object{query: object{beneficiary: stdClass, context: ?string, feature: string, seller: ?stdClass, environment: ?string}, coverage: stdClass, admitted_until: string, meter: object{id: string}, binding_id: string, billable_max: numeric-string, consent?: object{id: string, billing_route_version: string}}
 */
final readonly class UsageStore
{
    public function __construct(private QuotaStore $quotas, private AuthorityHeads $authority) {}

    public function table(PostgresConnection $db, string $table, string $space): Builder
    {
        return $db->table($table)->useWritePdo()->where('space_id', $space);
    }

    public function outsideTransaction(): PostgresConnection
    {
        $direct = CentralConnection::database(direct: true);
        if (CentralConnection::database()->transactionLevel() > 0 || $direct->transactionLevel() > 0) {
            throw new LogicException('Usage commands require an independent commit.');
        }

        return $direct;
    }

    public static function uuid(string $id): string
    {
        if (! Str::isUuid($id)) {
            throw new InvalidArgumentException('Usage commands require a UUID for the resource ID.');
        }

        return strtolower($id);
    }

    /** @param array<string, mixed> $payload */
    public static function matchIdentity(CommandIdentity $identity, AccessQuery $query, string $kind, array $payload): void
    {
        self::uuid($query->space->externalId);
        $expected = CommandIdentity::fromPayload($query->space, $identity->source, $kind, $identity->operationKey, $payload);
        if ($query->knownAt !== null || $query->knownEpoch !== null || $identity->space->key() !== $query->space->key()
            || $identity->kind !== $kind || ! hash_equals($expected->inputDigest, $identity->inputDigest)) {
            throw new InvalidArgumentException('Usage commands require current knowledge and an identity for the exact payload.');
        }
    }

    /** @return array<string, mixed> */
    public static function context(AccessQuery $query): array
    {
        return [
            'actor' => $query->actor, 'beneficiary' => $query->beneficiary, 'feature' => $query->featureKey,
            'context' => $query->serviceContext, 'seller' => $query->seller, 'environment' => $query->environment,
            'effective_at' => $query->effectiveAt === null ? null : CatalogStore::timestamp($query->effectiveAt),
        ];
    }

    public static function currentQuery(AccessQuery $query): AccessQuery
    {
        return new AccessQuery(
            $query->space, $query->actor, $query->beneficiary, $query->featureKey, $query->serviceContext,
            seller: $query->seller, environment: $query->environment,
        );
    }

    /** @return array<string, mixed> */
    public static function coverageKey(CoverageDecision $decision): array
    {
        return [
            'assignment_id' => $decision->assignmentId, 'assignment_revision_id' => $decision->assignmentRevisionId,
            'plan_version_id' => $decision->planVersionId, 'term_id' => $decision->termId, 'origin_version_id' => $decision->originVersionId,
            'scope_ref' => $decision->scopeRef, 'selector' => $decision->coverageSelector, 'funding_mode' => $decision->fundingMode?->value,
            'included_basis' => $decision->includedFunding, 'overage_basis' => $decision->overageFunding, 'payer' => $decision->payerRef,
            'rule_state' => $decision->ruleState?->value, 'limit' => $decision->limitMinor,
        ];
    }

    public static function sameCoverage(CoverageDecision $original, CoverageDecision $current): bool
    {
        return $current->outcome === DecisionOutcome::Allow
            && CanonicalJson::encode(self::coverageKey($original)) === CanonicalJson::encode(self::coverageKey($current));
    }

    /**
     * @param  Consent  $consent
     * @return array<string, mixed>
     */
    public static function consentSnapshot(stdClass $consent): array
    {
        $snapshot = array_intersect_key((array) $consent, array_flip([
            'id', 'consent_key', 'revision', 'bucket_key', 'agreement_revision', 'billing_route_version', 'mode',
            'unit', 'cap_minor', 'calendar_version', 'evidence_digest', 'valid',
        ]));

        return $snapshot + [
            'overage_basis_ref' => Ref::fromKey($consent->overage_basis_ref), 'payer_ref' => Ref::fromKey($consent->payer_ref),
            'signer_ref' => Ref::fromKey($consent->signer_ref), 'agreement_ref' => Ref::fromKey($consent->agreement_ref),
            'component_ref' => Ref::fromKey($consent->component_ref), 'price_ref' => Ref::fromKey($consent->price_ref),
            'calendar_ref' => Ref::fromKey($consent->calendar_ref), 'evidence_ref' => Ref::fromKey($consent->evidence_ref),
        ];
    }

    public function checkProof(
        PostgresConnection $db, CommandIdentity $identity, AccessQuery $query, AuthorityProof $proof, bool $lock = false,
    ): ?DecisionReason {
        if (! AuthorityHeads::binds($proof, $query, $identity->kind, $identity->operationKey)) {
            return DecisionReason::AuthorityUnavailable;
        }
        foreach ($proof->evidences as $evidence) {
            if (! hash_equals($identity->inputDigest, $evidence->digest ?? '')) {
                return DecisionReason::AuthorityUnavailable;
            }
        }

        return $this->authority->check(
            $db, $identity->space->externalId, $proof->evidences, $identity->kind, CommandJournal::now($db), lock: $lock,
        );
    }

    public static function refused(PostgresConnection $db, CommandIdentity $identity, DecisionReason|string $reason): ReservationReceipt
    {
        $outcome = $reason instanceof DecisionReason ? DecideAccess::failure($reason)->outcome : null;

        return new ReservationReceipt(new CommandReceipt(
            $identity->space->externalId, $identity->source, $identity->kind, $identity->operationKey, $identity->inputDigest,
            CommandResultCode::Rejected, false, null,
            ['reason' => $reason instanceof DecisionReason ? $reason->value : $reason, 'outcome' => $outcome?->value],
            CommandJournal::now($db),
        ));
    }

    public static function reject(string $reason, ?DecisionOutcome $outcome = null): CommandEffect
    {
        return new CommandEffect(CommandResultCode::Rejected, body: ['reason' => $reason, 'outcome' => $outcome?->value]);
    }

    /**
     * @param  non-empty-list<Ref>  $bases
     * @return list<Window>
     */
    public function lockWindows(PostgresConnection $db, string $space, array $bases, DateTimeImmutable $at): array
    {
        $instant = CatalogStore::timestamp($at);
        $query = $this->table($db, 'trf_stream_windows', $space)->where('starts_at', '<=', $instant)->where('ends_at', '>', $instant);
        $query->where(function (Builder $query) use ($bases): void {
            foreach ($bases as $basis) {
                $query->orWhereJsonContains('basis_refs', [$basis->key()]);
                $query->orWhereJsonContains('basis_refs', [json_decode($basis->key(), flags: JSON_THROW_ON_ERROR)]);
            }
        });

        /** @var list<Window> */
        return $query->orderBy('id')->lock('for share')->get()->all();
    }

    /**
     * @param  list<Window>  $windows
     * @return list<Window>
     */
    public static function workWindows(array $windows, Ref $included, ?Ref $paid): array
    {
        $includedFound = false;
        $paidFound = $paid === null;
        $work = [];
        foreach ($windows as $window) {
            /** @var list<string|stdClass> $refs */
            $refs = json_decode($window->basis_refs, flags: JSON_THROW_ON_ERROR);
            $keys = array_map(static fn (string|stdClass $ref): string => is_string($ref) ? $ref : CanonicalJson::encode($ref), $refs);
            $hasIncluded = in_array($included->key(), $keys, true);
            $hasPaid = $paid !== null && in_array($paid->key(), $keys, true);
            $includedFound = $includedFound || $hasIncluded;
            $paidFound = $paidFound || $hasPaid;
            if ($hasIncluded || $hasPaid) {
                $work[] = $window;
            }
        }

        return $includedFound && $paidFound ? $work : [];
    }

    /** @return list<Window> */
    public function lockReservationWindows(PostgresConnection $db, string $space, string $id): array
    {
        $work = $this->table($db, 'trf_window_work', $space)->where('reservation_id', $id)->select('stream_window_id');

        /** @var list<Window> */
        return $this->table($db, 'trf_stream_windows', $space)->whereIn('id', $work)->orderBy('id')->lock('for share')->get()->all();
    }

    /** @return Reservation|null */
    public function reservation(PostgresConnection $db, string $space, string $id, bool $lock = false): ?stdClass
    {
        $query = $this->table($db, 'trf_reservations', $space)->where('id', $id);
        if ($lock) {
            $query->lock('for no key update');
        }

        /** @var Reservation|null */
        return $query->first();
    }

    /**
     * @param  Reservation  $row
     * @param  array{dispatch_attempt?: ?string, lease_until?: string}  $changes
     * @return Reservation
     */
    public function cas(PostgresConnection $db, stdClass $row, ReservationState $state, array $changes = []): stdClass
    {
        $changes += ['state' => $state->value, 'state_version' => $row->state_version + 1, 'fence' => $row->fence + 1];
        $updated = $this->table($db, 'trf_reservations', $row->space_id)->where([
            'id' => $row->id, 'state' => $row->state, 'state_version' => $row->state_version, 'fence' => $row->fence,
        ])->update($changes);
        if ($updated !== 1) {
            throw new LogicException('The locked reservation changed before CAS.');
        }

        $row->state = $changes['state'];
        $row->state_version = $changes['state_version'];
        $row->fence = $changes['fence'];
        $row->lease_until = $changes['lease_until'] ?? $row->lease_until;
        $row->dispatch_attempt = $changes['dispatch_attempt'] ?? $row->dispatch_attempt;

        return $row;
    }

    /**
     * @param  Reservation  $row
     * @return array<string, mixed>
     */
    public static function stateBody(stdClass $row): array
    {
        return [
            'state' => $row->state, 'snapshot_id' => $row->snapshot_id, 'lease_until' => $row->lease_until,
            'fence' => $row->fence, 'state_version' => $row->state_version, 'attempt' => $row->dispatch_attempt,
        ];
    }

    /**
     * @param  Reservation  $row
     * @return Snapshot
     */
    public function snapshot(PostgresConnection $db, stdClass $row): stdClass
    {
        /** @var string $body */
        $body = $this->table($db, 'trf_decision_snapshots', $row->space_id)->where('id', $row->snapshot_id)->value('body');

        /** @var Snapshot */
        return CanonicalJson::decodeStoredObject($body);
    }

    /**
     * @param  non-empty-list<Window>  $windows
     * @param  array<string, mixed>  $snapshot
     * @param  list<Part>  $parts
     */
    public function hold(
        PostgresConnection $db, CommandIdentity $identity, DateTimeImmutable $at, int $epoch, Ref $basis,
        string $period, array $windows, array $snapshot, array $parts, DateTimeImmutable $lease, string $included, string $billable,
    ): CommandEffect {
        $space = $identity->space->externalId;
        $snapshotId = (string) Str::uuid();
        $id = (string) Str::uuid();
        $position = [
            'space_id' => $space, 'id' => $snapshotId, 'format_version' => 1, 'effective_at' => CatalogStore::timestamp($at),
            'known_seq' => $epoch, 'original_basis_ref' => $basis->key(), 'period_ref' => $period,
        ];
        $body = CanonicalJson::encodeStoredObject((object) (['known_seq' => (string) $epoch] + $position + $snapshot));
        $db->table('trf_decision_snapshots')->insert($position + [
            'body' => $body, 'digest' => hash('sha256', $body),
        ]);
        $reservation = [
            'space_id' => $space, 'id' => $id, 'source_ref' => $identity->source->key(), 'operation_key' => $identity->operationKey,
            'work_ref' => $identity->operationKey, 'snapshot_id' => $snapshotId, 'state' => ReservationState::Held->value,
            'lease_until' => CatalogStore::timestamp($lease), 'fence' => 1, 'state_version' => 1, 'dispatch_attempt' => null,
        ];
        $db->table('trf_reservations')->insert($reservation);
        foreach ($windows as $window) {
            $db->table('trf_window_work')->insert(['space_id' => $space, 'stream_window_id' => $window->id, 'reservation_id' => $id]);
        }
        foreach ($parts as $ordinal => $part) {
            $row = QuotaStore::row($space, $part + ['reservation_id' => $id, 'ordinal' => $ordinal + 1]);
            $db->table('trf_reservation_parts')->insert($row);
            /** @var StoredPart $stored */
            $stored = (object) $row;
            $this->move($db, $space, $stored, $identity->source, $at, 'reserve', $part['included_max'], $part['billable_max'], '0');
        }

        return new CommandEffect(ref: $id, body: self::stateBody((object) $reservation) + [
            'included_max' => $included, 'billable_max' => $billable,
        ]);
    }

    /** @param Reservation $row */
    public function returnHold(PostgresConnection $db, stdClass $row, Ref $source, string $kind): void
    {
        $space = $row->space_id;
        /** @var list<StoredPart> $parts */
        $parts = $this->table($db, 'trf_reservation_parts', $space)->where('reservation_id', $row->id)->orderBy('ordinal')->get()->all();
        $pools = self::resourceIds($parts, 'pool_id');
        if ($pools !== []) {
            $this->quotas->lockPools($db, $space, $pools);
        }
        $this->lockResource($db, $space, 'trf_binding_windows', self::resourceIds($parts, 'binding_window_id'));
        /** @var array<string, Grant> $grants */
        $grants = $this->lockResource($db, $space, 'trf_grants', self::resourceIds($parts, 'grant_id'));
        $this->lockResource($db, $space, 'trf_consent_windows', self::resourceIds($parts, 'consent_window_id'));
        $at = CommandJournal::now($db);
        foreach ($parts as $part) {
            $grant = $grants[$part->grant_id] ?? null;
            $expired = $grant !== null && (($grant->expires_at !== null && $at >= new DateTimeImmutable($grant->expires_at))
                || ($grant->voided_at !== null && $at >= new DateTimeImmutable($grant->voided_at)));
            $this->move($db, $space, $part, $source, $at, $kind, bcsub('0', $part->included_max, 0),
                bcsub('0', $part->billable_max, 0), $expired ? $part->included_max : '0');
        }
    }

    /**
     * @param  list<StoredPart>  $parts
     * @param  'pool_id'|'binding_window_id'|'grant_id'|'consent_window_id'  $field
     * @return list<string>
     */
    private static function resourceIds(array $parts, string $field): array
    {
        return array_values(array_unique(array_filter(array_column($parts, $field))));
    }

    /**
     * @param  list<string>  $ids
     * @return array<string, stdClass>
     */
    private function lockResource(PostgresConnection $db, string $space, string $table, array $ids): array
    {
        if ($ids === []) {
            return [];
        }
        /** @var list<stdClass&object{id: string}> $rows */
        $rows = $this->table($db, $table, $space)->whereIn('id', $ids)->orderBy('id')->lock('for no key update')->get()->all();

        return array_column($rows, null, 'id');
    }

    /**
     * @param  StoredPart  $part
     * @param  numeric-string  $included
     * @param  numeric-string  $billable
     * @param  numeric-string  $expired
     */
    private function move(
        PostgresConnection $db, string $space, stdClass $part, Ref $source, DateTimeImmutable $at, string $kind,
        string $included, string $billable, string $expired,
    ): void {
        foreach ([
            'trf_pool_balances' => ['pool_id', $part->pool_id, $included, $expired],
            'trf_binding_windows' => ['id', $part->binding_window_id, $included, '0'],
            'trf_grants' => ['id', $part->grant_id, $included, $expired],
            'trf_consent_windows' => ['id', $part->consent_window_id, $billable, '0'],
        ] as $table => [$key, $id, $held, $closed]) {
            if ($id !== null) {
                $row = $this->table($db, $table, $space)->where($key, $id);
                /** @var object{held: numeric-string, expired: numeric-string} $current */
                $current = $row->sole();
                $values = ['held' => bcadd($current->held, $held, 0)];
                if ($closed !== '0') {
                    $values['expired'] = bcadd($current->expired, $closed, 0);
                }
                $row->update($values);
            }
        }
        $db->table('trf_movements')->insert([
            'space_id' => $space, 'effect_key' => $kind.':'.$part->id, 'kind' => $kind, 'source_ref' => $source->key(),
            'reservation_part_id' => $part->id, 'pool_id' => $part->pool_id, 'grant_id' => $part->grant_id,
            'binding_window_id' => $part->binding_window_id, 'consent_window_id' => $part->consent_window_id,
            'delta_held' => $included, 'delta_expired' => $expired, 'cap_held_delta' => $billable,
            'limit_held_delta' => $part->binding_window_id === null ? '0' : $included, 'effective_at' => CatalogStore::timestamp($at),
        ]);
    }
}
