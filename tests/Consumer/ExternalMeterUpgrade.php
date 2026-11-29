<?php

declare(strict_types=1);

namespace Tariffler\Tests\Consumer;

use Illuminate\Foundation\Application;
use LogicException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Quotas\Contracts\MeterDefinition;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Data\SourcePosition;
use Tariffler\Quotas\Data\UsageFact;
use Tariffler\Quotas\Enums\ReservationState;
use Tariffler\Quotas\Usage\ReadUsage;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use TarifflerExample\DurationMeter\MeterPlugin;
use TarifflerExample\DurationMeter\SnapshotMeter;

final readonly class ExternalMeterUpgrade
{
    public function __construct(private Application $app, private QuotaSandbox $sandbox) {}

    public function before(): array
    {
        QuotaFixture::same('1', MeterPlugin::CURRENT, 'Initial extension version');
        $f = new QuotaFixture($this->app, $this->sandbox);
        $handler = $this->handler();
        $meter = $f->registerMeter($handler);
        $basis = ConsumerData::ref('basis', 'v1-contract');
        $pool = $this->fund($f, $basis->externalId, $meter, priority: 1);
        $window = $f->window('november', $f->start, $f->start->modify('+1 month'), $basis);
        $maximum = $handler->estimate(['milliseconds' => '1250'], []);
        QuotaFixture::same('1250', $maximum, '1250 ms in second minor units at scale 3');
        $snapshots = [];
        foreach (['A', 'B'] as $work) {
            $hold = $f->reserve('A', $work, $maximum, $meter);
            QuotaFixture::result($hold->command);
            $row = $f->db->table('trf_decision_snapshots')->where('id', $hold->snapshotId)->sole();
            $body = CanonicalJson::decodeStoredObject($row->body);
            QuotaFixture::same([1, 'meter', '1', 'second', 3, $basis->key()],
                [$row->format_version, $body->meter->handler_id, $body->meter->handler_version, $body->meter->unit, $body->meter->scale, $row->original_basis_ref],
                "Original snapshot $work");
            $snapshots[$work] = ['id' => $hold->snapshotId, 'digest' => $row->digest];
            if ($work === 'A') {
                QuotaFixture::same(true, $f->dispatch('A', $work, $hold)->dispatchAuthorized, 'Dispatch old work A');
            }
        }
        QuotaFixture::same(false, $snapshots['A']['id'] === $snapshots['B']['id'], 'Independent reservations');

        return ['space' => $f->space, 'meter' => $meter, 'pool' => $pool, 'window' => $window,
            'basis' => $basis->key(), 'maximum' => $maximum, 'snapshots' => $snapshots];
    }

    public function after(array $before): array
    {
        QuotaFixture::same('2', MeterPlugin::CURRENT, 'Updated extension version');
        $f = new QuotaFixture($this->app, $this->sandbox, existingSpace: $before['space']);
        $handler = $this->handler();
        $newMeter = $f->registerMeter($handler);
        $basis = ConsumerData::ref('basis', 'v2-contract');
        $this->fund($f, $basis->externalId, $newMeter, priority: 0);
        $f->window('november-v2', $f->start, $f->start->modify('+1 month'), $basis);
        $latest = $f->reserve('A', 'C', $handler->estimate(['microseconds' => '1750000'], []), $newMeter);
        QuotaFixture::result($latest->command);

        $resolver = $this->app->make(SnapshotMeter::class);
        $current = $resolver->forSnapshot($f->space, $latest->snapshotId);
        QuotaFixture::same(['2', $basis->key(), '1750'], [$current['handler']->version(), $current['basis'], $latest->includedMax],
            'New orders use the published meter and new funding basis');

        $a = $this->reservation($f, 'A', $before);
        $b = $this->reservation($f, 'B', $before);
        QuotaFixture::same([ReservationState::Dispatching, ReservationState::Held], [$a->currentState, $b->currentState], 'State retained after Composer update');
        $oldA = $resolver->forSnapshot($f->space, $a->snapshotId);
        $oldB = $resolver->forSnapshot($f->space, $b->snapshotId);
        foreach (['A' => $oldA, 'B' => $oldB] as $work => $original) {
            QuotaFixture::same(['1', 1, $before['snapshots'][$work]['digest'], $before['basis']],
                [$original['handler']->version(), $original['format'], $original['digest'], $original['basis']], "Historical snapshot $work");
        }
        $settled = $f->settle('A', $a, $this->fact($f, $a, $before, $oldA['handler'], '1250', '1'));
        QuotaFixture::result($settled->command);
        QuotaFixture::same(['1250', '0', '0', $before['basis'], $a->snapshotId],
            [$settled->included, $settled->billable, $settled->unresolved, $settled->originalBasis?->key(), $settled->snapshotId], 'Settle A from v1');

        $released = $f->release('A', 'B', $b);
        QuotaFixture::result($released->command);
        QuotaFixture::same([ReservationState::Released, $b->snapshotId], [$released->state, $released->snapshotId], 'Release B from v1');
        $balance = $f->db->table('trf_pool_balances')->where('pool_id', $before['pool'])->sole();
        QuotaFixture::same(['0', '1250'], [(string) $balance->held, (string) $balance->used], 'Release returned the old hold');

        $old = $resolver->forSnapshot($f->space, $settled->snapshotId);
        $corrected = $f->correct('A', $this->fact($f, $a, $before, $old['handler'], '1000', '2', $settled->digest), 'correct-A');
        QuotaFixture::result($corrected->command);
        QuotaFixture::same(['1', '1000', $before['basis'], $a->snapshotId, $before['snapshots']['A']['digest']],
            [$old['handler']->version(), $corrected->included, $corrected->originalBasis?->key(), $corrected->snapshotId, $old['digest']], 'Correct A from v1');
        QuotaFixture::same([0, 2, 0], [
            $f->db->table('trf_reservations')->whereIn('snapshot_id', [$a->snapshotId, $b->snapshotId])
                ->whereIn('state', ['held', 'dispatching', 'pending_reconciliation'])->count(),
            $f->db->table('trf_usage_revisions')->where('snapshot_id', $a->snapshotId)->count(),
            $f->db->table('trf_usage_revisions')->where('snapshot_id', $b->snapshotId)->count(),
        ], 'Only the settled old work has usage revisions and both old holds are closed');

        try {
            SnapshotMeter::assertCanRetireV1();
            throw new LogicException('Retained v1 snapshots must block retirement even after closing both holds.');
        } catch (LogicException $error) {
            QuotaFixture::same('Cannot retire meter@1 while its snapshots are retained.', $error->getMessage(), 'Retirement blocked by retained snapshots');
        }

        return [
            'call' => SettleUsage::class.'::settle',
            'snapshot_format' => $old['format'],
            'settle_A' => ['handler' => 'meter@'.$oldA['handler']->version(), 'included' => $settled->included, 'basis' => $settled->originalBasis?->key()],
            'release_B' => ['handler' => 'meter@'.$oldB['handler']->version(), 'result' => $released->state->value],
            'correct_A' => ['handler' => 'meter@'.$old['handler']->version(), 'included' => $corrected->included, 'basis' => $corrected->originalBasis?->key()],
            'reserve_C' => ['handler' => 'meter@'.$current['handler']->version(), 'included_max' => $latest->includedMax, 'basis' => $current['basis']],
            'old_snapshots' => $before['snapshots'],
            'retirement' => ['live_reservations' => 'blocked', 'retained_snapshots' => 'blocked'],
        ];
    }

    private function handler(): MeterDefinition
    {
        return $this->app->make(Extensions::class)->handler(MeterDefinition::class, 'meter@'.MeterPlugin::CURRENT);
    }

    private function fund(QuotaFixture $f, string $name, string $meter, int $priority): string
    {
        $school = $f->query('A')->beneficiary;
        $basis = ConsumerData::ref('basis', $name);
        $assignment = $f->assign($name, $school, $priority, $basis, $school);
        $pool = $f->pool($name, $meter);
        $f->bind('A', $assignment, $basis, 'direct', $pool, '5000', $meter);
        QuotaFixture::result($f->grant($pool, $name, [$name, $school, 'v1', '5000', $f->start, null, ConsumerData::ref('evidence', $name)]));

        return $pool;
    }

    private function reservation(QuotaFixture $f, string $work, array $before): ReservationReceipt
    {
        $query = $f->query('A');
        $identity = $f->identity($query, ReserveUsage::ACTION, $work, ReserveUsage::input($query, $before['meter'], $before['maximum']));
        $receipt = $this->app->make(ReadUsage::class)->status($identity) ?? throw new LogicException("Missing old reserve $work");
        QuotaFixture::same($before['snapshots'][$work]['id'], $receipt->snapshotId, 'Persisted reservation '.$work);

        return $receipt;
    }

    private function fact(QuotaFixture $f, ReservationReceipt $reservation, array $before, MeterDefinition $meter,
        string $milliseconds, string $position, ?string $predecessor = null): UsageFact
    {
        $breakdown = ['milliseconds' => $milliseconds];
        $at = $f->clock->now();

        return new UsageFact($reservation->command->source, 'fact-A', $reservation->currentAttempt, $before['meter'], $meter->describe()['unit'],
            $meter->measure($breakdown, []), $at, $at->modify('+1 second'), ConsumerData::ref('evidence', 'duration'), $breakdown,
            'A', (int) $position, $predecessor, $reservation->snapshotId,
            positions: [new SourcePosition($before['window'], 'worker/november', $position, hash('sha256', "duration-$position"))]);
    }
}
