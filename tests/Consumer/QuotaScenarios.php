<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use RuntimeException;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\BillableFeedV2;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Contracts\UsageTransitionGuard;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableLine;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\FeedAcknowledgementRequest;
use Tariffler\Quotas\Data\FeedScope;
use Tariffler\Quotas\Data\GaugeSample;
use Tariffler\Quotas\Data\GaugeSeries;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Delivery\DatabaseBillableFeed;
use Tariffler\Quotas\Delivery\DatabaseDeliveryEvidence;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\FeedAckOutcome;
use Tariffler\Quotas\Enums\FeedPositionStatus;
use Tariffler\Quotas\Enums\GaugeMetric;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Enums\MeterAggregation;
use Tariffler\Quotas\Enums\PoolMode;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\StreamStore;
use Tariffler\Quotas\Storage\UsageStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use Tariffler\Sponsorship\Coverage\SetCoverage;
use Tariffler\Tests\Consumer\ConsumerData as Fixture;
use Tariffler\Tests\Consumer\QuotaFixture as Check;

final readonly class QuotaScenarios
{
    /** @param (Closure(string): void)|null $tenant */
    public function __construct(private Container $app, private QuotaSandbox $sandbox, private bool $sponsored, private ?Closure $tenant = null) {}

    public function direct(): array
    {
        $f = $this->fixture();
        $school = $f->query('B')->beneficiary;
        $basis = Fixture::ref('basis', 'B');
        $assignment = $f->assign('B', $school, 0, $basis, $school);
        $f->assign('lower', $school, 5, Fixture::ref('basis', 'lower'), $school);
        $pool = $f->pool('B');
        $f->bind('B', $assignment, $basis, 'direct', $pool, '100');
        $f->consent($basis, $school, '0');
        $this->issue($f, $pool, '100');
        $end = $f->start->modify('+1 month');
        $window = $f->window('november', $f->start, $end, $basis);

        $decider = $this->app->make(DecideAccess::class);
        $first = $decider->decide($f->query('B'));
        Check::same([DecisionReason::SelfPay, $assignment, $school->key(), $basis->key()],
            [$first->reason, $first->assignmentId, $first->scopeRef?->key(), $first->includedFunding?->key()], 'Direct ranking');
        $reserved = $f->reserve('B', 'self-pay', '10');
        Check::result($reserved->command);
        $snapshot = CanonicalJson::decodeStoredObject($f->db->table('trf_decision_snapshots')->where('id', $reserved->snapshotId)->value('body'));
        Check::same($pool, $snapshot->pool_id, 'Binding selected by assignment and scope');
        $sent = $f->dispatch('B', 'self-pay', $reserved);
        Check::same(true, $sent->dispatchAuthorized, 'Self-pay dispatch');
        $settled = $f->settle('B', $sent, $f->fact($sent, 'self-pay', '10', $this->position($window, 'november', '1')));
        self::split(['10', '0', '0'], $settled);
        Check::same('consent_cap_exceeded', $f->reserve('B', 'cap-zero', '91')->reason, 'Zero cap refuses the entire reserve');

        $current = $f->db->table('trf_reservations')->where('space_id', $f->space)->count();
        $f->assign('tie', $school, 0, Fixture::ref('basis', 'other-contract'), $school);
        $tied = $decider->decide($f->query('B'));
        Check::same([DecisionOutcome::Unresolved, DecisionReason::AmbiguousCoverage], [$tied->outcome, $tied->reason], 'Equal direct ranks');
        Check::same('ambiguous_coverage', $f->reserve('B', 'ambiguous', '1')->reason, 'Ambiguity before hold');
        Check::same($current, $f->db->table('trf_reservations')->where('space_id', $f->space)->count(), 'Ambiguity leaves holds unchanged');
        $f->block('B');
        Check::same('local_block', $f->reserve('B', 'blocked', '1')->reason, 'Local veto precedes coverage');
        Check::same($current, $f->db->table('trf_reservations')->where('space_id', $f->space)->count(), 'Local veto creates no hold');

        return ['reason' => $first->reason->value, 'scope' => $school->externalId, 'split' => ['10', '0', '0'], 'tie' => $tied->reason->value,
            'source_window' => (new SourceWindowScenario($this->app, $this->sandbox))->run()];
    }

    public function shared(): array
    {
        [$f, $pool, $basis, $paid, $grant, $window, $end] = $this->sharedFixture();
        $coverage = $this->app->make(DecideAccess::class)->decide($f->query('B'));
        $at = $f->clock->now();
        $a = $this->send($f, 'A', 'A', '800', ['800', '0']);
        $b = $this->send($f, 'B', 'B', '500', ['200', '300']);
        Check::same($at->modify('+60 seconds')->format('c'), $a->leaseUntil?->format('c'), 'Dispatch lease uses fixture clock');
        $one = $this->position($window, 'november', '1');
        $two = $this->position($window, 'november', '2');
        $three = $this->position($window, 'november', '3');
        $four = $this->position($window, 'november', '4');
        $source = Fixture::ref('source', 'quota-worker');
        $factA = $f->fact($a, 'A', '800', $one);
        $factB = $f->fact($b, 'B', '500', $three);
        $result = $f->settle('B', $b, $factB);
        self::split(['200', '300', '0'], $result);
        Check::same($paid->key(), $result->originalBasis?->key(), 'Contract attached to B export');
        $payer = $this->sponsored ? 'B' : 'self-pay';
        Check::same($payer, $result->commercialMapping['billingAccountRef']['external_id'], 'S4 billing account');
        $replayed = $f->settle('B', $b, $factB);
        Check::same([true, $result->revisionId], [$replayed->replayed, $replayed->revisionId], 'Recover lost settlement response');
        $conflict = $f->settle('B', $b, $f->fact($b, 'B', '499', $three));
        Check::same(CommandResultCode::IdempotencyConflict, $conflict->command->resultCode, 'Conflicting settlement payload');
        Check::same('consent_cap_exceeded', $f->reserve('B', 'beyond-school-cap', '1')->reason, 'B cannot spend beyond the school cap');

        $feed = $this->app->make(BillableFeed::class);
        [$old] = $feed->listWindows($f->space);
        $initialLines = $feed->readAfter($old);
        Check::same(1, count($initialLines), 'Only B exports');
        [$line] = $initialLines;
        $export = CanonicalJson::decodeStoredObject($line->payload);
        Check::same([$result->factId, '1', '300'], [$export->usage_fact_id, $line->exportRevision, $line->quantity], 'B initial export');
        $read = $this->app->make(ReadUsage::class);
        $this->enterTenant('A');
        Check::same(['reason' => 'fact_unavailable'], $read->explain($factB, 1, $f->query('A')), 'A cannot read B fact');
        $this->enterTenant('B');
        Check::same('300', $read->explain($factB, 1, $f->query('B'))['billable'], 'B reads own fact');

        $acks = new QuotaAcknowledgements;
        $this->app->instance(DeliveryEvidence::class, $acks);
        $seal = $this->app->make(SealWindow::class);
        $inputs = $this->app->make(RecordSourceInput::class);
        $repair = Fixture::ref('repair', 'replay-2');
        $pairs = self::pairs($one, $two, $three);
        Check::same(true, $inputs->attest($f->space, $window, 'worker/november', $source, 1, '1', '3', '3',
            DeliveryDigest::pairs($pairs), $end, $repair), 'Source attestation');

        $f->advance('+15 minutes');
        Check::same($end->format('c'), $f->clock->now()->format('c'), 'Month boundary');
        [$pending] = ($this->app->make(SweepReservations::class))();
        Check::same([$a->reservationId, ReservationState::PendingReconciliation], [$pending->reservationId, $pending->state], 'Old work remains unknown');
        Check::same('open_window_work', $seal->seal($f->space, $window)->reason, 'Unknown blocks seal');
        $decemberGrant = $this->issue($f, $pool, '120', 'december', $end, $end->modify('+1 month'));
        $new = $f->window('december', $end, $end->modify('+1 month'), $basis, $paid);
        $newHold = $this->send($f, 'B', 'december', '10', ['10', '0']);
        $movements = $f->db->table('trf_movements')->where('space_id', $f->space);
        $atBoundary = $this->projectionEvidence($f, [
            'pool' => [['1120', '810', '200', '0']],
            'grant' => [['1000', '800', '200', '0'], ['120', '10', '0', '0']],
            'sublimit' => [['A', '800', '800', '0'], ['B', '500', '0', '200'], ['B', '500', '10', '0']],
            'consent' => [['300', '0', '300'], ['300', '0', '0']],
        ]);
        Check::same('800', $f->db->table('trf_grants')->where('id', $grant)->value('held'), 'Old lot retains unknown');
        Check::same('10', $f->db->table('trf_grants')->where('id', $decemberGrant)->value('held'), 'December draws from its own lot');
        $monthMovementCount = (clone $movements)->count();
        Check::same(8, $monthMovementCount, 'Movement count at the month boundary');

        $this->enterTenant('A');
        self::split(['800', '0', '0'], $f->settle('A', $a, $factA));
        $novemberSettled = $this->projectionEvidence($f, [
            'pool' => [['1120', '10', '1000', '0']],
            'grant' => [['1000', '0', '1000', '0'], ['120', '10', '0', '0']],
            'sublimit' => [['A', '800', '0', '800'], ['B', '500', '0', '200'], ['B', '500', '10', '0']],
            'consent' => [['300', '0', '300'], ['300', '0', '0']],
        ]);
        $this->enterTenant('B');
        self::split(['10', '0', '0'], $f->settle('B', $newHold, $f->fact($newHold, 'december', '10', $this->position($new, 'december', '1'))));
        $acks->positions = [[$line->outSeq, $line->digest]];
        Check::same('source_input_gap', $seal->seal($f->space, $window)->reason, 'Missing source position');
        Check::same(true, $inputs->recordNoUsage($f->space, $source, $two, 'confirmed-no-effect'), 'Repair missing source position');
        Check::same(false, $inputs->recordNoUsage($f->space, $source, $two, 'confirmed-no-effect'), 'Repair replay');
        $acks->positions = [];
        Check::same('delivery_ack_missing', $seal->seal($f->space, $window)->reason, 'Lost delivery ACK');
        $acks->positions = [[$line->outSeq, $line->digest]];
        $first = $seal->seal($f->space, $window)->manifest;
        Check::same([1, '1'], [$first?->generation, $first?->outThrough], 'First seal');

        $newBasis = Fixture::ref('basis', 'M2');
        $newPayer = Fixture::ref('payer', 'M2');
        $f->assign('new-B', $f->query('B')->beneficiary, -10, $newBasis, $newPayer, $end);
        $f->consent($newBasis, $newPayer, '400', 'token-v2');
        Check::same($newBasis->key(), $this->app->make(DecideAccess::class)->decide($f->query('B'))->includedFunding?->key(), 'B switches contract');
        $beforeReplay = (clone $movements)->count();
        $oldReplay = $f->settle('B', $b, $factB);
        Check::same([true, $result->revisionId, $beforeReplay], [$oldReplay->replayed, $oldReplay->revisionId, (clone $movements)->count()],
            'Original delivery replay after changing contract and price');
        $fact = $f->fact($b, 'B', '450', $four, $result, $at);
        $correction = $f->correct('B', $fact, 'B-r2');
        self::split(['200', '250', '0'], $correction);
        Check::same([$result->factId, $paid->key(), $payer, 'token-v1', 'november', '-50'], [
            $correction->factId, $correction->originalBasis?->key(), $correction->commercialMapping['billingAccountRef']['external_id'],
            $correction->commercialMapping['priceRef']['external_id'], $correction->periodRef, $correction->billable_delta,
        ], 'Correction preserves original commercial attribution');
        Check::same(true, $f->correct('B', $fact, 'B-r2-replay')->replayed, 'Duplicate correction');
        Check::same('0', $f->db->table('trf_consent_windows')->where('space_id', $f->space)->where('payer_ref', $newPayer->key())->value('used'),
            'Replacement leaves M2 consent unused');
        $reopened = array_column($feed->listWindows($f->space), null, 'id')[$window];
        Check::same([$window, 'open', 1], [$reopened->id, $reopened->status, $reopened->generation], 'Correction reopens November');
        $next = $feed->readAfter($reopened, $line->outSeq);
        Check::same(1, count($next), 'Cursor returns only one replacement');
        [$replacement] = $next;
        Check::same([$line->factId, '2', '250', $line->mappingRef],
            [$replacement->factId, $replacement->exportRevision, $replacement->quantity, $replacement->mappingRef], 'Full replacement exports on original route');
        $pairs[] = [$four->sequence, $four->digest];
        Check::same(true, $inputs->attest($f->space, $window, 'worker/november', $source, 2, '1', '4', '4',
            DeliveryDigest::pairs($pairs), $end), 'Reopened input attestation');
        Check::same('delivery_ack_missing', $seal->seal($f->space, $window)->reason, 'Replacement waits for ACK');
        $acks->positions[] = [$replacement->outSeq, $replacement->digest];
        $second = $seal->seal($f->space, $window)->manifest;
        Check::same([2, '2', $first->digest], [$second?->generation, $second?->outThrough, $second?->priorDigest], 'Re-seal chain');
        Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Replay after correction');
        $finalMovementCount = $movements->count();
        Check::same(11, $finalMovementCount, 'Movement count after replay, repair and correction');

        return [
            'coverage' => [
                'outcome' => $coverage->outcome->value, 'reason' => $coverage->reason->value, 'selector' => $coverage->coverageSelector,
                'included' => $coverage->includedFunding?->externalId, 'overage' => $coverage->overageFunding?->externalId, 'payer' => $coverage->payerRef?->externalId,
            ],
            'projection_snapshot' => $atBoundary, 'november_settled' => $novemberSettled,
            'movements_at_snapshot' => $monthMovementCount, 'movements_final' => $finalMovementCount,
            'B_initial_export' => ['usage_fact' => $export->usage_fact_id, 'revision' => $line->exportRevision, 'quantity' => $line->quantity, 'count' => count($initialLines)],
            'B_replacement' => ['revision' => $replacement->exportRevision, 'quantity' => $replacement->quantity],
            'reseal' => [$first->generation, $second->generation],
        ];
    }

    public function annual(): array
    {
        $year = new DateTimeImmutable('2026-01-01T00:00:00Z');
        $f = new Check($this->app, $this->sandbox, $year);
        $pool = $f->pool('annual');
        $schedule = Fixture::ref('schedule', 'annual');
        $months = GrantSchedule::occurrences($schedule, $year, $year->modify('+1 year'), $f->calendar);
        $school = $f->query('B');
        $v1 = Fixture::ref('basis', 'annual-v1');
        $v2 = Fixture::ref('basis', 'annual-v2');
        $assignment = $f->assign('annual', $school->beneficiary, basis: $v1, payer: $school->beneficiary, from: $year);
        $july = $months[6]['starts_at'];
        $knownBefore = $july->modify('-1 second');
        $lots = [];
        foreach ($months as $index => $month) {
            $f->clock->set($month['starts_at']);
            $f->sandbox->sync($f->clock);
            if ($index === 6) {
                Check::same($assignment, $f->assign('annual', $school->beneficiary, basis: $v2, payer: $school->beneficiary, from: $july, revision: 1),
                    'Stable assignment across the funding boundary');
            }
            $args = [$month['occurrence_key'], Fixture::ref('owner', 'annual'), $index < 6 ? 'v1' : 'v2',
                $index < 6 ? '100' : '120', $month['starts_at'], $month['expires_at'], Fixture::ref('evidence', 'schedule'), $schedule];
            $lot = Check::result($f->grant($pool, "month-$index", $args));
            Check::same($lot, Check::result($f->grant($pool, "repeat-month-$index", $args)), 'Stable occurrence under redelivery');
            $lots[] = $lot;
        }
        Check::same(12, count(array_unique($lots)), 'Twelve occurrence IDs');
        $rows = $f->db->table('trf_grants')->where('space_id', $f->space)->where('pool_id', $pool)->orderBy('starts_at')->get();
        Check::same(12, $rows->count(), 'Twelve persisted grants');
        Check::same(['v1', '100', 'v2', '120'], [$rows[5]->agreement_revision, $rows[5]->initial_minor,
            $rows[6]->agreement_revision, $rows[6]->initial_minor], 'Agreement revision at boundary');
        Check::same('2026-07-01T00:00:00+00:00', (new DateTimeImmutable($rows[5]->expires_at))->format('c'), 'June ends at boundary');
        Check::same($rows[5]->expires_at, $rows[6]->starts_at, 'July starts at boundary');
        $explain = $this->app->make(ExplainAccess::class);
        $history = fn (DateTimeImmutable $effective, DateTimeImmutable $known) => $explain->explain(new AccessQuery(
            $school->space, $school->actor, $school->beneficiary, $school->featureKey, $school->serviceContext, $effective, $known,
        ));
        $knownAfter = $july->modify('+1 second');
        Check::same([$v1->key(), $v1->key(), $v2->key()], [
            $history($july, $knownBefore)->includedFunding?->key(),
            $history($knownBefore, $knownAfter)->includedFunding?->key(),
            $history($july, $knownAfter)->includedFunding?->key(),
        ], 'Effective and known positions around S9 boundary');
        $ledger = $this->app->make(GrantLedger::class);
        $old = $ledger->remaining($f->space, $pool, new DateTimeImmutable('2026-06-30T23:59:59Z'));
        $new = $ledger->remaining($f->space, $pool, new DateTimeImmutable('2026-07-01T00:00:00Z'));
        Check::same(['100', '120'], [$old['available'], $new['available']], 'S9 has no carryover');
        Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Annual replay');

        return ['occurrences' => $rows->count(), 'boundary_available' => [$old['available'], $new['available']],
            'basis_before_after' => [$v1->externalId, $v2->externalId], 'funding_confirmation' => $schedule,
            'grants' => array_map(static fn (array $month, object $row): array => [
                'occurrence' => $month['occurrence_key'], 'grant_id' => $row->id, 'agreement_revision' => $row->agreement_revision,
                'quantity' => $row->initial_minor, 'starts_at' => $row->starts_at, 'expires_at' => $row->expires_at,
            ], $months, $rows->all())];
    }

    public function tranche(): array
    {
        $f = $this->fixture();
        $donor = $f->pool('sponsor');
        $recipient = $f->pool('B');
        $basis = Fixture::ref('basis', 'sponsor-budget');
        $paid = Fixture::ref('basis', 'school-contract');
        $grant = $this->issue($f, $donor, '1000');
        $school = $f->query('B')->beneficiary;
        $this->bindSchools($f, $donor, $recipient, $basis, $paid, $school, '800', '500');
        $window = $f->window('november', $f->start, $f->start->modify('+1 month'), $basis);
        $args = [$recipient, $school, '500', $f->clock->now(), [$grant]];
        $ledger = $this->app->make(GrantLedger::class);
        $proof = $f->proof(GrantLedger::TRANSFER_GRANT, $donor, 'transfer-B', GrantLedger::transferInput(...$args));
        $receipt = $ledger->transferGrant($proof, ...$args);
        Check::result($receipt);
        Check::same(true, $ledger->transferGrant($proof, ...$args)->replayed, 'Idempotent transfer');
        $moves = $f->db->table('trf_movements')->where('space_id', $f->space);
        $transfer = (clone $moves)->whereNotNull('transfer_ref')->orderByDesc('kind')->get();
        Check::same(['transfer_out', 'transfer_in'], $transfer->pluck('kind')->all(), 'One pair of transfer movements');
        Check::same([$donor, $recipient, $transfer[0]->transfer_ref, '-500', '500'],
            [$transfer[0]->pool_id, $transfer[1]->pool_id, $transfer[1]->transfer_ref, $transfer[0]->delta_granted, $transfer[1]->delta_granted],
            'Transfer provenance and net issuance');
        $balances = $f->db->table('trf_pool_balances')->where('space_id', $f->space);
        Check::same(2, (clone $balances)->count(), 'Two independent pool rows');
        Check::same([$donor => '500', $recipient => '500'], [
            $donor => (clone $balances)->where('pool_id', $donor)->value('granted'),
            $recipient => (clone $balances)->where('pool_id', $recipient)->value('granted'),
        ], 'Donor units leave at transfer');
        $read = $this->app->make(ReadUsage::class);
        $this->enterTenant('A');
        Check::same('500', $read->remaining($f->query('A'), $f->meter)['available'], 'A reads the donor');
        $this->enterTenant('B');
        Check::same('500', $read->remaining($f->query('B'), $f->meter)['available'], 'B reads its tranche');
        Check::same('overage_not_permitted', $f->reserve('B', 'without-consent', '501')->reason, 'No consent refuses paid remainder');
        $hold = $this->send($f, 'B', 'tranche', '200', ['200', '0']);
        self::split(['200', '0', '0'], $f->settle('B', $hold, $f->fact($hold, 'tranche', '200', $this->position($window, 'november', '1'))));
        Check::same(['0', '200'], [
            (clone $balances)->where('pool_id', $donor)->value('used'),
            (clone $balances)->where('pool_id', $recipient)->value('used'),
        ], 'Only the school pool is spent');
        Check::same(['0', '200'], [
            $f->db->table('trf_grants')->where('id', $grant)->value('used'),
            $f->db->table('trf_grants')->where('id', $transfer[1]->grant_id)->value('used'),
        ], 'Only the transferred lot is spent');
        $f->block('B');
        Check::same('local_block', $f->reserve('B', 'blocked-tranche', '1')->reason, 'Local veto rejects sponsored funding');
        Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Transfer replay');
        $movementCount = $moves->count();
        Check::same(5, $movementCount, 'Movement count after tranche transfer, spend and duplicate');

        return ['transfer' => ['-500', '500'], 'used' => ['sponsor' => '0', 'B' => '200'], 'movements' => $movementCount];
    }

    public function replacements(): array
    {
        foreach (['150' => ['150', '0', '0'], '540' => ['200', '300', '40']] as $quantity => $split) {
            [$f, , , , , $window] = $this->sharedFixture();
            $a = $this->send($f, 'A', 'A', '800', ['800', '0']);
            $b = $this->send($f, 'B', 'B', '500', ['200', '300']);
            self::split(['800', '0', '0'], $f->settle('A', $a, $f->fact($a, 'A', '800', $this->position($window, 'november', '1'))));
            $initial = $f->settle('B', $b, $f->fact($b, 'B', '500', $this->position($window, 'november', '2')));
            self::split(['200', '300', '0'], $initial);
            $replacement = $f->correct('B', $f->fact($b, 'B', (string) $quantity, $this->position($window, 'november', '3'), $initial), 'B-r2');
            self::split($split, $replacement);
            Check::same($quantity === 150 ? '0' : null, $replacement->export_quantity, 'Zero replacement or unresolved export');
            if ($quantity === 540) {
                $evidence = new ResolutionEvidence($f->query('B'), Fixture::ref('evidence', 'verified-40'), hash('sha256', 'verified-40'), Fixture::ref('reason', 'absorbed'));
                $disposition = ResolutionDisposition::PlatformAbsorbed;
                $args = [$replacement->unresolvedAllocationId, $replacement->digest, $disposition, $evidence];
                $identity = $f->identity($evidence->controller, ResolveAllocation::ACTION, 'absorb-40', ResolveAllocation::input(...$args));
                $resolved = $this->app->make(ResolveAllocation::class)->resolveAllocation($identity, ...$args);
                Check::same(['40', $disposition], [$resolved->quantity, $resolved->disposition], 'Platform absorbs unresolved units');
            }
            Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Replacement replay');
        }

        [$f, $pool, , , , $window] = $this->sharedFixture();
        $a = $this->send($f, 'A', 'A', '800', ['800', '0']);
        $initial = $f->settle('A', $a, $f->fact($a, 'A', '100', $this->position($window, 'november', '1')));
        self::split(['100', '0', '0'], $initial);
        // B exhausts its sublimit and A spends the remainder of the original lot on separate work.
        foreach ([['B', '500', '2'], ['A', '400', '3']] as [$school, $quantity, $sequence]) {
            $work = "extra-$school";
            $held = $this->send($f, $school, $work, $quantity, [$quantity, '0']);
            self::split([$quantity, '0', '0'], $f->settle($school, $held, $f->fact($held, $work, $quantity,
                $this->position($window, 'november', $sequence))));
        }
        $this->issue($f, $pool, '100', 'unrelated-lot');
        $replacement = $f->correct('A', $f->fact($a, 'A', '150', $this->position($window, 'november', '4'), $initial), 'A-r2');
        self::split(['100', '0', '50'], $replacement);
        Check::same('original_capacity_unavailable', $replacement->reason, 'Correction cannot draw from an unrelated lot');
        Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Unavailable original capacity replay');

        return ['150' => ['150', '0', '0'], '540' => ['200', '300', '40', 'platform_absorbed'], 'original_lot_spent' => ['100', '0', '50']];
    }

    public function releaseContracts(): array
    {
        [$f, , , , , $window, $end] = $this->sharedFixture();
        $a = $this->send($f, 'A', 'v2-a', '800', ['800', '0']);
        $b = $this->send($f, 'B', 'v2-b', '500', ['200', '300']);
        $p1 = $this->position($window, 'november', '1');
        $p2 = $this->position($window, 'november', '2');
        $f->settle('A', $a, $f->fact($a, 'v2-a', '800', $p1));
        $f->settle('B', $b, $f->fact($b, 'v2-b', '500', $p2));
        $inputs = $this->app->make(RecordSourceInput::class);
        $source = Fixture::ref('source', 'quota-worker');
        Check::same(true, $inputs->attest($f->space, $window, 'worker/november', $source, 1, '1', '2', '2',
            DeliveryDigest::pairs(self::pairs($p1, $p2)), $end), 'V2 source attestation');

        $scope = new FeedScope(
            $f->space,
            'consumer-v2',
            Fixture::ref('seller', $f->space),
            'test',
            Fixture::ref('source', 'billium'),
        );
        $this->app->instance(DeliveryEvidence::class, new DatabaseDeliveryEvidence($this->app->make(StreamStore::class), $scope));
        $this->app->forgetInstance(BillableFeedV2::class);
        $feedV2 = $this->app->make(BillableFeedV2::class);
        Check::same(true, $feedV2 instanceof DatabaseBillableFeed, 'BillableFeedV2 resolves to DatabaseBillableFeed');

        $boundary = $feedV2->openWindow($scope, $window);
        $page = $feedV2->readPage($scope, $boundary, '0', 1);
        Check::same(1, count($page->lines), 'V2 bounded page size');
        [$line] = $page->lines;
        $req = new FeedAcknowledgementRequest($line->outboxId, $line->outSeq, $line->digest, 'rcpt-v2-1');
        $accepted = $feedV2->acknowledge($scope, $boundary, $req);
        $replayed = $feedV2->acknowledge($scope, $boundary, $req);
        $pos = $feedV2->position($scope, $boundary);
        Check::same([FeedAckOutcome::Recorded, FeedAckOutcome::Replayed, FeedPositionStatus::Continuous, '1'],
            [$accepted->outcome, $replayed->outcome, $pos->status, $pos->confirmedThrough], 'V2 acknowledge & replay');

        $sealResult = $this->app->make(SealWindow::class)->seal($f->space, $window);
        Check::same([null, 1], [$sealResult->reason, $sealResult->manifest?->generation], 'DatabaseDeliveryEvidence seals window');

        $conflict = $feedV2->acknowledge($scope, $boundary, new FeedAcknowledgementRequest($line->outboxId, $line->outSeq, str_repeat('0', 64), 'rcpt-conflict'));
        Check::same([FeedAckOutcome::Conflict, $line->digest], [$conflict->outcome, $conflict->committedDigest], 'V2 conflict preserves original');

        Check::same(false, $this->app->bound(UsageTransitionGuard::class), 'UsageTransitionGuard unbound by default');
        $allowGuard = false;
        $calls = 0;
        $guard = new class($allowGuard, $calls) implements UsageTransitionGuard
        {
            public function __construct(private bool &$allow, private int &$calls) {}

            public function reopenWindows(PostgresConnection $db, Closure $update): void
            {
                $update();
            }

            public function casReservation(PostgresConnection $db, Closure $update): void
            {
                $this->calls++;
                if (! $this->allow) {
                    throw new RuntimeException('consumer_guard_veto');
                }
                $update();
            }
        };
        $this->app->forgetInstance(UsageStore::class);
        $this->app->forgetScopedInstances();
        $this->app->instance(UsageTransitionGuard::class, $guard);
        try {
            $gf = $this->fixture();
            $school = $gf->query('B')->beneficiary;
            $gBasis = Fixture::ref('basis', 'guard-basis');
            $gAssign = $gf->assign('guard', $school, basis: $gBasis, payer: $school);
            $gPool = $gf->pool('guard-pool');
            $gf->bind('B', $gAssign, $gBasis, 'direct', $gPool, '100');
            $this->issue($gf, $gPool, '100', 'guard-grant');
            $gf->window('november', $gf->start, $gf->start->modify('+1 month'), $gBasis);
            $hold = $gf->reserve('B', 'guarded-hold', '10');
            Check::result($hold->command);
            try {
                $gf->release('B', 'guarded-hold', $hold);
                throw new RuntimeException('Expected UsageTransitionGuard veto.');
            } catch (RuntimeException $e) {
                Check::same('consumer_guard_veto', $e->getMessage(), 'Guard veto propagates');
            }
            Check::same('held', $gf->db->table('trf_reservations')->where('id', $hold->reservationId)->value('state'), 'Veto rolls back release');
            $allowGuard = true;
            $released = $gf->release('B', 'guarded-hold', $hold);
            Check::same([ReservationState::Released, 2], [$released->state, $calls], 'Guard permits release on retry');
        } finally {
            $this->app->offsetUnset(UsageTransitionGuard::class);
            $this->app->forgetInstance(UsageStore::class);
            $this->app->forgetScopedInstances();
        }

        return [
            'billable_feed_v2' => 'verified',
            'delivery_evidence' => 'verified',
            'usage_transition_guard' => 'verified',
        ];
    }

    private function fixture(): Check
    {
        return new Check($this->app, $this->sandbox);
    }

    private function sharedFixture(): array
    {
        $f = $this->fixture();
        $pool = $f->pool($this->sponsored ? 'sponsor' : 'self-pay');
        $basis = Fixture::ref('basis', $this->sponsored ? 'sponsor-budget' : 'school-contract');
        $paid = Fixture::ref('basis', 'school-contract');
        $payer = $this->sponsored ? $f->query('B')->beneficiary : Fixture::ref('payer', 'self-pay');
        $end = $f->start->modify('+1 month');
        $grant = $this->issue($f, $pool, '1000', expires: $end);
        $this->bindSchools($f, $pool, $pool, $basis, $paid, $payer, '800', '500');
        $f->consent($paid, $payer, '300');
        $window = $f->window('november', $f->start, $end, $basis, $paid);

        return [$f, $pool, $basis, $paid, $grant, $window, $end];
    }

    private function bindSchools(
        Check $f, string $poolA, string $poolB, Ref $basis, Ref $paid, Ref $payer, string $limitA, string $limitB,
    ): void {
        if ($this->sponsored) {
            $sponsor = Fixture::ref('school', 'sponsor');
            $assignment = $f->assign('sponsor', $sponsor);
            $authority = Fixture::ref('authority', 'commerce');
            $stream = Fixture::ref('stream', 'coverage');
            $f->head($authority, $stream);
        }
        foreach (['A' => [$poolA, $limitA], 'B' => [$poolB, $limitB]] as $school => [$pool, $limit]) {
            $query = $f->query($school);
            $scope = $query->beneficiary;
            $selector = 'direct';
            if ($this->sponsored) {
                $selector = $school === 'B' ? 'mixed' : 'sponsor-A';
                $relationship = new CoverageRelationship($authority, $stream, Fixture::ref('relationship', $selector));
                $f->head($authority, $stream, $relationship->subject);
                $f->authority->grant($query, $authority, $stream, $relationship->subject);
                $edge = new CoverageEdge($assignment, $sponsor, $scope, $relationship, 'school', 'tokens',
                    includedBasis: $basis, overageBasis: $school === 'B' ? $paid : null, payer: $school === 'B' ? $payer : null);
                $period = new CoveragePeriod($f->start);
                $set = $this->app->make(SetCoverage::class)->setCoverage($selector, 0, $edge, $period, $f->proof(
                    SetCoverage::ACTION, $selector, "coverage-$school", SetCoverage::input($edge, $period),
                ));
                Check::same(null, $set->rejection, 'Publish E2.3 relationship');
            } else {
                $assignment = $f->assign($school, $scope, basis: $basis, payer: $payer);
            }
            $f->bind($school, $assignment, $basis, $selector, $pool, $limit);
            $decision = $this->app->make(DecideAccess::class)->decide($query);
            Check::same([$assignment, $scope->key(), $selector, $basis->key()],
                [$decision->assignmentId, $decision->scopeRef?->key(), $decision->coverageSelector, $decision->includedFunding?->key()], 'Coverage selects stable assignment and school scope');
            if ($school === 'B') {
                Check::same([$paid->key(), $payer->key()], [$decision->overageFunding?->key(), $decision->payerRef?->key()], 'B overage route');
            }
        }
    }

    private function issue(Check $f, string $pool, string $quantity, string $name = 'initial',
        ?DateTimeImmutable $starts = null, ?DateTimeImmutable $expires = null): string
    {
        return Check::result($f->grant($pool, $name, [$name, Fixture::ref('school', 'grant-owner'), 'v1', $quantity,
            $starts ?? $f->start, $expires, Fixture::ref('evidence', $name)]));
    }

    private function send(Check $f, string $school, string $work, string $maximum, array $split): ReservationReceipt
    {
        $this->enterTenant($school);
        $held = $f->reserve($school, $work, $maximum);
        Check::same($split, [$held->includedMax, $held->billableMax], 'Reserve '.$work.' '.$held->reason);
        $sent = $f->dispatch($school, $work, $held);
        Check::same(true, $sent->dispatchAuthorized, 'Authorize '.$work.' '.$sent->reason);

        return $sent;
    }

    private function enterTenant(string $school): void
    {
        if ($this->tenant !== null) {
            ($this->tenant)($school);
        }
    }

    private function position(string $window, string $period, string $sequence): SourcePosition
    {
        return new SourcePosition($window, "worker/$period", $sequence, hash('sha256', "$period/$sequence"));
    }

    private static function pairs(SourcePosition ...$positions): array
    {
        return array_map(static fn (SourcePosition $position): array => [$position->sequence, $position->digest], $positions);
    }

    private static function split(array $expected, AllocationResult $result): void
    {
        Check::result($result->command);
        Check::same($expected, [$result->included, $result->billable, $result->unresolved], 'Allocation split '.$result->reason);
    }

    private function projectionEvidence(Check $f, array $expected): array
    {
        return $this->app->make(QuotaStore::class)->snapshot(function (PostgresConnection $db) use ($f, $expected): array {
            Check::same('repeatable read', $db->scalar('SHOW transaction_isolation', [], false), 'Replay isolation');
            $read = fn (string $name) => $db->table('trf_'.$name)->where('space_id', $f->space)->useWritePdo();
            $values = static fn ($rows) => $rows->map(static fn ($row): array => array_values((array) $row))->all();
            $balance = ['granted', 'held', 'used', 'expired'];
            $actual = [
                'pool' => $values($read('pool_balances')->orderBy('pool_id')->get($balance)),
                'grant' => $values($read('grants')->orderBy('starts_at')->get($balance)),
                'sublimit' => $values($read('binding_windows')->orderBy('sublimit_key')->orderBy('starts_at')->get(['sublimit_key', 'limit_minor', 'held', 'used'])),
                'consent' => $values($read('consent_windows')->orderBy('starts_at')->get(['cap_minor', 'held', 'used'])),
            ];
            $diff = $this->app->make(VerifyProjections::class)->verify($f->space);
            Check::same($expected, $actual, 'Projection rows on replay snapshot');
            Check::same([], $diff, 'Movement replay differences');

            return [
                'columns' => [
                    'pool' => $balance, 'grant' => $balance,
                    'sublimit' => ['school', 'limit_minor', 'held', 'used'],
                    'consent' => ['cap_minor', 'held', 'used'],
                ],
                'expected' => $expected, 'actual' => $actual, 'differences' => $diff,
            ];
        });
    }
}

final class QuotaAcknowledgements implements DeliveryEvidence
{
    /** @var list<array{string, string}> */
    public array $positions = [];

    public function acknowledged(BillableWindow $window, string $through): DeliveryAcknowledgement
    {
        return new DeliveryAcknowledgement((string) count($this->positions), DeliveryDigest::pairs($this->positions));
    }
}

// The installed consumer copies this file along with the quota fixture and sandbox.
final readonly class SourceWindowScenario
{
    private Check $f;

    private RecordSourceInput $inputs;

    private SealWindow $seal;

    private QuotaAcknowledgements $acks;

    public function __construct(private Container $app, private QuotaSandbox $sandbox)
    {
        $this->f = new Check($app, $sandbox);
        $this->inputs = $app->make(RecordSourceInput::class);
        $this->acks = new QuotaAcknowledgements;
        $app->instance(DeliveryEvidence::class, $this->acks);
        $this->seal = $app->make(SealWindow::class);
    }

    public function run(): array
    {
        $f = $this->f;
        $start = $f->clock->now();
        $boundary = $start->modify('+1 minute');
        $end = $boundary->modify('+3 minutes');
        $ai = Fixture::ref('source', 'ai-receipts');
        $idle = Fixture::ref('source', 'idle');
        $commerce = Fixture::ref('source', 'accepted-work');
        $storage = Fixture::ref('source', 'storage');
        $seats = Fixture::ref('source', 'school-seats');
        $school = $f->query('B')->beneficiary;
        $tokenBasis = Fixture::ref('basis', 'included-tokens');
        $assignment = $f->assign('e44', $school, basis: $tokenBasis, payer: $school);
        $pool = $f->pool('e44-tokens');
        $f->bind('B', $assignment, $tokenBasis, 'direct', $pool, '1600');
        $f->consent($tokenBasis, $school, '0');
        Check::result($f->grant($pool, 'e44-tokens', [
            'e44-november', Fixture::ref('owner', 'e44-tokens'), 'v1', '1600', $f->start,
            $f->start->modify('+1 month'), Fixture::ref('evidence', 'november-funding'),
        ]));

        $secondMeter = $f->meter('tutor.seconds', 'second', MeterAggregation::Additive);
        $lessonBasis = Fixture::ref('basis', 'lesson-order');
        $approval = new PreapprovedBasis($f->consent($lessonBasis, Fixture::ref('payer', 'lesson'), '2700', 'lesson-v1',
            $secondMeter, 'second', 'tutor.seconds'), '2700', true, false);
        $byteMeter = $f->meter('storage', 'byte', MeterAggregation::StorageGauge);
        $storageBasis = Fixture::ref('basis', 'storage-original');
        $storageApproval = new PreapprovedBasis($f->consent($storageBasis, Fixture::ref('payer', 'storage-original'),
            '99999999999999', 'storage-v1', $byteMeter, 'byte', 'storage'), '99999999999999', true, false);
        $series = new GaugeSeries(Fixture::ref('series', 'storage'), $byteMeter, $storage, $storageBasis, GaugeMetric::TimeWeightedAverage);

        $covered = $this->window('covered', $start, $boundary, [$tokenBasis], ['ai/covered' => $ai]);
        $empty = $this->window('empty', $start, $boundary, [], ['idle/empty' => $idle]);
        $main = $this->window('mixed', $boundary, $end, [$tokenBasis, $lessonBasis, $storageBasis],
            ['ai/main' => $ai, 'idle/main' => $idle, 'orders/main' => $commerce, 'seats/main' => $seats, 'storage/main' => $storage], [$series]);
        $opening = $this->describe($this->find($main));

        $coveredHold = $this->dispatchToken('invocation-1');
        $f->advance('+1 minute');
        [$pending] = ($this->app->make(SweepReservations::class))();
        Check::same([$coveredHold->reservationId, ReservationState::PendingReconciliation],
            [$pending->reservationId, $pending->state], 'Missing final provider receipt retains the reservation');
        Check::same('800', $f->db->table('trf_pool_balances')->where('pool_id', $pool)->value('held'), 'Unfinished stream holds tokens');
        $blocked = [$this->blocked($covered, 0, 'open_window_work')];
        $first = $this->settleTokens($ai, $coveredHold, 'invocation-1', $covered, 'ai/covered', $start, 'provider-receipt-1');
        $this->attest($covered, 'ai/covered', $ai, 1, $boundary, [$first['position']]);
        $coveredManifest = $this->manifest($covered);
        Check::same(['1', true, '0', []], [
            $coveredManifest['payload']['input_count'], $coveredManifest['payload']['zero_billable'],
            $coveredManifest['payload']['bills_count'], $this->feed()->readAfter($this->find($covered)),
        ], 'One covered token receipt and no billable line');

        $blocked[] = $this->blocked($empty, 0, 'source_attestation_missing', 'idle/empty');
        $this->attest($empty, 'idle/empty', $idle, 1, $boundary);
        $emptyManifest = $this->manifest($empty);
        Check::same([1, '0', true, []], [
            $emptyManifest['payload']['generation'], $emptyManifest['payload']['input_count'],
            $emptyManifest['payload']['zero_billable'], $this->feed()->readAfter($this->find($empty)),
        ], 'Zero inputs require explicit source evidence');

        $second = $this->settleTokens($ai, $this->dispatchToken('invocation-2'), 'invocation-2', $main, 'ai/main', $boundary, 'provider-receipt-2');
        Check::same('1600', $f->db->table('trf_pool_balances')->where('pool_id', $pool)->value('used'), 'Two independent physical attempts');
        $this->attest($main, 'ai/main', $ai, 1, $end, [$second['position']]);
        $this->attest($main, 'idle/main', $idle, 1, $end);

        [$lesson, $fixed] = $this->acceptedWork($main, $commerce, $secondMeter, $approval, $pool, $boundary);
        $this->attest($main, 'orders/main', $commerce, 1, $end, [$lesson['position'], $fixed['position']]);
        [$seatAcquired, $seatReleased, $nextSeat] = $this->seatPositions($main, $seats);
        $this->attest($main, 'seats/main', $seats, 1, $end, [$seatAcquired]);

        $gauge = $this->app->make(StorageGauge::class);
        $samples = [];
        foreach (['10737418240', '32212254720', '5368709120'] as $index => $bytes) {
            $sample = new GaugeSample($series->series, 'sample-'.$index, 1, $boundary->modify('+'.$index.' minutes'),
                GaugeSampleState::Active, $bytes, $main, 'storage/main', (string) ($index + 1));
            Check::same(true, $gauge->recordGauge($f->space, $storage, $sample), 'Initial gauge sample');
            $samples[] = $sample;
        }
        $samplePositions = array_column($samples, 'position');
        $this->attest($main, 'storage/main', $storage, 1, $end, $samplePositions);
        $f->advance('+3 minutes');
        $blocked[] = $this->blocked($main, 0, 'window_dirty');
        $initialGauge = $this->aggregate($gauge, $main, $series, $storageApproval, 'gauge-1');
        $measure = $this->measurement($initialGauge);
        Check::same(['2899102924800.000000', '16106127360', '32212254720', '5368709120'], array_values($measure), 'Gauge integral, average, peak and latest');

        $repair = Fixture::ref('repair', 'seat-release-redelivery');
        $this->noUsage($seats, $nextSeat, 'seat-acquired');
        $seatPositions = [$seatAcquired, $seatReleased, $nextSeat];
        $this->attest($main, 'seats/main', $seats, 1, $end, $seatPositions, $repair);
        $lines = $this->feed()->readAfter($this->find($main));
        Check::same([['1', '2700', 'second'], ['2', '16106127360', 'byte']], array_map(static fn (BillableLine $line): array => [
            $line->outSeq, $line->quantity, CanonicalJson::decodeStoredObject($line->payload)->unit,
        ], $lines), 'Continuous outbox contains only the lesson and gauge');
        $this->acknowledge($lines);
        $blocked[] = $this->blocked($main, 0, 'source_input_gap', 'seats/main');
        $this->noUsage($seats, $seatReleased, 'seat-released');
        $this->acks->positions = [];
        $blocked[] = $this->blocked($main, 0, 'delivery_ack_missing');
        $this->acknowledge($lines);
        $firstManifest = $this->manifest($main);
        Check::same([1, '9', '2', '2'], [
            $firstManifest['payload']['generation'], $firstManifest['payload']['input_count'],
            $firstManifest['payload']['bills_count'], $firstManifest['payload']['out_through'],
        ], 'First complete mixed window');

        $late = new GaugeSample($series->series, $samples[1]->sampleKey, 2, $samples[1]->eventAt, GaugeSampleState::Active,
            '16106127360', $main, 'storage/main', '4', $samples[1]->position->digest);
        Check::same(true, $gauge->recordGauge($f->space, $storage, $late), 'Apply late sample correction');
        Check::same(false, $gauge->recordGauge($f->space, $storage, $late), 'Replay late sample correction');
        $reopened = $this->describe($this->find($main));
        $blocked[] = $this->blocked($main, 1, 'window_dirty');
        foreach ([
            'ai/main' => [$ai, [$second['position']]], 'idle/main' => [$idle, []],
            'orders/main' => [$commerce, [$lesson['position'], $fixed['position']]],
            'seats/main' => [$seats, $seatPositions], 'storage/main' => [$storage, [...$samplePositions, $late->position]],
        ] as $partition => [$source, $positions]) {
            $this->attest($main, $partition, $source, 2, $end, $positions,
                $partition === 'storage/main' ? Fixture::ref('repair', 'late-storage-sample') : null);
        }
        $corrected = $this->aggregate($gauge, $main, $series, $storageApproval, 'gauge-2');
        Check::same(['1932735283200.000000', '10737418240', '16106127360', '5368709120'],
            array_values($this->measurement($corrected)), 'Corrected gauge integral, average, peak and latest');
        $replay = $this->aggregate($gauge, $main, $series, $storageApproval, 'gauge-2');
        Check::same([$corrected->revisionId, true], [$replay->revisionId, $replay->replayed], 'Replay one logical gauge revision');
        $cursor = $lines[1]->outSeq;
        [$replacement] = $this->feed()->readAfter($this->find($main), $cursor, 1);
        $lastPage = [self::lineEvidence($replacement)];
        Check::same($lastPage, array_map(self::lineEvidence(...), $this->feed()->readAfter($this->find($main), $cursor, 1)), 'Repeat the last feed page');
        Check::same([], $this->feed()->readAfter($this->find($main), $replacement->outSeq, 1), 'Exactly one replacement page');
        $this->checkReplacement($lines[1], $replacement);
        $blocked[] = $this->blocked($main, 1, 'delivery_ack_missing');
        $this->acknowledge([...$lines, $replacement]);
        $secondManifest = $this->manifest($main);
        Check::same([2, $firstManifest['digest'], '10', '2', '3'], [
            $secondManifest['payload']['generation'], $secondManifest['payload']['prior_digest'],
            $secondManifest['payload']['input_count'], $secondManifest['payload']['bills_count'], $secondManifest['payload']['out_through'],
        ], 'Reseal links the prior digest with the same two logical lines');

        $beforeRestart = $this->feed();
        $this->app->forgetInstance(BillableFeed::class);
        DB::purge('pgsql::direct');
        DB::purge('pgsql');
        $this->sandbox->sync($f->clock);
        Check::same(false, $beforeRestart === $this->feed(), 'Restart feed service and connections');
        $afterRestart = $this->find($main);
        Check::same($lastPage, array_map(self::lineEvidence(...), $this->feed()->readAfter($afterRestart, $cursor, 1)), 'Read the same page from a fresh feed');
        $point = $this->feed()->readLine(['spaceId' => $f->space, 'outboxId' => $replacement->outboxId]);
        Check::same($lastPage[0], $point === null ? null : self::lineEvidence($point), 'Restarted point read');
        Check::same([$firstManifest['digest'], $secondManifest['digest']],
            [$this->feed()->manifest($afterRestart, 1)?->digest, $this->feed()->manifest($afterRestart, 2)?->digest], 'Both generations survive restart');
        Check::same([], $this->app->make(VerifyProjections::class)->verify($f->space), 'Quota effects replay after the correction');

        return [
            'opened' => $opening, 'reopened' => $reopened, 'closed' => $this->describe($afterRestart), 'seal_blocks' => $blocked,
            'E4.1' => ['case' => 'inclusive-cache', 'pending_reservation' => $pending->reservationId, 'receipts' => [$first, $second]],
            'E4.3' => ['case' => 'two-acts', 'lesson' => $lesson, 'fixed' => $fixed],
            'gauge' => ['initial' => $measure, 'corrected' => $this->measurement($corrected), 'revision_id' => $corrected->revisionId],
            'input_ledger' => $this->ledger(),
            'manifests' => ['covered' => $coveredManifest, 'empty' => $emptyManifest, 'mixed' => [$firstManifest, $secondManifest]],
            'outbox' => array_map(self::lineEvidence(...), $this->feed()->readAfter($afterRestart)),
        ];
    }

    private function dispatchToken(string $work): ReservationReceipt
    {
        $hold = $this->f->reserve('B', $work, '800');
        Check::same(['800', '0'], [$hold->includedMax, $hold->billableMax], 'Token reservation is fully covered');
        $sent = $this->f->dispatch('B', $work, $hold);
        Check::same(true, $sent->dispatchAuthorized, 'Dispatch '.$work);

        return $sent;
    }

    private function settleTokens(Ref $source, ReservationReceipt $hold, string $work, string $window, string $partition,
        DateTimeImmutable $from, string $receipt): array
    {
        $raw = ['input_total' => '600', 'cache_read_included' => '100', 'output' => '200'];
        $breakdown = ['ordinary_input' => bcsub($raw['input_total'], $raw['cache_read_included']), 'cached_input' => $raw['cache_read_included'], 'output' => $raw['output']];
        $quantity = bcadd($raw['input_total'], $raw['output']);
        $evidence = ['invocation' => $work, 'attempt' => $hold->attempt, 'receipt' => $receipt, 'final' => true, 'provider_counts' => $raw];
        $position = $this->position($window, $partition, '1', $evidence);
        $fact = new UsageFact($source, $receipt, $hold->attempt, $this->f->meter, 'token', $quantity, $from, $from->modify('+1 second'),
            Fixture::ref('receipt', $receipt), $breakdown, $work, snapshotId: $hold->snapshotId, positions: [$position]);
        $result = $this->f->settle('B', $hold, $fact);
        Check::result($result->command);
        Check::same(['800', '0', '0'], [$result->included, $result->billable, $result->unresolved], 'Covered provider receipt');
        $replay = $this->f->settle('B', $hold, $fact, 'redeliver-'.$receipt);
        Check::same([true, $result->revisionId], [$replay->replayed, $replay->revisionId], 'Duplicate provider receipt');
        $stored = $this->f->db->table('trf_usage_revisions')->where('id', $result->revisionId)->sole(['quantity', 'physical_breakdown']);
        Check::same('800', $stored->quantity, 'Stored token quantity');
        Check::same(CanonicalJson::encode($breakdown), CanonicalJson::encode(CanonicalJson::decodeStoredObject($stored->physical_breakdown)),
            'Stored physical breakdown');

        return $evidence + ['physical' => $stored->quantity, 'included' => $result->included, 'billable' => $result->billable,
            'breakdown' => $breakdown, 'fact_id' => $result->factId, 'revision_id' => $result->revisionId, 'position' => $position];
    }

    private function acceptedWork(string $window, Ref $source, string $meter, PreapprovedBasis $approval, string $schoolPool, DateTimeImmutable $at): array
    {
        $f = $this->f;
        $movements = $f->db->table('trf_movements')->where('pool_id', $schoolPool);
        $before = $movements->count();
        $lesson = ['order' => 'lesson-order', 'act' => 'act-1', 'minutes' => '45', 'basis' => 'lesson-order', 'meter' => 'tutor.seconds@v1'];
        $position = $this->position($window, 'orders/main', '1', $lesson);
        $seconds = bcmul($lesson['minutes'], '60');
        $fact = new UsageFact($source, $lesson['act'], null, $meter, 'second', $seconds, $at, $at->modify('+1 second'),
            Fixture::ref('acceptance', $lesson['act']), workRef: $lesson['order'], positions: [$position]);
        $query = $f->query('B');
        $service = $this->app->make(SettleUsage::class);
        $payload = SettleUsage::recordInput($query, $approval, $fact);
        $result = $service->record($f->identity($query, SettleUsage::RECORD, 'accept-lesson', $payload, $source), $query, $approval, $fact);
        Check::result($result->command);
        Check::same(['0', '2700', '0', 'lesson-order'], [$result->included, $result->billable, $result->unresolved,
            $result->originalBasis?->externalId], 'Accepted lesson on its own postpaid agreement');
        $replay = $service->record($f->identity($query, SettleUsage::RECORD, 'redeliver-lesson', $payload, $source), $query, $approval, $fact);
        Check::same([true, $result->revisionId], [$replay->replayed, $replay->revisionId], 'Duplicate lesson act');
        $fixed = ['order' => 'report-order', 'act' => 'act-2', 'basis' => 'report-order', 'component' => 'fixed', 'occurrence' => 'accepted-report-1'];
        $report = $this->position($window, 'orders/main', '2', $fixed);
        Check::same(1, $f->db->table('trf_source_inputs')->where('window_id', $window)->where('input_partition', 'orders/main')->count(),
            'No report outcome before its act');
        $this->noUsage($source, $report, 'fixed-occurrence-'.$fixed['occurrence']);
        try {
            $this->inputs->recordNoUsage($f->space, $source, $report, 'different-fixed-occurrence');
            throw new RuntimeException('The collector accepted a conflicting outcome at the same source position.');
        } catch (CatalogRejection $error) {
            Check::same('source_position_conflict', $error->getMessage(), 'Reject conflicting fixed outcome');
        }
        Check::same($before, $movements->count(), 'Neither accepted work debits the school pool');

        return [
            $lesson + ['seconds' => $seconds, 'revision_id' => $result->revisionId, 'position' => $position],
            $fixed + ['position' => $report],
        ];
    }

    /** @return array{SourcePosition, SourcePosition, SourcePosition} */
    private function seatPositions(string $window, Ref $source): array
    {
        $f = $this->f;
        $meter = $f->meter('seats', 'seat', MeterAggregation::SeatOccupancy);
        $pool = $f->pool('e44-seats', $meter, PoolMode::Seats, '1');
        $a = $f->query('A');
        $b = $f->query('B');
        $service = $this->app->make(SeatOccupancy::class);
        $acquire = fn (AccessQuery $query, string $key) => $service->acquireSeat(
            $f->identity($query, SeatOccupancy::ACQUIRE, $key, SeatOccupancy::input($query, $pool), $source), $query, $pool,
        );
        $seat = Check::result($acquire($a, 'seat-1'));
        Check::same('seat_capacity_exhausted', $acquire($b, 'full')->resultBody['reason'], 'Capacity is enforced');
        $release = $f->identity($a, SeatOccupancy::RELEASE, 'release-1', SeatOccupancy::input($a, $pool, $seat), $source);
        Check::same($seat, Check::result($service->releaseSeat($release, $a, $pool, $seat)), 'Release the occupied seat');
        Check::same(true, $service->releaseSeat($release, $a, $pool, $seat)->replayed, 'Replay release');
        $second = Check::result($acquire($b, 'seat-2'));
        Check::same(false, $seat === $second, 'Release makes capacity available to a different holder');
        $first = $this->position($window, 'seats/main', '1', ['seat' => $seat, 'action' => 'acquire']);
        $this->noUsage($source, $first, 'seat-acquired');

        return [$first, $this->position($window, 'seats/main', '2', ['seat' => $seat, 'action' => 'release']),
            $this->position($window, 'seats/main', '3', ['seat' => $second, 'action' => 'acquire'])];
    }

    private function aggregate(StorageGauge $gauge, string $window, GaugeSeries $series, PreapprovedBasis $approval, string $key): AllocationResult
    {
        $query = $this->f->query('B');
        $identity = $this->f->identity($query, StorageGauge::AGGREGATE, $key, StorageGauge::aggregateInput($query, $window, $series->series, $approval), $series->source);
        $result = $gauge->aggregate($identity, $query, $window, $series->series, $approval);
        Check::result($result->command);

        return $result;
    }

    private function measurement(AllocationResult $result): array
    {
        $body = $result->command->resultBody;

        return ['byte_seconds' => $body['byte_seconds'], 'time_weighted_avg' => $body['time_weighted_avg'], 'peak' => $body['peak'], 'latest' => $body['latest']];
    }

    private function checkReplacement(BillableLine $original, BillableLine $replacement): void
    {
        $before = CanonicalJson::decodeStoredObject($original->payload);
        $after = CanonicalJson::decodeStoredObject($replacement->payload);
        Check::same([$original->lineKey, $original->factId, $original->mappingRef, $original->source->key(), '2', '10737418240', $original->digest], [
            $replacement->lineKey, $replacement->factId, $replacement->mappingRef, $replacement->source->key(),
            $replacement->exportRevision, $replacement->quantity, $after->predecessor_digest,
        ], 'Late bytes replace the same export identity');
        foreach (['commercial_basis', 'commercial_mapping', 'usage_fact_id', 'from', 'until', 'unit'] as $key) {
            Check::same(CanonicalJson::encode($before->$key), CanonicalJson::encode($after->$key), 'Original gauge attribution '.$key);
        }
    }

    private function window(string $period, DateTimeImmutable $from, DateTimeImmutable $until, array $bases, array $sources, array $series = []): string
    {
        $id = (string) Str::uuid();
        $this->inputs->registerWindow($this->f->space, $id, 'e44', $period, $from, $until, $bases, $sources,
            Fixture::ref('seller', 'e44'), 'test', Fixture::ref('source', 'e44-feed'), gaugeSeries: $series);

        return $id;
    }

    private function position(string $window, string $partition, string $sequence, array $receipt): SourcePosition
    {
        return new SourcePosition($window, $partition, $sequence, CanonicalJson::commandDigest($receipt));
    }

    private function noUsage(Ref $source, SourcePosition $position, string $reason): void
    {
        Check::same(true, $this->inputs->recordNoUsage($this->f->space, $source, $position, $reason), 'Record '.$reason);
        Check::same(false, $this->inputs->recordNoUsage($this->f->space, $source, $position, $reason), 'Replay '.$reason);
    }

    /** @param list<SourcePosition> $positions */
    private function attest(string $window, string $partition, Ref $source, int $generation, DateTimeImmutable $watermark,
        array $positions = [], ?Ref $repair = null): void
    {
        $pairs = array_map(static fn (SourcePosition $p): array => [$p->sequence, $p->digest], $positions);
        $last = array_key_last($pairs);
        $args = [$this->f->space, $window, $partition, $source, $generation, $pairs[0][0] ?? null,
            $last !== null ? $pairs[$last][0] : null, (string) count($pairs), DeliveryDigest::pairs($pairs), $watermark, $repair];
        Check::same(true, $this->inputs->attest(...$args), 'Attest '.$partition);
        Check::same(false, $this->inputs->attest(...$args), 'Replay attestation '.$partition);
    }

    /** @param list<BillableLine> $lines */
    private function acknowledge(array $lines): void
    {
        $this->acks->positions = array_map(static fn (BillableLine $line): array => [$line->outSeq, $line->digest], $lines);
    }

    private function blocked(string $window, int $generation, string $reason, ?string $partition = null): array
    {
        $result = $this->seal->seal($this->f->space, $window);
        $state = $this->find($window);
        Check::same([$reason, $partition, null, $generation, 'open'], [
            $result->reason, $result->partition, $result->manifest, $state->generation, $state->status,
        ], 'Seal block '.$reason);
        Check::same(null, $this->feed()->manifest($state, $generation + 1), 'Blocked seal writes no manifest');

        return $this->describe($state) + ['reason' => $result->reason, 'input_partition' => $result->partition];
    }

    private function manifest(string $window): array
    {
        $result = $this->seal->seal($this->f->space, $window);
        Check::same(null, $result->reason, 'Seal '.$window);
        $state = $this->find($window);
        $manifest = $this->feed()->manifest($state, $state->generation);
        Check::same(true, $manifest instanceof WindowManifest, 'Read sealed manifest');
        Check::same($result->manifest?->digest, $manifest->digest, 'Sealer and public feed agree');
        Check::same(hash('sha256', $manifest->payload), $manifest->digest, 'Manifest payload digest');

        $payload = json_decode($manifest->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
        foreach ($payload['inputs'] as $input) {
            $rows = $this->f->db->table('trf_source_inputs')->where('window_id', $window)
                ->where('input_partition', $input['input_partition'])->orderBy('source_seq')->get(['source_seq', 'input_digest']);
            $pairs = $rows->map(static fn (object $row): array => [$row->source_seq, $row->input_digest])->all();
            $last = array_key_last($pairs);
            Check::same([(string) count($pairs), $pairs[0][0] ?? null, $last !== null ? $pairs[$last][0] : null, DeliveryDigest::pairs($pairs)],
                [$input['count'], $input['first_seq'], $input['last_seq'], $input['digest']], 'Manifest confirms the input ledger '.$input['input_partition']);
        }

        return ['digest' => $manifest->digest, 'payload' => $payload];
    }

    private function feed(): BillableFeed
    {
        return $this->app->make(BillableFeed::class);
    }

    private static function lineEvidence(BillableLine $line): array
    {
        return ['id' => $line->outboxId, 'digest' => $line->digest,
            'payload' => json_decode($line->payload, true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING)];
    }

    private function find(string $id): BillableWindow
    {
        $windows = array_column($this->feed()->listWindows($this->f->space), null, 'id');

        return $windows[$id];
    }

    private function describe(BillableWindow $window): array
    {
        return ['id' => $window->id, 'period' => $window->periodRef, 'status' => $window->status,
            'generation' => $window->generation, 'out_through' => $window->outThrough];
    }

    private function ledger(): array
    {
        return $this->sandbox->connection()->table('trf_source_inputs')->where('space_id', $this->f->space)
            ->orderBy('input_partition')->orderBy('source_seq')
            ->get(['window_id', 'input_partition', 'source_seq', 'source_ref', 'input_digest', 'fact_revision_id', 'gauge_sample_id', 'outcome'])
            ->map(static fn (object $row): array => (array) $row)->all();
    }
}
