<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Revisions;

use Closure;
use Illuminate\Database\QueryException;
use LogicException;
use PHPUnit\Framework\Attributes\TestWith;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Quotas\Data\AllocationResult;
use Tariffler\Quotas\Data\PreapprovedBasis;
use Tariffler\Quotas\Data\ReservationReceipt;
use Tariffler\Quotas\Storage\VerifyProjections;
use Tariffler\Quotas\Tests\Concurrency\ReservationHarness as Fixture;
use Tariffler\Quotas\Usage\CorrectUsage;
use Tariffler\Quotas\Usage\DispatchReservation;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;

trait SplitPhaseCases
{
    public function test_each_prepared_command_commits_or_rolls_back_with_the_host(): void
    {
        $this->seedFunding('300', '1000');
        $this->db->statement('CREATE TEMP TABLE host_actions (action text PRIMARY KEY)');
        $query = Fixture::query('A');
        $reserve = $this->app->make(ReserveUsage::class);
        $dispatch = $this->app->make(DispatchReservation::class);
        $settle = $this->app->make(SettleUsage::class);
        $correct = $this->app->make(CorrectUsage::class);
        $key = $this->fixture->identity($query, ReserveUsage::ACTION, 'work', ReserveUsage::input($query, $this->meter, '100'));
        $held = $this->participateTwice('reserve', fn () => $reserve->prepareReserve($key, $query, $this->meter, '100'), $reserve->executePreparedReserve(...));
        $id = $held->reservationId;
        $key = $this->fixture->identity($query, DispatchReservation::AUTHORIZE, 'send', DispatchReservation::input($query, $id, 1, 1, 'attempt'));
        $sent = $this->participateTwice('dispatch', fn () => $dispatch->prepareAuthorize($key, $query, $id, 1, 1, 'attempt'), $dispatch->executePreparedDispatch(...));
        $at = CommandJournal::now($this->db);
        $fact = $this->revisionFact($at, 'service', '100', 'work', $sent);
        $key = $this->fixture->identity($query, SettleUsage::SETTLE, 'settle', SettleUsage::settleInput($query, $id, $fact));
        $settled = $this->participateTwice('settle', fn () => $settle->prepareSettle($key, $query, $id, $fact), $settle->executePreparedSettle(...));
        self::assertSame('100', $settled->included);
        $replacement = $this->revisionFact($at, 'service', '60', 'work', $sent, 2, $settled->digest);
        $reason = Fixture::ref('reason', 'replacement');
        $key = $this->fixture->identity($query, CorrectUsage::ACTION, 'refund', CorrectUsage::input($query, $replacement, $reason));
        $corrected = $this->participateTwice('correct', fn () => $correct->prepareCorrection($key, $query, $replacement, $reason), $correct->executePreparedCorrection(...));
        self::assertSame('60', $corrected->included);
        self::assertSame('-40', $this->db->table('trf_movements')->where('usage_revision_id', $corrected->revisionId)->whereNotNull('grant_id')->sole()->delta_used);

        $basis = new PreapprovedBasis($this->db->table('trf_consents')->sole()->id, '20', true, false);
        $record = $this->revisionFact($at, 'direct', '20');
        $key = $this->fixture->identity($query, SettleUsage::RECORD, 'direct', SettleUsage::recordInput($query, $basis, $record));
        $recorded = $this->participateTwice('record', fn () => $settle->prepareRecord($key, $query, $basis, $record), $settle->executePreparedRecord(...));
        self::assertSame('20', $recorded->billable);
        self::assertSame(5, $this->db->scalar('SELECT count(*) FROM host_actions'));
        self::assertSame([], $this->app->make(VerifyProjections::class)->verify(Fixture::SPACE));
    }

    private function participateTwice(string $action, Closure $prepare, Closure $execute): AllocationResult|ReservationReceipt
    {
        $prepared = $prepare();
        $this->db->beginTransaction();
        try {
            try {
                $prepare();
                self::fail('Preparation inside a host transaction was accepted.');
            } catch (LogicException $error) {
                self::assertStringContainsString('independent commit', $error->getMessage());
            }
            try {
                $execute($this->db, clone $prepared);
                self::fail('Cloned proof was accepted.');
            } catch (LogicException $error) {
                self::assertStringContainsString('prepared by this service', $error->getMessage());
            }
            $this->db->insert('INSERT INTO host_actions VALUES (?)', [$action]);
            $first = $execute($this->db, $prepared);
            self::assertSame(CommandResultCode::Succeeded, $first->command->resultCode, (string) $first->reason);
        } finally {
            $this->db->rollBack();
        }
        self::assertSame(0, $this->db->scalar('SELECT count(*) FROM host_actions WHERE action = ?', [$action]));
        self::assertNull($this->app->make(CommandJournal::class)->lookup($prepared->identity));

        return $this->db->transaction(function () use ($action, $execute, $prepared) {
            $this->db->insert('INSERT INTO host_actions VALUES (?)', [$action]);

            return $execute($this->db, $prepared);
        });
    }

    #[TestWith(['40001'])]
    #[TestWith(['40P01'])]
    #[TestWith(['55P03'])]
    public function test_host_owns_the_retry_after_a_database_conflict(string $state): void
    {
        $this->seedFunding('300', '1000');
        $query = Fixture::query('A');
        $reserve = $this->app->make(ReserveUsage::class);
        $key = $this->fixture->identity($query, ReserveUsage::ACTION, 'try', ReserveUsage::input($query, $this->meter, '10'));
        $prepared = $reserve->prepareReserve($key, $query, $this->meter, '10');
        $commands = $this->db->getQueryGrammar()->wrapTable('trf_commands');
        $this->db->statement("CREATE FUNCTION fail_write() RETURNS trigger LANGUAGE plpgsql AS \$\$ BEGIN RAISE EXCEPTION 'write conflict' USING ERRCODE = '$state'; END \$\$");
        $this->db->statement("CREATE TRIGGER test_conflict BEFORE INSERT ON $commands FOR EACH ROW EXECUTE FUNCTION fail_write()");
        try {
            $this->db->transaction(fn () => $reserve->executePreparedReserve($this->db, $prepared));
            self::fail('Host transaction committed despite a write conflict.');
        } catch (QueryException $error) {
            self::assertSame($state, $error->errorInfo[0]);
        }
        self::assertNull($this->app->make(CommandJournal::class)->lookup($key));
        $this->db->statement("DROP TRIGGER test_conflict ON $commands");
        $this->db->statement('DROP FUNCTION fail_write()');
        self::assertSame('10', $this->db->transaction(fn () => $reserve->executePreparedReserve($this->db, $prepared))->includedMax);
    }

    public function test_revocation_after_preparation_denies_both_new_and_replayed_commands(): void
    {
        $this->seedFunding('300', '1000');
        $query = Fixture::query('A');
        $reserve = $this->app->make(ReserveUsage::class);
        $prepare = fn (string $op) => $reserve->prepareReserve(
            $this->fixture->identity($query, ReserveUsage::ACTION, $op, ReserveUsage::input($query, $this->meter, '10')), $query, $this->meter, '10');
        $first = $prepare('existing');
        self::assertSame('10', $this->db->transaction(fn () => $reserve->executePreparedReserve($this->db, $first))->includedMax);
        $replay = $prepare('existing');
        $fresh = $prepare('new');
        $this->db->table('trf_authority_heads')->where('head_kind', 'subject')->where('scope_key', $query->actor->key())->update(['blocked' => true]);
        foreach ([$replay, $fresh] as $command) {
            $result = $this->db->transaction(fn () => $reserve->executePreparedReserve($this->db, $command));
            self::assertSame(CommandResultCode::Rejected, $result->command->resultCode);
        }
        self::assertSame(1, $this->db->table('trf_reservations')->count());
    }
}
