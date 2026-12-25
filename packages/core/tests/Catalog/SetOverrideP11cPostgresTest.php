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
use Tariffler\Core\Catalog\SetOverride;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AccessQuery;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CatalogResult;
use Tariffler\Core\Data\CommandIdentity;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\FeatureKind;
use Tariffler\Core\Enums\OverrideAction;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/../Access/Fixtures/TestAuthorityVerifier.php';

final class SetOverrideP11cPostgresTest extends TestCase
{
    private const string PREFIX = 'app_';

    private const string SPACE = 'e11c0000-0000-4000-8000-000000000001';

    private const string OTHER_SPACE = 'e11c0000-0000-4000-8000-000000000002';

    private const string V1 = 'e11c0000-0000-4000-8000-000000000011';

    private CatalogStore $store;

    private PostgresConnection $database;

    private PostgresConnection $primary;

    private string $schema;

    private Ref $spaceRef;

    private Ref $actor;

    private Ref $source;

    private Ref $orgA;

    private Ref $orgB;

    private Ref $authority;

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
        $this->schema = 'trf_p11c_'.bin2hex(random_bytes(8));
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
        $this->authority = TestAuthorityVerifier::authority();
        $this->evidence = new Ref('commerce', 'evidence', 'approval');

        $this->database->table('trf_spaces')->insert([
            [
                'id' => self::SPACE,
                'seller_namespace' => 'commerce',
                'seller_type' => 'seller',
                'seller_external_id' => 'p11c',
                'environment' => 'test',
                'namespace' => 'default',
                'space_key' => 'space-p11c',
            ],
            [
                'id' => self::OTHER_SPACE,
                'seller_namespace' => 'commerce',
                'seller_type' => 'seller',
                'seller_external_id' => 'p11c-other',
                'environment' => 'test',
                'namespace' => 'default',
                'space_key' => 'space-p11c-other',
            ],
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

    public function test_p11c_scoped_override_two_orgs_crash_rollback_replay_conflict_and_boundaries(): void
    {
        $feature = $this->seedFeature('seats', FeatureKind::Metered);
        $v1 = $this->publishUnlimited(1, self::V1, $feature, OverridePolicy::NarrowOnly, 'pub-v1');
        $assignA = $this->assign('school-a-v1', $v1->resultRef, $this->orgA, 'assign-a');
        $assignB = $this->assign('school-b-v1', $v1->resultRef, $this->orgB, 'assign-b');
        $epochBefore = $assignB->policyEpoch;
        self::assertNotNull($epochBefore);
        self::assertNotNull($assignA->resultRef);

        $decide = $this->app->make(DecideAccess::class);
        $overrides = $this->app->make(SetOverride::class);
        $journal = $this->app->make(CommandJournal::class);

        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochBefore))->ruleState);
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgB, '2026-04-15T12:00:00Z', $epochBefore))->ruleState);

        $from = new DateTimeImmutable('2026-04-10T00:00:00Z');
        $until = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $value = ['limit_minor' => '5'];
        $input = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $value, priority: 0,
        );
        $proof = $this->overrideProof('org-a-april', 'override-april', 0, $input);
        $identity = new CommandIdentity($this->spaceRef, $this->source, SetOverride::ACTION, 'override-april', $proof->inputDigest);

        // Simulate crash between inserting trf_overrides row and finalizing trf_commands.
        $this->database->unprepared(<<<SQL
            CREATE FUNCTION {$this->schema}.fail_journal_after_override() RETURNS trigger LANGUAGE plpgsql AS \$\$
            BEGIN
                IF NEW.operation_key = 'override-april' AND NEW.result_code = 'succeeded' THEN
                    IF NOT EXISTS (
                        SELECT 1 FROM {$this->schema}.app_trf_overrides WHERE override_key = 'org-a-april'
                    ) THEN
                        RAISE EXCEPTION 'expected_override_before_journal';
                    END IF;
                    RAISE EXCEPTION 'simulated_override_crash_before_commit' USING ERRCODE = 'P0001';
                END IF;
                RETURN NEW;
            END;
            \$\$;
            CREATE TRIGGER trg_fail_journal_after_override
                BEFORE UPDATE ON {$this->schema}.app_trf_commands
                FOR EACH ROW EXECUTE FUNCTION {$this->schema}.fail_journal_after_override();
        SQL);

        try {
            $overrides->override(
                self::SPACE, 'org-a-april', $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
                0, 'override-april', $proof, $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $value, 0,
            );
            self::fail('Simulated crash before commit should have aborted.');
        } catch (QueryException $exception) {
            self::assertStringContainsString('simulated_override_crash_before_commit', $exception->getMessage());
        } finally {
            $this->database->unprepared("DROP TRIGGER IF EXISTS trg_fail_journal_after_override ON {$this->schema}.app_trf_commands");
            $this->database->unprepared("DROP FUNCTION IF EXISTS {$this->schema}.fail_journal_after_override()");
        }

        // Before commit: zero overrides, zero journal entries for this key, epoch unchanged.
        self::assertSame(0, $this->database->table('trf_overrides')->count());
        self::assertSame(0, $this->database->table('trf_commands')->where('operation_key', 'override-april')->count());
        self::assertSame($epochBefore, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertNull($journal->lookup($identity));

        // Retry succeeds and applies ONLY to org A inside [10, 20) April in the new epoch.
        $committed = $overrides->override(
            self::SPACE, 'org-a-april', $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
            0, 'override-april', $proof, $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $value, 0,
        );
        self::assertNull($committed->rejection);
        $epochAfter = $committed->policyEpoch;
        self::assertSame($epochBefore + 1, $epochAfter);

        // Old epoch still reads Unlimited for both orgs on April 15.
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochBefore))->ruleState);
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgB, '2026-04-15T12:00:00Z', $epochBefore))->ruleState);

        // New epoch enforces half-open [10, 20) April boundaries for org A.
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgA, '2026-04-09T23:59:59Z', $epochAfter))->ruleState);
        foreach (['2026-04-10T00:00:00Z', '2026-04-15T12:00:00Z', '2026-04-19T23:59:59Z'] as $inside) {
            $decision = $decide->decide($this->accessQuery($this->orgA, $inside, $epochAfter));
            self::assertSame(RuleState::Limited, $decision->ruleState);
            self::assertSame('5', $decision->limitMinor);
        }
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgA, '2026-04-20T00:00:00Z', $epochAfter))->ruleState);

        // Neighboring organization B remains Unlimited throughout [10, 20) April in the new epoch.
        foreach (['2026-04-10T00:00:00Z', '2026-04-15T12:00:00Z', '2026-04-19T23:59:59Z'] as $inside) {
            $decision = $decide->decide($this->accessQuery($this->orgB, $inside, $epochAfter));
            self::assertSame(RuleState::Unlimited, $decision->ruleState);
            self::assertNull($decision->limitMinor);
        }

        // Lost response after commit: lookup on primary returns authoritative receipt before retry.
        $lookup = $journal->lookup($identity);
        self::assertNotNull($lookup);
        self::assertSame(CommandResultCode::Succeeded, $lookup->resultCode);
        self::assertTrue($lookup->replayed);
        self::assertSame($committed->resultRef, $lookup->resultRef);
        self::assertSame($epochAfter, $lookup->policyEpoch);
        self::assertEquals($committed->recordedAt, $lookup->recordedAt);

        // Replay with original key and body returns exact same receipt without adding rows.
        $replayed = $overrides->override(
            self::SPACE, 'org-a-april', $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
            0, 'override-april', $proof, $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $value, 0,
        );
        self::assertNull($replayed->rejection);
        self::assertSame($lookup->resultRef, $replayed->resultRef);
        self::assertSame($lookup->policyEpoch, $replayed->policyEpoch);
        self::assertEquals($lookup->recordedAt, $replayed->recordedAt);

        // Modified body (different limit and different priority) under same key returns idempotency_conflict.
        $modifiedValue = ['limit_minor' => '9'];
        $modifiedInput = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $modifiedValue, priority: 7,
        );
        $conflict = $overrides->override(
            self::SPACE, 'org-a-april', $this->orgA, $feature, OverrideAction::NarrowLimit, $from, $until,
            0, 'override-april', $this->overrideProof('org-a-april', 'override-april', 0, $modifiedInput),
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, $modifiedValue, 7,
        );
        self::assertSame('idempotency_conflict', $conflict->rejection);

        // Zero extra effects, priority untouched, boundaries untouched.
        self::assertSame(1, $this->database->table('trf_overrides')->count());
        self::assertSame(0, (int) $this->database->table('trf_overrides')->value('priority'));
        self::assertSame(1, $this->database->table('trf_commands')->where('operation_key', 'override-april')->count());
        self::assertSame($epochAfter, (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch'));
        self::assertSame('5', $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochAfter))->limitMinor);
    }

    public function test_p11c_rectify_subinterval_stale_revision_priority_overlap_and_two_connection_race(): void
    {
        $feature = $this->seedFeature('seats', FeatureKind::Metered);
        $v1 = $this->publishUnlimited(1, self::V1, $feature, OverridePolicy::NarrowOnly, 'pub-v1');
        $assignA = $this->assign('school-a-v1', $v1->resultRef, $this->orgA, 'assign-a');
        $assignB = $this->assign('school-b-v1', $v1->resultRef, $this->orgB, 'assign-b');
        self::assertNotNull($assignA->resultRef);
        self::assertNotNull($assignB->resultRef);

        $decide = $this->app->make(DecideAccess::class);
        $overrides = $this->app->make(SetOverride::class);

        // Revision 1 covers [1 April, 1 May) with limit 10 at priority 0.
        $aprilFrom = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $aprilUntil = new DateTimeImmutable('2026-05-01T00:00:00Z');
        $rev1Input = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $aprilFrom, $aprilUntil,
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '10'], priority: 0,
        );
        $rev1 = $overrides->override(
            self::SPACE, 'org-a-rectify', $this->orgA, $feature, OverrideAction::NarrowLimit, $aprilFrom, $aprilUntil,
            0, 'override-rev1', $this->overrideProof('org-a-rectify', 'override-rev1', 0, $rev1Input),
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '10'], 0,
        );
        self::assertNull($rev1->rejection);
        $epochRev1 = $rev1->policyEpoch;
        self::assertNotNull($epochRev1);

        // Two-connection race revising the same override key on [10, 20) April with expectedRevision=1.
        $subFrom = new DateTimeImmutable('2026-04-10T00:00:00Z');
        $subUntil = new DateTimeImmutable('2026-04-20T00:00:00Z');
        $rev2Input = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '3'], priority: 0,
        );
        $rev2Proof = $this->overrideProof('org-a-rectify', 'override-rev2-winner', 1, $rev2Input);

        $stream = new InputStream;
        $worker = new Process([
            PHP_BINARY, __DIR__.'/Fixtures/override-worker.php',
            $this->schema, self::PREFIX, self::SPACE, 'org-a-rectify', $feature, $assignA->resultRef,
        ], timeout: 20);
        $worker->setInput($stream)->start();
        try {
            self::assertTrue($worker->waitUntil(static fn ($type, $bytes) => $type === Process::OUT && str_contains($bytes, "\n")), $worker->getErrorOutput());
            $session = json_decode(trim($worker->getOutput()), true, flags: JSON_THROW_ON_ERROR);
            self::assertNotSame($session['pid'], $this->database->scalar('SELECT pg_backend_pid()'));

            $this->database->beginTransaction();
            $winner = $overrides->override(
                self::SPACE, 'org-a-rectify', $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
                1, 'override-rev2-winner', $rev2Proof, $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '3'], 0,
            );
            self::assertNull($winner->rejection);
            $epochRev2 = $winner->policyEpoch;
            self::assertSame($epochRev1 + 1, $epochRev2);

            $stream->write("override\n");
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

        // Old epoch still reads limit 10 on April 15; new epoch reads 3 only inside [10, 20) and 10 outside.
        self::assertSame('10', $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochRev1))->limitMinor);
        self::assertSame('10', $decide->decide($this->accessQuery($this->orgA, '2026-04-09T23:59:59Z', $epochRev2))->limitMinor);
        self::assertSame('3', $decide->decide($this->accessQuery($this->orgA, '2026-04-10T00:00:00Z', $epochRev2))->limitMinor);
        self::assertSame('3', $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochRev2))->limitMinor);
        self::assertSame('3', $decide->decide($this->accessQuery($this->orgA, '2026-04-19T23:59:59Z', $epochRev2))->limitMinor);
        self::assertSame('10', $decide->decide($this->accessQuery($this->orgA, '2026-04-20T00:00:00Z', $epochRev2))->limitMinor);
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgB, '2026-04-15T12:00:00Z', $epochRev2))->ruleState);

        // Stale revision, overlapping segment at same priority, and unavailable assignment are rejected without mutation.
        $countBefore = $this->database->table('trf_overrides')->count();
        $stale = $overrides->override(
            self::SPACE, 'org-a-rectify', $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            1, 'override-stale', $this->overrideProof('org-a-rectify', 'override-stale', 1, $rev2Input),
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '3'], 0,
        );
        self::assertSame('stale_revision', $stale->rejection);

        $overlapInput = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '2'], priority: 0,
        );
        $overlap = $overrides->override(
            self::SPACE, 'org-a-duplicate', $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            0, 'override-overlap', $this->overrideProof('org-a-duplicate', 'override-overlap', 0, $overlapInput),
            $this->authority, $this->evidence, 'site-1', $assignA->resultRef, ['limit_minor' => '2'], 0,
        );
        self::assertSame('overlapping_segments', $overlap->rejection);

        $missingAssignment = (string) Str::uuid();
        $missingInput = SetOverride::input(
            $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            $this->authority, $this->evidence, 'site-1', $missingAssignment, ['limit_minor' => '2'], priority: 5,
        );
        $unavailable = $overrides->override(
            self::SPACE, 'org-a-missing', $this->orgA, $feature, OverrideAction::NarrowLimit, $subFrom, $subUntil,
            0, 'override-missing-assignment', $this->overrideProof('org-a-missing', 'override-missing-assignment', 0, $missingInput),
            $this->authority, $this->evidence, 'site-1', $missingAssignment, ['limit_minor' => '2'], 5,
        );
        self::assertSame('assignment_unavailable', $unavailable->rejection);

        self::assertSame($countBefore, $this->database->table('trf_overrides')->count());
        self::assertSame('3', $decide->decide($this->accessQuery($this->orgA, '2026-04-15T12:00:00Z', $epochRev2))->limitMinor);

        // Local block for org A on [12, 14) April overrides narrow_limit while leaving org B untouched.
        $blockFrom = new DateTimeImmutable('2026-04-12T00:00:00Z');
        $blockUntil = new DateTimeImmutable('2026-04-14T00:00:00Z');
        $blockInput = SetOverride::input(
            $this->orgA, $feature, OverrideAction::LocalBlock, $blockFrom, $blockUntil,
            $this->authority, $this->evidence, 'site-1', priority: 1,
        );
        $blocked = $overrides->override(
            self::SPACE, 'org-a-block', $this->orgA, $feature, OverrideAction::LocalBlock, $blockFrom, $blockUntil,
            0, 'override-block', $this->overrideProof('org-a-block', 'override-block', 0, $blockInput),
            $this->authority, $this->evidence, 'site-1', priority: 1,
        );
        self::assertNull($blocked->rejection);
        $epochBlock = $blocked->policyEpoch;
        self::assertNotNull($epochBlock);

        self::assertSame(DecisionOutcome::Deny, $decide->decide($this->accessQuery($this->orgA, '2026-04-13T00:00:00Z', $epochBlock))->outcome);
        self::assertSame(RuleState::Limited, $decide->decide($this->accessQuery($this->orgA, '2026-04-14T00:00:00Z', $epochBlock))->ruleState);
        self::assertSame('3', $decide->decide($this->accessQuery($this->orgA, '2026-04-14T00:00:00Z', $epochBlock))->limitMinor);
        self::assertSame(RuleState::Unlimited, $decide->decide($this->accessQuery($this->orgB, '2026-04-13T00:00:00Z', $epochBlock))->ruleState);

        // Rollback read via legacy CatalogStore facade matches committed local block and preserves history.
        self::assertCount(0, $this->store->localBlocksAt(self::SPACE, $this->orgA, 'site-1', 'seats', new DateTimeImmutable('2026-04-13T00:00:00Z'), $epochRev2));
        self::assertCount(1, $this->store->localBlocksAt(self::SPACE, $this->orgA, 'site-1', 'seats', new DateTimeImmutable('2026-04-13T00:00:00Z'), $epochBlock));
        self::assertCount(0, $this->store->localBlocksAt(self::SPACE, $this->orgB, 'site-1', 'seats', new DateTimeImmutable('2026-04-13T00:00:00Z'), $epochBlock));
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
            seller: new Ref('commerce', 'seller', 'p11c'),
            environment: 'test',
        );
    }

    private function importAuthority(AuthorityHeadKind $kind, int $seq, ?Ref $actor = null): void
    {
        $stream = TestAuthorityVerifier::stream();
        $subject = $actor === null ? null : TestAuthorityVerifier::subject($actor);
        $operation = $kind->value.'-'.$seq.'-'.($actor?->externalId ?? 'all');
        $input = ApplyAuthorityChange::input($this->authority, $stream, $kind, $subject, $seq, 1, false, '1');
        $resource = ApplyAuthorityChange::resource($this->authority, $stream, $subject);
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            self::SPACE, $this->authority, $stream, $kind, $subject, $seq, 1, false, '1', $operation,
            new AdminProof(
                $this->actor, $this->source, self::SPACE, ApplyAuthorityChange::ACTION, $resource, $operation,
                AdminProof::digest($this->actor, $this->source, self::SPACE, ApplyAuthorityChange::ACTION, $resource, $operation, $seq, $input),
                new DateTimeImmutable('+5 minutes'),
            ),
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);
    }

    private function seedFeature(string $key, FeatureKind $kind): string
    {
        $id = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE,
            'id' => $id,
            'feature_key' => $key,
            'definition_version' => 1,
            'kind' => $kind->value,
            'requires_context' => true,
            'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => BuiltinFeatureEvaluator::VERSION,
            'config_schema_ref' => json_encode(['id' => $key], JSON_THROW_ON_ERROR),
            'config_schema_version' => '1',
        ]);

        return $id;
    }

    private function publishUnlimited(int $version, string $id, string $featureId, OverridePolicy $policy, string $operationKey): CatalogResult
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
            'rule_state' => RuleState::Unlimited->value,
            'limit_minor' => null,
            'meter_policy_ref' => null,
            'params_json' => null,
            'schema_version' => null,
            'override_policy' => $policy->value,
            'origin_version_id' => $id,
        ]]);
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

    /** @param array<string, mixed> $input */
    private function overrideProof(string $overrideKey, string $operationKey, int $expectedRevision, array $input): AdminProof
    {
        return new AdminProof(
            $this->actor, $this->source, self::SPACE, SetOverride::ACTION, $overrideKey, $operationKey,
            AdminProof::digest($this->actor, $this->source, self::SPACE, SetOverride::ACTION, $overrideKey, $operationKey, $expectedRevision, $input),
            new DateTimeImmutable('+5 minutes'),
        );
    }
}
