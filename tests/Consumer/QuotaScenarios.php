<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Closure;
use DateTimeImmutable;
use Illuminate\Contracts\Container\Container;
use Illuminate\Database\PostgresConnection;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Quotas\Console\SweepReservations;
use Tariffler\Quotas\Contracts\BillableFeed;
use Tariffler\Quotas\Contracts\DeliveryEvidence;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\BillableWindow;
use Tariffler\Quotas\Data\DeliveryAcknowledgement;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\ResolutionEvidence;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Delivery\RecordSourceInput;
use Tariffler\Quotas\Delivery\SealWindow;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Enums\ResolutionDisposition;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Funding\GrantSchedule;
use Tariffler\Quotas\Storage\QuotaStore;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ResolveAllocation;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\CoveragePeriod;
use Tariffler\Sponsorship\Coverage\CoverageRelationship;
use Tariffler\Sponsorship\Coverage\SetCoverage;
use Tariffler\Testkit\ScenarioFixtures as Fixture;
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

        return ['reason' => $first->reason->value, 'scope' => $school->externalId, 'split' => ['10', '0', '0'], 'tie' => $tied->reason->value];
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
            'basis_before_after' => [$v1->externalId, $v2->externalId]];
    }

    public function tranche(): array
    {
        $f = $this->fixture();
        $donor = $f->pool('ministry');
        $recipient = $f->pool('B');
        $basis = Fixture::ref('basis', 'ministry-budget');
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

        return ['transfer' => ['-500', '500'], 'used' => ['ministry' => '0', 'B' => '200'], 'movements' => $movementCount];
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

    private function fixture(): Check
    {
        return new Check($this->app, $this->sandbox);
    }

    private function sharedFixture(): array
    {
        $f = $this->fixture();
        $pool = $f->pool($this->sponsored ? 'ministry' : 'self-pay');
        $basis = Fixture::ref('basis', $this->sponsored ? 'ministry-budget' : 'school-contract');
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
            $sponsor = Fixture::ref('school', 'ministry');
            $assignment = $f->assign('ministry', $sponsor);
            $authority = Fixture::ref('authority', 'commerce');
            $stream = Fixture::ref('stream', 'coverage');
            $f->head($authority, $stream);
        }
        foreach (['A' => [$poolA, $limitA], 'B' => [$poolB, $limitB]] as $school => [$pool, $limit]) {
            $query = $f->query($school);
            $scope = $query->beneficiary;
            $selector = 'direct';
            if ($this->sponsored) {
                $selector = $school === 'B' ? 'mixed' : 'ministry-A';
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
