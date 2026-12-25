<?php

declare(strict_types=1);

namespace Tariffler\Tests\Catalog;

use DateTimeImmutable;
use Illuminate\Database\Migrations\Migrator;
use Illuminate\Database\PostgresConnection;
use Illuminate\Database\QueryException;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Symfony\Component\Process\InputStream;
use Symfony\Component\Process\Process;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\RetirePlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/../Access/Fixtures/TestAuthorityVerifier.php';

final class RetirePlanVersionP11dPostgresTest extends TestCase
{
    private const string PREFIX = 'app_';

    private const string SPACE = 'e11d0000-0000-4000-8000-000000000001';

    private const string V1 = 'e11d0000-0000-4000-8000-000000000011';

    private const string V2 = 'e11d0000-0000-4000-8000-000000000012';

    private const string DRAFT = 'e11d0000-0000-4000-8000-000000000013';

    private CatalogStore $store;

    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private Ref $spaceRef;

    private Ref $actor;

    private Ref $source;

    private Ref $orgA;

    private Ref $orgB;

    private Ref $evidence;

    private string $plan;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();

        $this->store = $this->app->make(CatalogStore::class);
        $this->database = $this->store->connection();
        $this->primary = CentralConnection::database(direct: true);
        $this->app->make(Migrator::class)->path(dirname(__DIR__, 2).'/database/migrations');
        $this->database->transaction(function (): void {
            $this->database->select('SELECT pg_advisory_xact_lock(hashtext(?))', ['tariffler.catalog.btree_gist']);
            $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        });
        $this->schema = 'trf_p11d_'.bin2hex(random_bytes(8));
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        foreach ([$this->database, $this->primary] as $connection) {
            $connection->setTablePrefix(self::PREFIX);
            $connection->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        }
        $this->app['config']->set('tariffler.lock_timeout_ms', 10000);
        Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]);

        $this->spaceRef = new Ref('tariffler', 'space', self::SPACE);
        $this->actor = new Ref('test', 'user', 'actor');
        $this->source = new Ref('test', 'source', 'authority-import');
        $this->orgA = new Ref('acme', 'school', 'school-A');
        $this->orgB = new Ref('acme', 'school', 'school-B');
        $this->evidence = new Ref('commerce', 'evidence', 'approval');

        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE,
            'seller_namespace' => 'commerce',
            'seller_type' => 'seller',
            'seller_external_id' => 'p11d',
            'environment' => 'test',
            'namespace' => 'default',
            'space_key' => 'space-p11d',
        ]);
        $this->plan = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $this->plan, 'plan_key' => 'pro', 'family_key' => 'main', 'title' => 'Pro',
        ]);

        $this->app->instance(AuthorityVerifier::class, new TestAuthorityVerifier);
        $this->importAuthority(AuthorityHeadKind::Stream, 1);
        $this->importAuthority(AuthorityHeadKind::Subject, 1, $this->actor);
    }

    protected function tearDown(): void
    {
        try {
            if (isset($this->schema)) {
                $this->database->statement("DROP SCHEMA IF EXISTS {$this->schema} CASCADE");
            }
        } finally {
            parent::tearDown();
        }
    }

    public function test_p11d_retire_crash_rollback_replay_conflict_blocks_new_sales_and_preserves_history(): void
    {
        $feature = $this->seedFeature('seats');
        $v1 = $this->publishVersion(1, self::V1, $feature, '10', 'pub-v1');
        $assignA = $this->assign('school-a-v1', $v1->resultRef, $this->orgA, 'assign-a-v1');
        $v2 = $this->publishVersion(2, self::V2, $feature, '20', 'pub-v2');
        $epochBefore = $v2->policyEpoch;
        self::assertNotNull($epochBefore);
        self::assertNotNull($assignA->resultRef);

        $retirer = $this->app->make(RetirePlanVersion::class);
        $journal = $this->app->make(CommandJournal::class);
        $decide = $this->app->make(DecideAccess::class);

        $v1Revision = (int) $this->database->table('trf_plan_versions')->where('id', self::V1)->value('draft_revision');
        $retireProof = $this->retireProof(self::V1, 'retire-v1', $v1Revision);
        $identity = new CommandIdentity($this->spaceRef, $this->source, RetirePlanVersion::ACTION, 'retire-v1', $retireProof->inputDigest);

        // Simulate crash between updating trf_plan_versions to retired and finalizing trf_commands.
        $this->database->unprepared(<<<SQL
            CREATE FUNCTION {$this->schema}.fail_journal_after_retire() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.operation_key = 'retire-v1' AND NEW.result_code = 'succeeded' THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM {$this->schema}.app_trf_plan_versions
                        WHERE id = '{$this->v1()}' AND state = 'retired' AND retired_at IS NOT NULL
                    ) THEN
                        RAISE EXCEPTION 'expected_retired_before_journal';
                    END IF;
                    RAISE EXCEPTION 'simulated_retire_crash_before_commit' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER trg_fail_journal_after_retire
                BEFORE UPDATE ON {$this->schema}.app_trf_commands
                FOR EACH ROW EXECUTE FUNCTION {$this->schema}.fail_journal_after_retire();
        SQL);

        try {
            $retirer->retire(self::SPACE, self::V1, $v1Revision, 'retire-v1', $retireProof);
            self::fail('Simulated crash before commit should have aborted.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('simulated_retire_crash_before_commit', $exception->getMessage());
        } finally {
            $this->database->unprepared("DROP TRIGGER IF EXISTS trg_fail_journal_after_retire ON {$this->schema}.app_trf_commands");
            $this->database->unprepared("DROP FUNCTION IF EXISTS {$this->schema}.fail_journal_after_retire()");
        }

        // Before commit: v1 remains published, zero journal rows for retire-v1, epoch unchanged.
        $afterCrash = $this->database->table('trf_plan_versions')->where('id', self::V1)->sole();
        self::assertSame('published', $afterCrash->state);
        self::assertNull($afterCrash->retired_at);
        self::assertSame(0, $this->database->table('trf_commands')->where('operation_key', 'retire-v1')->count());
        self::assertSame($epochBefore, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertNull($journal->lookup($identity));

        // Retry succeeds and retires v1.
        $retired = $retirer->retire(self::SPACE, self::V1, $v1Revision, 'retire-v1', $retireProof);
        self::assertNull($retired->rejection);
        self::assertSame(self::V1, $retired->resultRef);
        $epochRetired = $retired->policyEpoch;
        self::assertSame($epochBefore + 1, $epochRetired);

        $v1Row = $this->database->table('trf_plan_versions')->where('id', self::V1)->sole();
        self::assertSame('retired', $v1Row->state);
        self::assertNotNull($v1Row->retired_at);

        // Lost response after commit: lookup on primary returns authoritative receipt before retry.
        $lookup = $journal->lookup($identity);
        self::assertNotNull($lookup);
        self::assertSame(CommandResultCode::Succeeded, $lookup->resultCode);
        self::assertTrue($lookup->replayed);
        self::assertSame(self::V1, $lookup->resultRef);
        self::assertSame($epochRetired, $lookup->policyEpoch);
        self::assertEquals($retired->recordedAt, $lookup->recordedAt);

        // Replay with original key returns exact same receipt without adding rows or advancing epoch.
        $replayed = $retirer->retire(self::SPACE, self::V1, $v1Revision, 'retire-v1', $retireProof);
        self::assertNull($replayed->rejection);
        self::assertSame($lookup->resultRef, $replayed->resultRef);
        self::assertSame($lookup->policyEpoch, $replayed->policyEpoch);
        self::assertEquals($lookup->recordedAt, $replayed->recordedAt);

        // Modified body (different expectedRevision or different versionId) with same key returns idempotency_conflict.
        $conflictRev = $retirer->retire(self::SPACE, self::V1, $v1Revision + 1, 'retire-v1', $this->retireProof(self::V1, 'retire-v1', $v1Revision + 1));
        self::assertSame('idempotency_conflict', $conflictRev->rejection);

        $v2Revision = (int) $this->database->table('trf_plan_versions')->where('id', self::V2)->value('draft_revision');
        $conflictVersion = $retirer->retire(self::SPACE, self::V2, $v2Revision, 'retire-v1', $this->retireProof(self::V2, 'retire-v1', $v2Revision));
        self::assertSame('idempotency_conflict', $conflictVersion->rejection);
        self::assertSame('published', $this->database->table('trf_plan_versions')->where('id', self::V2)->value('state'));

        // New sale of retired v1 is rejected without changing assignments or epoch.
        $rejectedSale = $this->assign('school-b-v1', self::V1, $this->orgB, 'assign-b-v1');
        self::assertSame('version_unavailable', $rejectedSale->rejection);
        self::assertSame(1, $this->database->table('trf_assignments')->count());
        self::assertSame($epochRetired, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));

        // Existing v1 assignment remains readable in both old and new epochs via CatalogStore and DecideAccess.
        $oldRows = $this->store->assignmentsAt(self::SPACE, $this->orgA, 'site-1', new DateTimeImmutable('2026-04-15T00:00:00Z'), $epochBefore);
        $newRows = $this->store->assignmentsAt(self::SPACE, $this->orgA, 'site-1', new DateTimeImmutable('2026-04-15T00:00:00Z'), $epochRetired);
        self::assertCount(1, $oldRows);
        self::assertCount(1, $newRows);
        self::assertSame($assignA->resultRef, $oldRows[0]->assignment_id);
        self::assertSame($assignA->resultRef, $newRows[0]->assignment_id);
        self::assertSame(self::V1, $oldRows[0]->plan_version_id);
        self::assertSame(self::V1, $newRows[0]->plan_version_id);
        self::assertSame('10', $this->store->terms(self::SPACE, self::V1)['seats']->limitMinor);

        $oldDecision = $decide->decide($this->accessQuery($this->orgA, '2026-04-15T00:00:00Z', $epochBefore));
        $newDecision = $decide->decide($this->accessQuery($this->orgA, '2026-04-15T00:00:00Z', $epochRetired));
        self::assertSame(RuleState::Limited, $oldDecision->ruleState);
        self::assertSame('10', $oldDecision->limitMinor);
        self::assertSame(RuleState::Limited, $newDecision->ruleState);
        self::assertSame('10', $newDecision->limitMinor);

        // New sale of published v2 still succeeds for org B.
        $saleV2 = $this->assign('school-b-v2', self::V2, $this->orgB, 'assign-b-v2');
        self::assertNull($saleV2->rejection);
        $epochAfterV2Sale = $saleV2->policyEpoch;
        self::assertNotNull($epochAfterV2Sale);
        self::assertSame('20', $decide->decide($this->accessQuery($this->orgB, '2026-04-15T00:00:00Z', $epochAfterV2Sale))->limitMinor);

        // Re-retiring v1, retiring v2 with wrong revision, and retiring a draft all fail with stale_revision without bumping epoch.
        self::assertSame('stale_revision', $retirer->retire(self::SPACE, self::V1, $v1Revision, 'retire-v1-again', $this->retireProof(self::V1, 'retire-v1-again', $v1Revision))->rejection);
        self::assertSame('stale_revision', $retirer->retire(self::SPACE, self::V2, $v2Revision + 1, 'retire-v2-stale', $this->retireProof(self::V2, 'retire-v2-stale', $v2Revision + 1))->rejection);
        $this->draft(3, self::DRAFT, $feature, '30');
        $draftRevision = (int) $this->database->table('trf_plan_versions')->where('id', self::DRAFT)->value('draft_revision');
        self::assertSame('stale_revision', $retirer->retire(self::SPACE, self::DRAFT, $draftRevision, 'retire-draft', $this->retireProof(self::DRAFT, 'retire-draft', $draftRevision))->rejection);
        self::assertSame('published', $this->database->table('trf_plan_versions')->where('id', self::V2)->value('state'));
        self::assertSame('draft', $this->database->table('trf_plan_versions')->where('id', self::DRAFT)->value('state'));
        self::assertSame($epochAfterV2Sale, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertSame(1, $this->database->table('trf_commands')->where('command_kind', RetirePlanVersion::ACTION)->where('result_code', 'succeeded')->count());

        // Storage-level immutability: retired version cannot be deleted or have retired_at altered.
        foreach ([
            fn () => $this->database->table('trf_plan_versions')->where('id', self::V1)->update(['retired_at' => '2027-01-01T00:00:00Z']),
            fn () => $this->database->table('trf_plan_versions')->where('id', self::V1)->delete(),
        ] as $forbiddenWrite) {
            try {
                $forbiddenWrite();
                self::fail('Retired plan version must remain immutable in storage.');
            } catch (QueryException $exception) {
                self::assertSame('55000', (string) $exception->getCode());
            }
        }
    }

    public function test_p11d_concurrent_retire_allows_exactly_one_winner(): void
    {
        $feature = $this->seedFeature('seats');
        $v2 = $this->publishVersion(2, self::V2, $feature, '20', 'pub-v2');
        $v2Revision = (int) $this->database->table('trf_plan_versions')->where('id', self::V2)->value('draft_revision');
        $retirer = $this->app->make(RetirePlanVersion::class);

        $stream = new InputStream;
        $worker = new Process([
            PHP_BINARY, __DIR__.'/Fixtures/retire-worker.php',
            $this->schema, self::PREFIX, self::SPACE, self::V2, (string) $v2Revision,
        ], timeout: 20);
        $worker->setInput($stream)->start();
        try {
            self::assertTrue($worker->waitUntil(static fn ($type, $bytes) => $type === Process::OUT && str_contains($bytes, "\n")), $worker->getErrorOutput());
            $session = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotSame($session['pid'], $this->database->scalar('SELECT pg_backend_pid()'));

            $this->database->beginTransaction();
            $winner = $retirer->retire(self::SPACE, self::V2, $v2Revision, 'retire-v2-winner', $this->retireProof(self::V2, 'retire-v2-winner', $v2Revision));
            self::assertNull($winner->rejection);
            self::assertSame($v2->policyEpoch + 1, $winner->policyEpoch);

            $stream->write("retire\n");
            $stream->close();
            $waiting = false;
            $deadline = microtime(true) + 5;
            do {
                $worker->isRunning();
                $this->database->select('SELECT pg_stat_clear_snapshot()');
                $waiting = (bool) $this->database->scalar(
                    "SELECT EXISTS (SELECT 1 FROM pg_stat_activity WHERE pid = ? AND wait_event_type = 'Lock')",
                    [$session['pid']],
                );
                if (! $waiting) {
                    usleep(20000);
                }
            } while (! $waiting && microtime(true) < $deadline);
            self::assertTrue($waiting, $worker->getErrorOutput());
            $this->database->commit();

            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            [, $outcomeJson] = explode("\n", trim($worker->getOutput()));
            $outcome = json_decode($outcomeJson, true, flags: JSON_THROW_ON_ERROR);
            self::assertSame('stale_revision', $outcome['rejection']);
            self::assertNull($outcome['epoch']);
        } finally {
            if ($this->database->transactionLevel() > 0) {
                $this->database->rollBack();
            }
            $worker->stop(0);
        }

        self::assertSame('retired', $this->database->table('trf_plan_versions')->where('id', self::V2)->value('state'));
        self::assertSame(1, $this->database->table('trf_commands')->where('command_kind', RetirePlanVersion::ACTION)->where('result_code', 'succeeded')->count());
        self::assertSame('20', $this->store->terms(self::SPACE, self::V2)['seats']->limitMinor);
    }

    private function v1(): string
    {
        return self::V1;
    }

    private function accessQuery(Ref $beneficiary, string $effectiveAt, int $knownEpoch): AccessQuery
    {
        return new AccessQuery(
            $this->spaceRef,
            $this->actor,
            $beneficiary,
            'seats',
            'site-1',
            new DateTimeImmutable($effectiveAt),
            knownEpoch: $knownEpoch,
            seller: new Ref('commerce', 'seller', 'p11d'),
            environment: 'test',
        );
    }

    private function importAuthority(AuthorityHeadKind $kind, int $seq, ?Ref $actor = null): void
    {
        $stream = TestAuthorityVerifier::stream();
        $subject = $actor === null ? null : TestAuthorityVerifier::subject($actor);
        $operation = $kind->value.'-'.$seq.'-'.($actor?->externalId ?? 'all');
        $authority = TestAuthorityVerifier::authority();
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, $seq, 1, false, '1');
        $resource = ApplyAuthorityChange::resource($authority, $stream, $subject);
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            self::SPACE, $authority, $stream, $kind, $subject, $seq, 1, false, '1', $operation,
            new AdminProof(
                $this->actor, $this->source, self::SPACE, ApplyAuthorityChange::ACTION, $resource, $operation,
                AdminProof::digest($this->actor, $this->source, self::SPACE, ApplyAuthorityChange::ACTION, $resource, $operation, $seq, $input),
                new DateTimeImmutable('+5 minutes'),
            ),
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
    }

    private function seedFeature(string $key): string
    {
        $id = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE,
            'id' => $id,
            'feature_key' => $key,
            'definition_version' => 1,
            'kind' => FeatureKind::Metered->value,
            'requires_context' => false,
            'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_ref' => json_encode(['id' => $key], JSON_THROW_ON_ERROR),
            'config_schema_version' => '1',
        ]);

        return $id;
    }

    private function draft(int $version, string $id, string $featureId, string $limitMinor): void
    {
        $this->database->table('trf_plan_versions')->insert([
            'space_id' => self::SPACE, 'id' => $id, 'plan_id' => $this->plan, 'version' => $version,
        ]);
        $this->store->insertTerms($this->database, [[
            'space_id' => self::SPACE,
            'id' => (string) Str::uuid(),
            'version_id' => $id,
            'feature_id' => $featureId,
            'feature_key' => 'seats',
            'rule_state' => RuleState::Limited->value,
            'limit_minor' => $limitMinor,
            'meter_policy_ref' => null,
            'params_json' => null,
            'schema_version' => null,
            'override_policy' => 'forbidden',
            'origin_version_id' => $id,
        ]]);
    }

    private function publishVersion(int $version, string $id, string $featureId, string $limitMinor, string $operationKey): CatalogResult
    {
        $this->draft($version, $id, $featureId, $limitMinor);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $rev = (int) $this->database->table('trf_plan_versions')->where('id', $id)->value('draft_revision');
        $input = $publisher->input(self::SPACE, $id);
        $proof = new AdminProof(
            $this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $id, $operationKey,
            AdminProof::digest($this->actor, $this->source, self::SPACE, PublishPlanVersion::ACTION, $id, $operationKey, $rev, $input),
            new DateTimeImmutable('+5 minutes'),
        );

        return $publisher->publish(self::SPACE, $id, $rev, $operationKey, $proof);
    }

    private function assign(string $key, ?string $versionId, Ref $subject, string $operationKey): CatalogResult
    {
        self::assertNotNull($versionId);
        $from = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $until = new DateTimeImmutable('2026-05-01T00:00:00Z');
        $input = AssignPlan::input($versionId, $subject, $from, $until, $this->evidence, 'site-1', 'site');
        $proof = new AdminProof(
            $this->actor, $this->source, self::SPACE, AssignPlan::ACTION, $key, $operationKey,
            AdminProof::digest($this->actor, $this->source, self::SPACE, AssignPlan::ACTION, $key, $operationKey, 0, $input),
            new DateTimeImmutable('+5 minutes'),
        );

        return $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $key, $versionId, $subject, $from, $until, 0, $operationKey, $proof, $this->evidence, 'site-1', 'site',
        );
    }

    private function retireProof(string $versionId, string $operationKey, int $expectedRevision): AdminProof
    {
        return new AdminProof(
            $this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, $versionId, $operationKey,
            AdminProof::digest($this->actor, $this->source, self::SPACE, RetirePlanVersion::ACTION, $versionId, $operationKey, $expectedRevision, []),
            new DateTimeImmutable('+5 minutes'),
        );
    }
}
