<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Str;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PDO;
use RuntimeException;
use stdClass;
use Tariffler\Core\Access\ApplyAuthorityChange;
use Tariffler\Core\Access\CompatibleSnapshotReader;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Contracts\AuthorityVerifier;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CommandReceipt;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\AuthorityHeadKind;
use Tariffler\Core\Enums\CommandResultCode;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Enums\SnapshotProfile;
use Tariffler\Core\Paritone\LegacyUuidBridge;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\Funding\GrantLedger;
use Tariffler\Quotas\Meters\SeatOccupancy;
use Tariffler\Quotas\Meters\StorageGauge;
use Tariffler\Tests\Access\TestAuthorityVerifier;

require_once __DIR__.'/Fixtures/TestAuthorityVerifier.php';

final class SignedSnapshotExporterS04PostgresTest extends TestCase
{
    private const string PREFIX = 's04_';

    private const string SPACE = '50400000-0000-4000-8000-000000000001';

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
        $this->schema = 'trf_s04_'.bin2hex(random_bytes(10));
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
        $this->subject = new Ref('org', 'account', '01JEC9Q7K1M4N8P2R6S9T3V5WX');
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

    public function test_rejects_incompatible_profile_invalid_metadata_and_expired_slot_or_revision_terms(): void
    {
        // Direct profile compatibility gate.
        SignedSnapshotExporter::assertProfileCompatible(SnapshotProfile::TarifflerPhpExtendedV1);
        $this->assertThrowsInvalid(
            static fn () => SignedSnapshotExporter::assertProfileCompatible(SnapshotProfile::ParitoneClosedV1),
            'paritone_closed_v1 must be rejected for SignedSnapshotExporter issuance.',
        );

        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            storageGaugeReader: static fn (): array => ['used_bytes' => '0', 'max_storage_bytes' => '10240'],
            finiteGrantsReader: static fn (): array => [],
        );
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');
        $baseQuotas = ['max_storage_bytes' => '10240', 'monthly_ai_credits_minor' => '0'];
        $baseRevId = 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9';

        // Incompatible / unknown wire profile metadata rejected before signing.
        foreach (['paritone_closed_v1', 'unknown_v99', ''] as $badProfile) {
            $this->assertThrowsInvalid(
                fn () => $exporter->exportCommercialSnapshot(
                    self::SPACE,
                    $this->subject,
                    $baseRevId,
                    1,
                    'direct',
                    ['app:accounting'],
                    $issuedAt,
                    $expiresAt,
                    $baseQuotas,
                    'svc-s04',
                    $this->secretKey,
                    metadata: ['snapshot_profile' => $badProfile],
                ),
                "Expected rejection for snapshot_profile=[$badProfile].",
            );
        }

        // Malformed mirrored wire metadata rejected before signing.
        foreach ([
            ['edition' => ''],
            ['scope_key' => '   '],
            ['scope_attrs' => ['region' => 123]],
            ['scope_attrs' => 'eu-west'],
        ] as $badMeta) {
            $this->assertThrowsInvalid(
                fn () => $exporter->exportCommercialSnapshot(
                    self::SPACE,
                    $this->subject,
                    $baseRevId,
                    1,
                    'direct',
                    ['app:accounting'],
                    $issuedAt,
                    $expiresAt,
                    $baseQuotas,
                    'svc-s04',
                    $this->secretKey,
                    metadata: $badMeta,
                ),
                'Expected rejection for malformed mirrored metadata.',
            );
        }

        // Expired paid_through_period rejected before signing.
        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                paidThroughPeriod: '2026-11',
            ),
            'Expired paid_through_period must be rejected.',
        );

        // Expired slot_paid_through rejected before signing.
        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                slotPaidThrough: ['app:accounting' => '2026-11'],
            ),
            'Expired slot_paid_through must be rejected.',
        );

        // Expired active revision (tstzrange valid & valid_to) rejected before signing.
        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                activeRevisions: [
                    (object) [
                        'id' => $baseRevId,
                        'funding_mode' => 'direct',
                        'valid' => '[2026-01-01T00:00:00Z,2026-12-03T18:00:00Z)',
                    ],
                ],
            ),
            'Expired revision tstzrange must be rejected.',
        );
        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                activeRevisions: [
                    (object) [
                        'id' => $baseRevId,
                        'funding_mode' => 'direct',
                        'valid_to' => '2026-12-03T18:00:00Z',
                    ],
                ],
            ),
            'Expired revision valid_to must be rejected.',
        );

        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                activeRevisions: [
                    (object) [
                        'id' => $baseRevId,
                        'funding_mode' => 'direct',
                        'valid' => 'empty',
                    ],
                ],
            ),
            'Empty revision tstzrange must be rejected.',
        );
        $this->assertThrowsInvalid(
            fn () => $exporter->exportCommercialSnapshot(
                self::SPACE,
                $this->subject,
                $baseRevId,
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $baseQuotas,
                'svc-s04',
                $this->secretKey,
                activeRevisions: [
                    (object) [
                        'id' => $baseRevId,
                        'funding_mode' => 'direct',
                        'valid' => 'not-a-range',
                    ],
                ],
            ),
            'Unrecognized revision tstzrange must be rejected.',
        );

        // Current boundary period (2026-12) succeeds and round-trips through CompatibleSnapshotReader.
        $valid = $exporter->exportCommercialSnapshot(
            self::SPACE,
            $this->subject,
            $baseRevId,
            1,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            $baseQuotas,
            'svc-s04',
            $this->secretKey,
            paidThroughPeriod: '2026-12',
            slotPaidThrough: ['app:accounting' => '2026-12'],
            metadata: [
                'product_code' => 'aifina',
                'edition' => 'standard',
                'scope_key' => 'venue:ven_01JEC9M4R8W2X7K5N3P6Q1V8YZ',
                'scope_attrs' => ['region' => 'eu-west'],
            ],
            activeRevisions: [
                (object) [
                    'id' => $baseRevId,
                    'funding_mode' => 'direct',
                    'valid' => '[2026-01-01T00:00:00Z,2027-01-01T00:00:00Z)',
                ],
            ],
        );
        self::assertTrue(SignedSnapshotExporter::verify($valid, $this->publicKey));
        $rawValid = self::toEnvelopeJson($valid);
        $parsed = CompatibleSnapshotReader::read($rawValid, SnapshotProfile::TarifflerPhpExtendedV1, ['svc-s04' => $this->publicKey]);
        self::assertSame($rawValid, $parsed->rawBytes);
        self::assertSame(['app:accounting' => '2026-12'], $parsed->slotPaidThrough);
    }

    public function test_revision_expiry_without_epoch_change_aborts_single_export(): void
    {
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('app:accounting');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $assignA = $this->assign('seat-exp-s04', $vA, new DateTimeImmutable('2026-04-01T00:00:00Z'), new DateTimeImmutable('2026-12-31T00:00:00Z'), 'school', revision: 0);
        $epochA = $this->currentEpoch();
        $revA = $this->activeRevisionId($assignA);
        $this->seedStoragePool('107374182400', '4096', '2026-04-01T00:00:00Z', $assignA, $epochA);

        $secondPdo = $this->openSeparatePdo();
        $t = self::PREFIX;
        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: static function () use ($secondPdo, $t, $revA): array {
                // Shorten valid range so the revision expires at effectiveAt WITHOUT bumping policy_epoch.
                $secondPdo->prepare("UPDATE {$t}trf_assignment_revisions SET valid = tstzrange('2026-04-01T00:00:00Z', '2026-04-02T00:00:00Z', '[)') WHERE space_id = ? AND id = ?")
                    ->execute([self::SPACE, $revA]);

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
                serviceKeyId: 'svc-s04',
                secretKey: $this->secretKey,
            );
            self::fail('Expected abort when revision validity changes/expires at unchanged policy_epoch.');
        } catch (RuntimeException $e) {
            self::assertStringContainsString('Assignment revision', $e->getMessage());
            self::assertStringContainsString('changed or expired', $e->getMessage());
        }
    }

    public function test_y1_y3_combined_s02_p12_s03b_round_trip_and_export_for_rust_reader(): void
    {
        // Verify S02a/b/c pure calculations feed the snapshot coherently.
        $atY2 = new DateTimeImmutable('2026-04-02T00:00:00Z');
        $seatsA = SeatOccupancy::countPure(
            limit: 2,
            allocations: [
                ['id' => 'b1', 'pool_id' => 'pool-s04', 'space_id' => self::SPACE, 'member_ref' => 'u1', 'acquired_at' => '2026-04-01T00:00:00Z'],
                ['id' => 'b1-dup', 'pool_id' => 'pool-s04', 'space_id' => self::SPACE, 'member_ref' => 'u1', 'acquired_at' => '2026-04-01T00:00:00Z'],
                ['id' => 'b2', 'pool_id' => 'pool-s04', 'space_id' => self::SPACE, 'member_ref' => 'u2', 'acquired_at' => '2026-04-01T00:00:00Z'],
            ],
            at: $atY2,
            poolId: 'pool-s04',
            unit: 'member',
            spaceId: self::SPACE,
        );
        self::assertSame(2, $seatsA['occupied']);
        self::assertSame(1, $seatsA['ignored']['duplicate']);

        $gauge = StorageGauge::measurePure([
            ['event_at' => '2026-04-01T00:00:00Z', 'observation_seq' => '1', 'revision' => 1, 'input_partition' => 'p1', 'sample_key' => 'g1', 'state' => 'active', 'byte_level' => '10'],
            ['event_at' => '2026-04-01T00:01:00Z', 'observation_seq' => '2', 'revision' => 1, 'input_partition' => 'p1', 'sample_key' => 'g2', 'state' => 'active', 'byte_level' => '30'],
            ['event_at' => '2026-04-01T00:02:00Z', 'observation_seq' => '3', 'revision' => 1, 'input_partition' => 'p1', 'sample_key' => 'g3', 'state' => 'active', 'byte_level' => '5'],
        ], new DateTimeImmutable('2026-04-01T00:00:00Z'), new DateTimeImmutable('2026-04-01T00:03:00Z'));
        self::assertTrue($gauge['complete']);
        self::assertSame('2700.000000', $gauge['byte_seconds']);
        self::assertSame('15', $gauge['time_weighted_avg']);
        self::assertSame('30', $gauge['peak']);
        self::assertSame('5', $gauge['latest']);

        $grantBefore = GrantLedger::remainingPure(
            granted: '5',
            used: '3',
            at: new DateTimeImmutable('2026-04-30T23:59:59Z'),
            startsAt: new DateTimeImmutable('2026-04-01T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2026-05-01T00:00:00Z'),
        );
        $grantAtExpiry = GrantLedger::remainingPure(
            granted: '5',
            used: '3',
            at: new DateTimeImmutable('2026-05-01T00:00:00Z'),
            startsAt: new DateTimeImmutable('2026-04-01T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2026-05-01T00:00:00Z'),
        );
        self::assertSame('2', $grantBefore['available']);
        self::assertSame('0', $grantAtExpiry['available']);

        // Live PG19 Y1: edition A (2 seats) -> transition to B (1 seat) between read and issuance.
        $this->grantAccess();
        [$plan, $feature] = $this->catalogFixture('app:accounting');
        $vA = $this->publish($plan, $feature, 1, RuleState::Limited, '2');
        $vB = $this->publish($plan, $feature, 2, RuleState::Limited, '1');
        $assignA = $this->assign('seat-s04-y1', $vA, new DateTimeImmutable('2026-04-01T00:00:00Z'), null, 'school', revision: 0);
        $epochA = $this->currentEpoch();
        $revA = $this->activeRevisionId($assignA);
        $this->seedStoragePool('107374182400', '4096', '2026-04-01T00:00:00Z', $assignA, $epochA);

        $secondPdo = $this->openSeparatePdo();
        $calls = 0;
        $epochB = null;
        $revB = null;
        $meta = [
            'product_code' => 'aifina',
            'edition' => 'standard',
            'scope_key' => 'venue:ven_01JEC9M4R8W2X7K5N3P6Q1V8YZ',
            'scope_attrs' => ['region' => 'eu-west'],
        ];
        $expiresAt = new DateTimeImmutable('2027-12-01T00:00:00Z');
        $subjectRef = new SubjectRef(
            $this->space,
            $this->subject,
            actor: $this->actor,
            viewer: $this->viewer,
            seller: new Ref('test', 'seller', 'platform'),
            environment: 'test',
        );

        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: function (SubjectRef $subj, DecisionBatch $batch) use (
                &$calls,
                &$epochB,
                &$revB,
                $secondPdo,
                $assignA,
                $vB,
                $epochA,
                $seatsA,
            ): array {
                unset($subj);
                $calls++;
                if ($calls === 1) {
                    [$epochB, $revB] = $this->commitTransitionToB($secondPdo, $assignA, $vB, $epochA);

                    return ['limit' => 2, 'occupied' => $seatsA['occupied']];
                }
                self::assertSame($epochB, $batch->policyEpoch);

                return ['limit' => 1, 'occupied' => 1];
            },
            finiteGrantsReader: static fn (): array => [
                ['grant_id' => 'grant-s04', 'limit_minor' => '5', 'used_minor' => '3', 'remaining_minor' => '2'],
            ],
        );

        $snapshotB = $exporter->exportCommercialBatch(
            subject: $subjectRef,
            serviceKeyId: 'trf-s04-y1',
            secretKey: $this->secretKey,
            expiresAt: $expiresAt,
            slotKeys: ['app:accounting'],
            context: ['service_context' => 'school', 'effective_at' => new DateTimeImmutable('2026-04-02T00:00:00Z')],
            paidThroughPeriod: '2027-12',
            slotPaidThrough: ['app:accounting' => '2027-12'],
            metadata: $meta,
        );
        self::assertSame(2, $calls);
        self::assertNotNull($epochB);
        self::assertNotNull($revB);
        $expectedRevB = LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revB);
        $expectedRevA = LegacyUuidBridge::toPrefixedUlid('assignment_revision', $revA);
        self::assertSame($epochB, $snapshotB->payload['policy_epoch']);
        self::assertSame($expectedRevB, $snapshotB->payload['assignment_revision_id']);
        self::assertSame($revB, LegacyUuidBridge::toLegacyUuid('assignment_revision', $snapshotB->payload['assignment_revision_id']));
        self::assertSame(1, $snapshotB->payload['quotas']['max_concurrent_seats']);
        self::assertSame('1', $snapshotB->payload['features']['app:accounting']['limit_minor']);
        self::assertSame('5', $snapshotB->payload['quotas']['monthly_ai_credits_minor']);

        // Historical A remains readable strictly at known_epoch = epochA (2 seats).
        $historyExporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            catalog: $this->catalog,
            seatOccupancyReader: static fn (): array => ['limit' => 2, 'occupied' => 2],
            finiteGrantsReader: static fn (): array => [
                ['grant_id' => 'grant-s04', 'limit_minor' => '5', 'used_minor' => '3', 'remaining_minor' => '2'],
            ],
        );
        $snapshotA = $historyExporter->exportCommercialBatch(
            subject: $subjectRef,
            serviceKeyId: 'trf-s04-y1',
            secretKey: $this->secretKey,
            expiresAt: $expiresAt,
            slotKeys: ['app:accounting'],
            context: [
                'service_context' => 'school',
                'known_epoch' => $epochA,
                'effective_at' => new DateTimeImmutable('2026-04-02T00:00:00Z'),
            ],
            paidThroughPeriod: '2027-12',
            slotPaidThrough: ['app:accounting' => '2027-12'],
            metadata: $meta,
        );
        self::assertSame($epochA, $snapshotA->payload['policy_epoch']);
        self::assertSame($expectedRevA, $snapshotA->payload['assignment_revision_id']);
        self::assertSame($revA, LegacyUuidBridge::toLegacyUuid('assignment_revision', $snapshotA->payload['assignment_revision_id']));
        self::assertSame(2, $snapshotA->payload['quotas']['max_concurrent_seats']);

        // Verify both B (current) and A (historical) via CompatibleSnapshotReader AND legacy verify().
        $rawB = self::toEnvelopeJson($snapshotB);
        $rawA = self::toEnvelopeJson($snapshotA);
        $keys = ['trf-s04-y1' => $this->publicKey];
        $parsedB = CompatibleSnapshotReader::read($rawB, SnapshotProfile::TarifflerPhpExtendedV1, $keys);
        $parsedA = CompatibleSnapshotReader::read($rawA, SnapshotProfile::TarifflerPhpExtendedV1, $keys);
        self::assertSame($rawB, $parsedB->rawBytes);
        self::assertSame($rawA, $parsedA->rawBytes);
        self::assertSame($expectedRevB, $parsedB->assignmentRevisionId);
        self::assertSame($expectedRevA, $parsedA->assignmentRevisionId);
        self::assertSame(1, $parsedB->quotas['max_concurrent_seats']);
        self::assertSame(2, $parsedA->quotas['max_concurrent_seats']);
        self::assertTrue(SignedSnapshotExporter::verify($snapshotB, $this->publicKey));
        self::assertTrue(SignedSnapshotExporter::verify($snapshotA, $this->publicKey));

        // Optional proof export for cross-language Rust axioma-licensing reader verification.
        $proofOut = getenv('S04_PROOF_OUT');
        if (is_string($proofOut) && $proofOut !== '') {
            $bundle = [
                'key_id' => 'trf-s04-y1',
                'public_key_b64' => base64_encode($this->publicKey),
                'snapshot_b_raw_json' => $rawB,
                'snapshot_b_raw_sha256' => hash('sha256', $rawB),
                'snapshot_b_expected' => [
                    'policy_epoch' => $epochB,
                    'assignment_revision_id' => $expectedRevB,
                    'assignment_revision_uuid' => $revB,
                    'max_concurrent_seats' => 1,
                    'active_slots' => ['app:accounting'],
                    'product_code' => 'aifina',
                    'edition' => 'standard',
                    'scope_key' => 'venue:ven_01JEC9M4R8W2X7K5N3P6Q1V8YZ',
                ],
                'snapshot_a_historical_raw_json' => $rawA,
                'snapshot_a_historical_raw_sha256' => hash('sha256', $rawA),
                'snapshot_a_expected' => [
                    'policy_epoch' => $epochA,
                    'assignment_revision_id' => $expectedRevA,
                    'assignment_revision_uuid' => $revA,
                    'max_concurrent_seats' => 2,
                    'active_slots' => ['app:accounting'],
                ],
            ];
            file_put_contents($proofOut, json_encode($bundle, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR)."\n");
        }
    }

    private static function toEnvelopeJson(SignedSnapshot $snapshot): string
    {
        $envObj = json_decode(CanonicalJson::encode($snapshot->toArray()), associative: false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $envObj);
        $envObj->payload = json_decode($snapshot->canonicalJson, associative: false, flags: JSON_THROW_ON_ERROR);

        return CanonicalJson::encode($envObj);
    }

    private function assertThrowsInvalid(callable $fn, string $message): void
    {
        try {
            $fn();
            self::fail($message);
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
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
            self::SPACE,
            $authority,
            $stream,
            $kind,
            $subject,
            $seq,
            $epoch,
            false,
            '1',
            $operation,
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
            'space_id' => self::SPACE,
            'id' => $plan,
            'plan_key' => 'plan-s04-'.bin2hex(random_bytes(3)),
            'family_key' => 'test',
            'title' => 'Plan S04',
        ]);
        $feature = (string) Str::uuid();
        $this->database->table('trf_features')->insert([
            'space_id' => self::SPACE,
            'id' => $feature,
            'feature_key' => $featureKey,
            'definition_version' => 1,
            'kind' => 'metered',
            'requires_context' => true,
            'handler_id' => BuiltinFeatureEvaluator::ID,
            'handler_version' => '1',
            'config_schema_ref' => (new Ref('test', 'schema', 'builtin'))->key(),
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
        $key = 'publish-s04-'.$version.'-'.bin2hex(random_bytes(3));
        $result = $publisher->publish(self::SPACE, $draft, 2, $key, $this->proof(
            PublishPlanVersion::ACTION,
            $draft,
            $key,
            2,
            $publisher->input(self::SPACE, $draft),
        ));
        self::assertNull($result->rejection, (string) $result->rejection);

        return $draft;
    }

    private function assign(string $key, string $versionId, DateTimeImmutable $from, ?DateTimeImmutable $to, string $context, int $revision): string
    {
        $evidence = new Ref('test', 'evidence', 'ev-'.$key);
        $basis = new Ref('billing', 'subscription', 'sub-s04');
        $operation = 'assign-'.$key.'-'.$revision;
        $input = AssignPlan::input(
            $versionId,
            $this->subject,
            $from,
            $to,
            $evidence,
            $context,
            $key,
            fundingMode: FundingMode::Direct,
            includedBasis: $basis,
        );
        $result = $this->app->make(AssignPlan::class)->assign(
            self::SPACE,
            $key,
            $versionId,
            $this->subject,
            $from,
            $to,
            $revision,
            $operation,
            $this->proof(AssignPlan::ACTION, $key, $operation, $revision, $input),
            $evidence,
            $context,
            $key,
            fundingMode: FundingMode::Direct,
            includedBasis: $basis,
        );
        self::assertNull($result->rejection, (string) $result->rejection);
        self::assertNotNull($result->resultRef);

        return $result->resultRef;
    }

    /** @param array<string, mixed> $input */
    private function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        return new AdminProof(
            $this->actor,
            $this->source,
            self::SPACE,
            $action,
            $resource,
            $key,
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
            'pool_key' => 'pool:storage:s04',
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
            $basisKey = (new Ref('billing', 'subscription', 'sub-s04'))->key();
            $bindingId = (string) Str::uuid();
            $this->database->transaction(function () use ($bindingId, $assignmentId, $basisKey, $meterId, $poolId, $knownFrom): void {
                $this->database->table('trf_pool_bindings')->insert([
                    'space_id' => self::SPACE,
                    'id' => $bindingId,
                    'binding_key' => 'bind:storage:s04',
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

            $pdo->prepare("UPDATE {$t}trf_assignment_revisions SET known = int8range(lower(known), ?, '[)'), closed_by_revision = ? WHERE space_id = ? AND assignment_id = ? AND upper(known) IS NULL")
                ->execute([$newEpoch, $nextRevision, self::SPACE, $assignmentId]);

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

            $pdo->prepare("UPDATE {$t}trf_spaces SET policy_epoch = ? WHERE id = ?")
                ->execute([$newEpoch, self::SPACE]);

            $pdo->commit();

            return [$newEpoch, $newRevId];
        } catch (\Throwable $e) {
            if ($pdo->inTransaction()) {
                $pdo->rollBack();
            }
            throw $e;
        }
    }

    private function openSeparatePdo(): PDO
    {
        $dsn = sprintf(
            'pgsql:host=%s;port=%s;dbname=%s',
            getenv('DB_HOST') ?: '127.0.0.1',
            getenv('DB_PORT') ?: '5432',
            getenv('DB_DATABASE') ?: 'tariffler_test',
        );
        $pdo = new PDO(
            $dsn,
            getenv('DB_USERNAME') ?: 'tariffler',
            getenv('DB_PASSWORD') ?: 'tariffler_ci',
            [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION],
        );
        $pdo->exec("SET search_path TO {$this->schema}");

        return $pdo;
    }
}
