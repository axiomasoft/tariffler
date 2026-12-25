<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use Illuminate\Database\Events\QueryExecuted;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\DB;
use Illuminate\Support\Str;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PDO;
use RuntimeException;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Paritone\LegacyUuidBridge;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/Fixtures/TestAuthorityVerifier.php';

final class SignedSnapshotExporterS01PostgresTest extends TestCase
{
    private const string PREFIX = 's01_';

    private const string SPACE = '50100000-0000-4000-8000-000000000001';

    private CatalogStore $catalog;

    private PostgresConnection $database;

    private string $schema;

    private Ref $space;

    private Ref $actor;

    private Ref $viewer;

    private Ref $source;

    private Ref $subject;

    private TestAuthorityVerifier $verifier;

    private string $secretKey;

    private string $publicKey;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $this->catalog = $this->app->make(CatalogStore::class);
        $this->database = $this->catalog->connection();
        $this->schema = 'trf_s01_'.bin2hex(random_bytes(10));
        $this->database->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $this->database->statement("CREATE SCHEMA {$this->schema}");
        $this->database->setTablePrefix(self::PREFIX);
        $this->database->selectOne("SELECT set_config('search_path', ?, false)", [$this->schema], false);
        $this->app->make('migrator')->path(dirname(__DIR__, 2).'/database/migrations');
        $this->app->make('migrator')->path(dirname(__DIR__, 3).'/quotas/database/migrations');
        self::assertSame(0, Artisan::call('migrate', ['--database' => $this->database->getName(), '--force' => true]), Artisan::output());

        $this->space = new Ref('test', 'space', self::SPACE);
        $this->actor = new Ref('test', 'user', 'actor');
        $this->viewer = new Ref('test', 'user', 'viewer');
        $this->source = new Ref('test', 'source', 'authority-import');
        $this->subject = new Ref('org', 'account', 'tenant-s01');
        $this->verifier = new TestAuthorityVerifier;

        $this->database->table('trf_spaces')->insert([
            'id' => self::SPACE,
            'seller_namespace' => 'test',
            'seller_type' => 'seller',
            'seller_external_id' => 'platform',
            'environment' => 'test',
            'namespace' => 'test',
            'space_key' => 'main',
        ]);

        $keypair = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keypair);
        $this->publicKey = sodium_crypto_sign_publickey($keypair);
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

    public function test_y1_commercial_batch_retries_on_epoch_transition_and_never_mixes_a_and_b(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('app:accounting');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $vB = $this->publish($plan, $feature, 2, RuleState::Limited, '1');

        $startA = new DateTimeImmutable('2026-04-01T00:00:00Z');
        $assignA = $this->assign('seat-assign', $vA, $startA, null, 'school', revision: 0);
        $epochA = $this->currentEpoch();
        $revA = $this->activeRevisionId($assignA);
        $this->seedStoragePool('107374182400', '4096', '2026-04-01T00:00:00Z', $assignA, $epochA);

        $recordedSql = [];
        DB::listen(static function (QueryExecuted $query) use (&$recordedSql): void {
            $recordedSql[] = $query->sql;
        });

        $seatCalls = 0;
        $transitionedEpoch = null;
        $revB = null;
        $secondPdo = $this->openSeparatePdo();
        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: function (SubjectRef $subj, DecisionBatch $batch) use (
                &$seatCalls,
                &$transitionedEpoch,
                &$revB,
                $secondPdo,
                $assignA,
                $vB,
                $epochA,
            ): array {
                unset($subj);
                $seatCalls++;
                if ($seatCalls === 1) {
                    // Simulate concurrent commit of edition B (1 seat) right between read of A and issuance.
                    [$transitionedEpoch, $revB] = $this->commitTransitionToB($secondPdo, $assignA, $vB, $epochA);

                    return ['limit' => 2, 'occupied' => 2];
                }

                // Attempt 2 runs on epoch B and must see B's limit (1 seat), never A's (2 seats).
                self::assertSame($transitionedEpoch, $batch->policyEpoch);

                return ['limit' => 1, 'occupied' => 1];
            },
            finiteGrantsReader: static fn (): array => [],
        );

        $subjectRef = new SubjectRef(
            $this->space,
            $this->subject,
            actor: $this->actor,
            viewer: $this->viewer,
            seller: new Ref('test', 'seller', 'platform'),
            environment: 'test',
        );
        $expiresAt = new DateTimeImmutable('2027-01-01T00:00:00Z');
        $snapshot = $exporter->exportCommercialBatch(
            subject: $subjectRef,
            serviceKeyId: 'svc-s01',
            secretKey: $this->secretKey,
            expiresAt: $expiresAt,
            slotKeys: ['app:accounting'],
            context: ['service_context' => 'school'],
            quotas: ['monthly_ai_credits_minor' => '0'],
        );

        self::assertSame(2, $seatCalls, 'First attempt on epoch A must be discarded and retried on epoch B.');
        self::assertNotNull($transitionedEpoch);
        self::assertNotNull($revB);
        self::assertGreaterThan($epochA, $transitionedEpoch);
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $this->publicKey));
        self::assertSame($transitionedEpoch, $snapshot->payload['policy_epoch']);
        self::assertSame(LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revB), $snapshot->payload['assignment_revision_id']);
        self::assertSame('1', $snapshot->payload['features']['app:accounting']['limit_minor']);
        self::assertSame(1, $snapshot->payload['quotas']['max_concurrent_seats']);
        self::assertSame(1, $snapshot->payload['quotas']['seat_occupancy']['limit']);
        self::assertSame('4096', $snapshot->payload['quotas']['storage_gauge']['used_bytes']);

        $hasRepeatableRead = false;
        foreach ($recordedSql as $sql) {
            if (stripos($sql, 'REPEATABLE READ READ ONLY') !== false) {
                $hasRepeatableRead = true;
                break;
            }
        }
        self::assertTrue($hasRepeatableRead, 'Consistent snapshot read must use REPEATABLE READ READ ONLY.');

        // Old edition A must still be readable strictly via its historical boundary (known_epoch = epochA).
        $historyExporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 2],
            finiteGrantsReader: static fn (): array => [],
        );
        $historicalA = $historyExporter->exportCommercialBatch(
            subject: $subjectRef,
            serviceKeyId: 'svc-s01',
            secretKey: $this->secretKey,
            expiresAt: $expiresAt,
            slotKeys: ['app:accounting'],
            context: [
                'service_context' => 'school',
                'known_epoch' => $epochA,
                'effective_at' => new DateTimeImmutable('2026-04-02T00:00:00Z'),
            ],
            quotas: ['monthly_ai_credits_minor' => '0'],
        );
        self::assertTrue(SignedSnapshotExporter::verify($historicalA, $this->publicKey));
        self::assertSame($epochA, $historicalA->payload['policy_epoch']);
        self::assertSame(LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revA), $historicalA->payload['assignment_revision_id']);
        self::assertSame('2', $historicalA->payload['features']['app:accounting']['limit_minor']);
        self::assertSame(2, $historicalA->payload['quotas']['max_concurrent_seats']);
    }

    public function test_y1_single_export_rejects_epoch_transition_and_fresh_b_read_succeeds(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('app:accounting');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $vB = $this->publish($plan, $feature, 2, RuleState::Limited, '1');

        $assignA = $this->assign('seat-assign-single', $vA, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school', revision: 0);
        $epochA = $this->currentEpoch();
        $revA = $this->activeRevisionId($assignA);
        $this->seedStoragePool('107374182400', '2048', '2026-04-01T00:00:00Z', $assignA, $epochA);

        $secondPdo = $this->openSeparatePdo();
        $epochB = null;
        $revB = null;

        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: function () use (&$epochB, &$revB, $secondPdo, $assignA, $vB, $epochA): array {
                [$epochB, $revB] = $this->commitTransitionToB($secondPdo, $assignA, $vB, $epochA);

                return ['limit' => 2, 'occupied' => 2];
            },
            finiteGrantsReader: static fn (): array => [],
        );

        try {
            $exporter->exportCommercialSnapshot(
                spaceId: self::SPACE,
                subject: $this->subject,
                assignmentRevisionId: $revA,
                policyEpoch: $epochA,
                fundingMode: 'direct',
                activeSlots: ['app:accounting'],
                issuedAt: new DateTimeImmutable('2026-04-02T00:00:00Z'),
                expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
                quotas: ['monthly_ai_credits_minor' => '0'],
                serviceKeyId: 'svc-s01',
                secretKey: $this->secretKey,
            );
            self::fail('Single commercial export must abort when policy_epoch changes during export.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Snapshot boundary changed during export', $e->getMessage());
        }

        // Return check: discard the aborted attempt and re-read B cleanly (1 seat, epochB, revB).
        self::assertNotNull($epochB);
        self::assertNotNull($revB);
        $freshExporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: static fn (): array => ['limit' => 1, 'occupied' => 1],
            finiteGrantsReader: static fn (): array => [],
        );
        $subjectB = new SubjectRef(
            $this->space,
            $this->subject,
            actor: $this->actor,
            viewer: $this->viewer,
            seller: new Ref('test', 'seller', 'platform'),
            environment: 'test',
        );
        $snapshotB = $freshExporter->exportCommercialBatch(
            subject: $subjectB,
            serviceKeyId: 'svc-s01',
            secretKey: $this->secretKey,
            expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
            slotKeys: ['app:accounting'],
            context: ['service_context' => 'school'],
            quotas: ['monthly_ai_credits_minor' => '0'],
        );
        self::assertTrue(SignedSnapshotExporter::verify($snapshotB, $this->publicKey));
        self::assertSame($epochB, $snapshotB->payload['policy_epoch']);
        self::assertSame(LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revB), $snapshotB->payload['assignment_revision_id']);
        self::assertSame(1, $snapshotB->payload['quotas']['max_concurrent_seats']);
        self::assertSame('1', $snapshotB->payload['features']['app:accounting']['limit_minor']);
    }

    public function test_meter_version_change_at_unchanged_epoch_aborts_single_and_retries_batch(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('app:accounting');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $assignA = $this->assign('meter-assign', $vA, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school', revision: 0);
        $epochA = $this->currentEpoch();
        $revA = $this->activeRevisionId($assignA);
        $meterId = $this->seedStoragePool('107374182400', '1000', '2026-04-01T00:00:00Z', $assignA, $epochA);

        $secondPdo = $this->openSeparatePdo();
        $injected = false;

        // 1. Single export aborts when gauge version changes even though policy_epoch stays constant.
        $singleExporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: function () use (&$injected, $secondPdo, $meterId): array {
                if (! $injected) {
                    $injected = true;
                    $this->insertGaugeSample($secondPdo, $meterId, 's2', 2, '8192', '2026-04-01T12:00:00Z');
                }

                return ['limit' => 2, 'occupied' => 1];
            },
            finiteGrantsReader: static fn (): array => [],
        );

        try {
            $singleExporter->exportCommercialSnapshot(
                spaceId: self::SPACE,
                subject: $this->subject,
                assignmentRevisionId: $revA,
                policyEpoch: $epochA,
                fundingMode: 'direct',
                activeSlots: ['app:accounting'],
                issuedAt: new DateTimeImmutable('2026-04-02T00:00:00Z'),
                expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
                quotas: ['monthly_ai_credits_minor' => '0'],
                serviceKeyId: 'svc-s01',
                secretKey: $this->secretKey,
            );
            self::fail('Expected abort when gauge meter version changed at unchanged policy_epoch.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Metering source version changed during export', $e->getMessage());
        }
        self::assertSame($epochA, $this->currentEpoch(), 'policy_epoch must remain unchanged.');

        // 2. Batch export detects the same meter version drift, discards attempt 1, and retries cleanly.
        $batchSeatCalls = 0;
        $batchExporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: function () use (&$batchSeatCalls, $secondPdo, $meterId): array {
                $batchSeatCalls++;
                if ($batchSeatCalls === 1) {
                    $this->insertGaugeSample($secondPdo, $meterId, 's3', 3, '16384', '2026-04-01T18:00:00Z');
                }

                return ['limit' => 2, 'occupied' => 1];
            },
            finiteGrantsReader: static fn (): array => [],
        );

        $snapshot = $batchExporter->exportCommercialBatch(
            subject: new SubjectRef(
                $this->space,
                $this->subject,
                actor: $this->actor,
                viewer: $this->viewer,
                seller: new Ref('test', 'seller', 'platform'),
                environment: 'test',
            ),
            serviceKeyId: 'svc-s01',
            secretKey: $this->secretKey,
            expiresAt: new DateTimeImmutable('2027-01-01T00:00:00Z'),
            slotKeys: ['app:accounting'],
            context: ['service_context' => 'school'],
            quotas: ['monthly_ai_credits_minor' => '0'],
        );

        self::assertSame(2, $batchSeatCalls);
        self::assertSame($epochA, $snapshot->payload['policy_epoch']);
        self::assertSame('16384', $snapshot->payload['quotas']['storage_gauge']['used_bytes']);
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $this->publicKey));
    }

    public function test_separate_store_control_position_and_epoch_mismatch_fail_closed(): void
    {
        $decide = $this->app->make(DecideAccess::class);
        $issued = new DateTimeImmutable('2026-04-02T00:00:00Z');
        $expires = new DateTimeImmutable('2027-01-01T00:00:00Z');

        // 1. Conflicting control_position across separate stores.
        $conflictingPos = new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: static fn (): array => ['max_storage_bytes' => '1000', 'used_bytes' => '10', 'control_position' => 'lsn-10'],
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 1, 'control_position' => 'lsn-11'],
            finiteGrantsReader: static fn (): array => [],
        );
        try {
            $conflictingPos->exportCommercialSnapshot(
                self::SPACE, $this->subject, 'rev-1', 5, 'direct', ['app:accounting'],
                $issued, $expires, ['monthly_ai_credits_minor' => '0'], 'svc-s01', $this->secretKey,
            );
            self::fail('Mismatched control_position must fail closed.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('does not match', $e->getMessage());
        }

        // 2. Unproven shared position (one store declares control_position, another omits it).
        $missingPos = new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: static fn (): array => ['max_storage_bytes' => '1000', 'used_bytes' => '10', 'control_position' => 'lsn-10'],
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 1],
            finiteGrantsReader: static fn (): array => [],
        );
        try {
            $missingPos->exportCommercialSnapshot(
                self::SPACE, $this->subject, 'rev-1', 5, 'direct', ['app:accounting'],
                $issued, $expires, ['monthly_ai_credits_minor' => '0'], 'svc-s01', $this->secretKey,
            );
            self::fail('Missing shared control_position must fail closed.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('missing a shared control_position', $e->getMessage());
        }

        // 3. Explicit epoch mismatch from separate store.
        $wrongEpoch = new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: static fn (): array => ['max_storage_bytes' => '1000', 'used_bytes' => '10', 'policy_epoch' => 4],
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 1],
            finiteGrantsReader: static fn (): array => [],
        );
        try {
            $wrongEpoch->exportCommercialSnapshot(
                self::SPACE, $this->subject, 'rev-1', 5, 'direct', ['app:accounting'],
                $issued, $expires, ['monthly_ai_credits_minor' => '0'], 'svc-s01', $this->secretKey,
            );
            self::fail('Mismatched source policy_epoch must fail closed.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Cross-store boundary mismatch', $e->getMessage());
        }

        // 4. Matching control_position and policy_epoch across all separate stores succeeds.
        $matched = new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: static fn (): array => ['max_storage_bytes' => '1000', 'used_bytes' => '10', 'policy_epoch' => 5, 'control_position' => 'lsn-10'],
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 1, 'policy_epoch' => 5, 'control_position' => 'lsn-10'],
            finiteGrantsReader: static fn (): array => [],
        );
        $snap = $matched->exportCommercialSnapshot(
            self::SPACE, $this->subject, 'rev-1', 5, 'direct', ['app:accounting'],
            $issued, $expires, ['monthly_ai_credits_minor' => '0'], 'svc-s01', $this->secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($snap, $this->publicKey));
        self::assertSame(5, $snap->payload['policy_epoch']);
    }

    public function test_export_batch_live_and_historical_reads_remain_consistent(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('seats.limit');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $vB = $this->publish($plan, $feature, 2, RuleState::Limited, '1');
        $assign = $this->assign('batch-assign', $vA, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school', revision: 0);
        $epochA = $this->currentEpoch();

        $exporter = new SignedSnapshotExporter($this->app->make(DecideAccess::class), catalog: $this->catalog);
        $subjectRef = new SubjectRef(
            $this->space,
            $this->subject,
            actor: $this->actor,
            viewer: $this->viewer,
            seller: new Ref('test', 'seller', 'platform'),
            environment: 'test',
        );
        $expires = new DateTimeImmutable('2027-01-01T00:00:00Z');

        $snapA = $exporter->exportBatch($subjectRef, ['seats.limit'], 'svc-s01', $this->secretKey, $expires, context: ['service_context' => 'school']);
        self::assertTrue(SignedSnapshotExporter::verify($snapA, $this->publicKey));
        self::assertSame($epochA, $snapA->payload['policy_epoch']);
        self::assertSame('2', $snapA->payload['features']['seats.limit']['limit_minor']);

        // Advance to B (1 seat).
        $this->commitTransitionToB($this->openSeparatePdo(), $assign, $vB, $epochA);
        $snapB = $exporter->exportBatch($subjectRef, ['seats.limit'], 'svc-s01', $this->secretKey, $expires, context: ['service_context' => 'school']);
        self::assertTrue(SignedSnapshotExporter::verify($snapB, $this->publicKey));
        self::assertGreaterThan($epochA, $snapB->payload['policy_epoch']);
        self::assertSame('1', $snapB->payload['features']['seats.limit']['limit_minor']);

        // Historical A still reads 2 seats at epochA.
        $histA = $exporter->exportBatch($subjectRef, ['seats.limit'], 'svc-s01', $this->secretKey, $expires, context: [
            'service_context' => 'school',
            'known_epoch' => $epochA,
            'effective_at' => new DateTimeImmutable('2026-04-02T00:00:00Z'),
        ]);
        self::assertTrue(SignedSnapshotExporter::verify($histA, $this->publicKey));
        self::assertSame($epochA, $histA->payload['policy_epoch']);
        self::assertSame('2', $histA->payload['features']['seats.limit']['limit_minor']);
    }

    private function grantAccess(): void
    {
        $this->app->instance(AuthorityVerifier::class, $this->verifier);
        $this->app->forgetInstance(DecideAccess::class);
        $this->import(AuthorityHeadKind::Stream, 1);
        $this->import(AuthorityHeadKind::Subject, 1, $this->actor);
        $this->import(AuthorityHeadKind::Subject, 1, $this->viewer);
    }

    private function import(AuthorityHeadKind $kind, int $seq, ?Ref $actor = null, int $epoch = 1): CommandReceipt
    {
        $authority = TestAuthorityVerifier::authority();
        $stream = TestAuthorityVerifier::stream();
        $subject = $actor === null ? null : TestAuthorityVerifier::subject($actor);
        $operation = $kind->value.'-'.$seq.'-'.($actor?->externalId ?? 'all');
        $input = ApplyAuthorityChange::input($authority, $stream, $kind, $subject, $seq, $epoch, false, '1');
        $receipt = $this->app->make(ApplyAuthorityChange::class)->apply(
            self::SPACE, $authority, $stream, $kind, $subject, $seq, $epoch, false, '1', $operation,
            $this->proof(ApplyAuthorityChange::ACTION, ApplyAuthorityChange::resource($authority, $stream, $subject), $operation, $seq, $input),
        );
        self::assertSame(CommandResultCode::Succeeded, $receipt->resultCode);

        return $receipt;
    }

    /** @return array{string, string} */
    private function catalogFixture(string $featureKey): array
    {
        $plan = (string) Str::uuid();
        $this->database->table('trf_plans')->insert([
            'space_id' => self::SPACE, 'id' => $plan, 'plan_key' => 'plan-'.bin2hex(random_bytes(4)),
            'family_key' => 'test', 'title' => 'Plan S01',
        ]);
        $feature = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE, 'id' => $feature, 'feature_key' => $featureKey, 'definition_version' => 1,
            'kind' => 'metered', 'requires_context' => true, 'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1', 'config_schema_ref' => (new Ref('test', 'schema', 'builtin'))->key(),
            'config_schema_version' => '1',
        ]);

        return [$plan, $feature];
    }

    private function publish(string $planId, string $featureId, int $version, RuleState $state, string $limit): string
    {
        $featureKey = (string) $this->database->table('trf_features')->where('id', $featureId)->value('feature_key');
        $draft = $this->catalog->createDraft(self::SPACE, $planId, $version, terms: [
            $featureKey => ['featureId' => $featureId, 'ruleState' => $state, 'limitMinor' => $limit],
        ]);
        $publisher = $this->app->make(PublishPlanVersion::class);
        $key = 'publish-'.$version.'-'.bin2hex(random_bytes(3));
        $result = $publisher->publish(self::SPACE, $draft, 2, $key, $this->proof(
            PublishPlanVersion::ACTION, $draft, $key, 2, $publisher->input(self::SPACE, $draft),
        ));
        self::assertNull($result->rejection, (string) $result->rejection);

        return $draft;
    }

    private function assign(string $key, string $versionId, DateTimeImmutable $from, ?DateTimeImmutable $to, string $context, int $revision): string
    {
        $evidence = new Ref('test', 'evidence', 'ev-'.$key);
        $basis = new Ref('billing', 'subscription', 'sub-s01');
        $operation = 'assign-'.$key.'-'.$revision;
        $input = AssignPlan::input(
            $versionId, $this->subject, $from, $to, $evidence, $context, $key,
            fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        $result = $this->app->make(AssignPlan::class)->assign(
            self::SPACE, $key, $versionId, $this->subject, $from, $to, $revision, $operation,
            $this->proof(AssignPlan::ACTION, $key, $operation, $revision, $input),
            $evidence, $context, $key,
            fundingMode: FundingMode::Direct, includedBasis: $basis,
        );
        self::assertNull($result->rejection, (string) $result->rejection);
        self::assertNotNull($result->resultRef);

        return $result->resultRef;
    }

    /** @param array<string, mixed> $input */
    private function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        return new AdminProof(
            $this->actor, $this->source, self::SPACE, $action, $resource, $key,
            AdminProof::digest($this->actor, $this->source, self::SPACE, $action, $resource, $key, $revision, $input),
            new DateTimeImmutable('+5 minutes'),
        );
    }

    private function currentEpoch(): int
    {
        return (int) $this->database->table('trf_spaces')->where('id', self::SPACE)->value('policy_epoch');
    }

    private function activeRevisionId(string $assignmentId): string
    {
        /** @var string $id */
        $id = $this->database->table('trf_assignment_revisions')
            ->where('space_id', self::SPACE)
            ->where('assignment_id', $assignmentId)
            ->orderByDesc('id')
            ->value('id');

        return $id;
    }

    private function seedStoragePool(string $granted, string $usedBytes, string $eventAt, ?string $assignmentId = null, int $knownFrom = 1): string
    {
        $meterId = (string) Str::uuid();
        $poolId = (string) Str::uuid();
        $this->database->table('trf_meters')->insert([
            'space_id' => self::SPACE,
            'id' => $meterId,
            'meter_key' => 'storage.bytes',
            'version' => '1',
            'unit' => 'bytes',
            'scale' => 0,
            'aggregation' => 'storage_gauge',
            'dimension_schema' => '{}',
            'handler_id' => 'builtin.storage',
            'handler_version' => '1',
            'digest' => hash('sha256', 'storage.bytes:v1'),
        ]);
        $this->database->table('trf_pools')->insert([
            'space_id' => self::SPACE,
            'id' => $poolId,
            'pool_key' => 'pool:storage:s01',
            'owner_ref' => $this->subject->key(),
            'meter_id' => $meterId,
            'mode' => 'capacity',
            'calendar_ref' => json_encode(['namespace' => 'test', 'type' => 'calendar', 'external_id' => 'utc'], JSON_THROW_ON_ERROR),
            'calendar_version' => '1',
            'calendar_rules' => '{"tz":"UTC"}',
        ]);
        $this->database->table('trf_pool_balances')->insert([
            'space_id' => self::SPACE,
            'pool_id' => $poolId,
            'meter_id' => $meterId,
            'mode' => 'capacity',
            'granted' => $granted,
            'held' => '0',
            'used' => $usedBytes,
            'expired' => '0',
            'frozen' => '0',
        ]);
        if ($assignmentId !== null) {
            $basisKey = (new Ref('billing', 'subscription', 'sub-s01'))->key();
            $bindingId = (string) Str::uuid();
            $this->database->transaction(function () use ($bindingId, $assignmentId, $basisKey, $meterId, $poolId, $knownFrom): void {
                $this->database->table('trf_pool_bindings')->insert([
                    'space_id' => self::SPACE,
                    'id' => $bindingId,
                    'binding_key' => 'bind:storage:s01',
                    'revision' => 1,
                    'segment' => 1,
                    'assignment_id' => $assignmentId,
                    'included_basis_ref' => $basisKey,
                    'coverage_selector' => 'direct',
                    'scope_ref' => $this->subject->key(),
                    'meter_id' => $meterId,
                    'pool_id' => $poolId,
                    'valid' => '[2026-04-01T00:00:00Z,)',
                    'known' => "[{$knownFrom},)",
                    'recorded_at' => '2026-04-01T00:00:00Z',
                ]);
                $this->database->table('trf_pool_binding_pools')->insert([
                    'space_id' => self::SPACE,
                    'binding_id' => $bindingId,
                    'pool_id' => $poolId,
                    'meter_id' => $meterId,
                    'rank' => 1,
                    'role' => 'primary_included',
                ]);
            });
        }
        $this->insertGaugeSample($this->database->getPdo(), $meterId, 's1', 1, $usedBytes, $eventAt);

        return $meterId;
    }

    private function insertGaugeSample(PDO $pdo, string $meterId, string $sampleKey, int $seq, string $byteLevel, string $eventAt): void
    {
        $t = self::PREFIX;
        $id = (string) Str::uuid();
        $windowId = (string) Str::uuid();
        $sourceRef = json_encode(['namespace' => 'test', 'type' => 'source', 'external_id' => 'gauge'], JSON_THROW_ON_ERROR);
        $digest = hash('sha256', $sampleKey.':'.$seq.':'.$byteLevel);
        $partition = 'p-'.$sampleKey;

        $pdo->beginTransaction();
        try {
            $pdo->prepare("INSERT INTO {$t}trf_stream_windows (space_id, id, export_partition, period_ref, starts_at, ends_at, basis_refs) VALUES (?, ?, ?, ?, '2026-04-01T00:00:00Z', '2026-05-01T00:00:00Z', '[]'::jsonb)")
                ->execute([self::SPACE, $windowId, 'exp-'.$sampleKey, '2026-04']);
            $pdo->prepare("INSERT INTO {$t}trf_window_sources (space_id, window_id, input_partition, source_ref) VALUES (?, ?, ?, ?::jsonb)")
                ->execute([self::SPACE, $windowId, $partition, $sourceRef]);
            $pdo->prepare("INSERT INTO {$t}trf_source_inputs (space_id, window_id, input_partition, source_ref, source_seq, input_digest, gauge_sample_id, outcome) VALUES (?, ?, ?, ?::jsonb, ?, ?, ?, 'gauge')")
                ->execute([self::SPACE, $windowId, $partition, $sourceRef, (string) $seq, $digest, $id]);
            $pdo->prepare("INSERT INTO {$t}trf_gauge_samples (space_id, id, series_ref, meter_id, sample_key, revision, input_partition, source_seq, observation_seq, event_at, state, byte_level, digest) VALUES (?, ?, ?, ?, ?, 1, ?, ?, ?, ?, 'active', ?, ?)")
                ->execute([self::SPACE, $id, $this->subject->key(), $meterId, $sampleKey, $partition, (string) $seq, (string) $seq, $eventAt, $byteLevel, $digest]);
            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    /** @return array{int, string} */
    private function commitTransitionToB(PDO $pdo, string $assignmentId, string $vB, int $epochA): array
    {
        $t = self::PREFIX;
        $newEpoch = $epochA + 1;
        $newRevId = (string) Str::uuid();
        $now = (new DateTimeImmutable('2026-04-02T00:00:00Z'))->format('Y-m-d\TH:i:s.u\Z');

        $pdo->beginTransaction();
        try {
            $oldStmt = $pdo->prepare("SELECT revision, subject_ref, service_context, slot, agreement_ref, agreement_revision, component_ref, priority, funding_mode, included_basis_ref, overage_basis_ref, payer_ref, evidence_ref FROM {$t}trf_assignment_revisions WHERE space_id = ? AND assignment_id = ? AND upper(known) IS NULL LIMIT 1");
            $oldStmt->execute([self::SPACE, $assignmentId]);
            /** @var array<string, mixed> $old */
            $old = $oldStmt->fetch(PDO::FETCH_ASSOC);
            $nextRevision = ((int) $old['revision']) + 1;

            // Close known range of revision A at $newEpoch (retaining A strictly in history).
            $pdo->prepare("UPDATE {$t}trf_assignment_revisions SET known = int8range(lower(known), ?, '[)'), closed_by_revision = ? WHERE space_id = ? AND assignment_id = ? AND upper(known) IS NULL")
                ->execute([$newEpoch, $nextRevision, self::SPACE, $assignmentId]);

            // Insert revision B known from [$newEpoch, ∞).
            $pdo->prepare("INSERT INTO {$t}trf_assignment_revisions (space_id, id, assignment_id, revision, segment, subject_ref, service_context, slot, plan_version_id, agreement_ref, agreement_revision, component_ref, priority, funding_mode, included_basis_ref, overage_basis_ref, payer_ref, evidence_ref, recorded_at, valid, known) VALUES (?, ?, ?, ?, 1, ?::jsonb, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?::jsonb, ?, tstzrange('2026-04-01T00:00:00Z', NULL, '[)'), int8range(?, NULL, '[)'))")
                ->execute([
                    self::SPACE,
                    $newRevId,
                    $assignmentId,
                    $nextRevision,
                    $old['subject_ref'],
                    $old['service_context'],
                    $old['slot'],
                    $vB,
                    $old['agreement_ref'],
                    $old['agreement_revision'],
                    $old['component_ref'],
                    $old['priority'],
                    $old['funding_mode'],
                    $old['included_basis_ref'],
                    $old['overage_basis_ref'],
                    $old['payer_ref'],
                    $old['evidence_ref'],
                    $now,
                    $newEpoch,
                ]);

            $pdo->prepare("INSERT INTO {$t}trf_commands (space_id, source_ref, command_kind, operation_key, input_digest, result_code, result_ref, result_body, policy_epoch, recorded_at) VALUES (?, ?::jsonb, 'assign_plan', ?, ?, 'succeeded', ?, '{}'::jsonb, ?, ?)")
                ->execute([
                    self::SPACE,
                    json_encode(['namespace' => 'test', 'type' => 'source', 'external_id' => 'authority-import'], JSON_THROW_ON_ERROR),
                    'transition-b-'.bin2hex(random_bytes(4)),
                    'sha256:'.hash('sha256', $newRevId),
                    $newRevId,
                    $newEpoch,
                    $now,
                ]);

            $pdo->prepare("UPDATE {$t}trf_spaces SET policy_epoch = ?, last_policy_recorded_at = ? WHERE id = ?")
                ->execute([$newEpoch, $now, self::SPACE]);

            $pdo->commit();
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }

        return [$newEpoch, $newRevId];
    }

    private function openSeparatePdo(): PDO
    {
        $cfg = config('database.connections.'.$this->database->getName());
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            $cfg['host'] ?? '127.0.0.1',
            $cfg['port'] ?? '5432',
            $cfg['database'] ?? 'laravel',
        );
        $pdo = new PDO($dsn, (string) ($cfg['username'] ?? ''), (string) ($cfg['password'] ?? ''), [
            PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION,
        ]);
        $pdo->exec("SET search_path TO {$this->schema}, public");

        return $pdo;
    }
}
