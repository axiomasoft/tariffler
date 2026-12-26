<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use Closure;
use DateTimeImmutable;
use Illuminate\Database\PostgresConnection;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Exceptions\Graph\MissingExtensionException;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use RuntimeException;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ResolveCoverage;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Catalog\BuiltinFeatureEvaluator;
use Tariffler\Core\Catalog\CompileTerms;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Database\Seeders\AccountingSlotsSeeder;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\OverridePolicy;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Enums\SnapshotProfile;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\HandlerRegistry;
use Tariffler\Core\TarifflerServiceProvider;

final class SignedSnapshotExporterTest extends TestCase
{
    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql');
    }

    public function test_slot_registry_and_accounting_slots_seeder_compile_with_core_plugin(): void
    {
        $expectedCanonical = [
            'app:accounting',
            'conf:trade_warehouse',
            'conf:marketplace_sellers',
            'conf:payroll_zup',
            'conf:construction',
            'conf:holding_vgo',
            'conf:resto',
            'addon:ai_autopilot',
            'addon:local_ai_airgap',
            'conf:enterprise',
            'addon:seat_single',
            'addon:ai_subscription',
            'addon:ai_metered',
        ];

        self::assertSame($expectedCanonical, SlotRegistry::canonicalKeys());
        self::assertSame('conf:trade_warehouse', SlotRegistry::resolve('conf:warehouse'));
        self::assertSame('conf:marketplace_sellers', SlotRegistry::resolve('conf:sellers'));
        self::assertSame('conf:holding_vgo', SlotRegistry::resolve('conf:holding_ifrs'));

        $normalized = SlotRegistry::normalizeActiveSlots([
            'conf:warehouse',
            'app:accounting',
            'conf:holding_ifrs',
            'conf:trade_warehouse',
            'conf:sellers',
        ]);
        self::assertSame([
            'app:accounting',
            'conf:holding_vgo',
            'conf:marketplace_sellers',
            'conf:trade_warehouse',
        ], $normalized);

        $spaceId = '01940000-0000-7000-8000-000000000001';
        $versionId = '01940000-0000-7000-8000-000000000099';
        if (! class_exists(AccountingSlotsSeeder::class)) {
            require_once dirname(__DIR__, 2).'/database/seeders/AccountingSlotsSeeder.php';
        }
        $first = AccountingSlotsSeeder::definitionsForSpace($spaceId);
        $second = AccountingSlotsSeeder::definitionsForSpace($spaceId);
        self::assertCount(13, $first);
        self::assertSame($first, $second);
        self::assertSame($expectedCanonical, array_column($first, 'feature_key'));
        self::assertSame(BuiltinFeatureEvaluator::ID, AccountingSlotsSeeder::HANDLER_ID);
        self::assertSame(BuiltinFeatureEvaluator::VERSION, AccountingSlotsSeeder::HANDLER_VERSION);
        self::assertSame('1', AccountingSlotsSeeder::CONFIG_SCHEMA_VERSION);

        // M6: Compile a tariff end-to-end using the exact rows produced by AccountingSlotsSeeder
        // against the real CorePlugin / HandlerRegistry / BuiltinFeatureEvaluator.
        $termRows = [];
        foreach ($first as $index => $featureRow) {
            $isMetered = $featureRow['kind'] === 'metered';
            $termRows[] = (object) [
                'id' => sprintf('01940000-0000-7000-8000-0000000001%02d', $index + 1),
                'feature_key' => $featureRow['feature_key'],
                'feature_id' => $featureRow['id'],
                'definition_version' => $featureRow['definition_version'],
                'kind' => $featureRow['kind'],
                'rule_state' => $isMetered ? RuleState::Limited->value : RuleState::Enabled->value,
                'limit_minor' => $isMetered ? '50000000' : null,
                'override_policy' => OverridePolicy::Forbidden->value,
                'origin_version_id' => $versionId,
                'handler_id' => $featureRow['handler_id'],
                'handler_version' => $featureRow['handler_version'],
                'params_json' => null,
                'schema_version' => null,
                'config_schema_version' => $featureRow['config_schema_version'],
                'meter_policy_ref' => null,
            ];
        }

        $compiler = new CompileTerms(
            new CatalogStore(new CommandJournal),
            $this->app->make(HandlerRegistry::class),
        );
        $compiled = $compiler->compile($this->fakeTermRowConnection($termRows), $spaceId, $versionId, null);

        self::assertCount(13, $compiled['terms']);
        self::assertSame($expectedCanonical, array_keys($compiled['terms']));
        self::assertMatchesRegularExpression('/\A[0-9a-f]{64}\z/', $compiled['digest']);
        foreach ($expectedCanonical as $slotKey) {
            $compiledTerm = $compiled['terms'][$slotKey]['term'];
            self::assertSame('tariffler.builtin', $compiledTerm->handlerId);
            self::assertSame('1', $compiledTerm->handlerVersion);
            self::assertSame('1', $compiledTerm->schemaVersion);
        }

        // Negative M6 proof: an unregistered handler key such as the broken legacy
        // `tariffler.builtin.slot@1.0.0` fails closed during CompileTerms.
        $brokenRow = clone $termRows[0];
        $brokenRow->handler_id = 'tariffler.builtin.slot';
        $brokenRow->handler_version = '1.0.0';
        $this->expectException(MissingExtensionException::class);
        $compiler->compile($this->fakeTermRowConnection([$brokenRow]), $spaceId, $versionId, null);
    }

    public function test_exports_and_verifies_plane_c_commercial_snapshot_with_pinned_golden_jcs_sha256(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => ['used_bytes' => '2147483648', 'max_storage_bytes' => '107374182400'],
            finiteGrantsReader: static fn (): array => [
                ['grant_id' => 'grant-ai-01', 'limit_minor' => '50000000', 'remaining_minor' => '42000000'],
            ],
        );
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new Ref('org', 'account', '01JEC9Q7K1M4N8P2R6S9T3V5WX');
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-12-03T23:59:59Z');

        // RFC 8785 §3.2.3: U+1F600 (UTF-16BE D83D DE00) MUST sort before U+E000 (UTF-16BE E000) and U+FFFD (FFFD).
        $surrogateMetadata = [
            "\u{FFFD}_bmp_high" => 'after-surrogate',
            "\u{E000}_pua" => 'after-surrogate-too',
            "\u{1F600}_emoji" => 'surrogate-pair-first',
            'ascii_label' => 'plane-c-golden',
        ];

        $snapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $subject,
            assignmentRevisionId: 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
            policyEpoch: 4,
            fundingMode: 'hybrid_partner_sponsored',
            activeSlots: [
                'conf:warehouse',
                'app:accounting',
                'conf:payroll_zup',
                'conf:holding_ifrs',
                'addon:ai_autopilot',
            ],
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            quotas: [
                'max_active_orgs' => 10,
                'max_concurrent_seats' => 25,
                'max_storage_bytes' => '107374182400',
                'monthly_ai_credits_minor' => '50000000',
            ],
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            paidThroughPeriod: '2027-12',
            slotPaidThrough: [
                'conf:warehouse' => '2027-12',
                'app:accounting' => '2027-12',
                'conf:payroll_zup' => '2027-06',
            ],
            seatOccupancy: ['occupied' => 7, 'limit' => 25],
            storageGauge: ['used_bytes' => '2147483648', 'max_storage_bytes' => '107374182400'],
            finiteGrants: [
                ['grant_id' => 'grant-ai-01', 'limit_minor' => '50000000', 'remaining_minor' => '42000000'],
            ],
            metadata: $surrogateMetadata,
        );

        // 1. Service detached Ed25519 signature verifies directly via libsodium and exporter verifier.
        $rawSig = base64_decode($snapshot->signature, true);
        self::assertIsString($rawSig);
        self::assertTrue(sodium_crypto_sign_verify_detached($rawSig, $snapshot->canonicalJson, $publicKey));
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));

        // 2. M9: Pinned hardcoded literal canonical JSON and independently computed SHA-256 hex digests
        // (never recomputed via CanonicalJson::encode on the output).
        $expectedContentSha256 = '4f51de939025a6ba4acdf34eaa3e8246540f4e0cda1b8d5803d1c8ca052fd7c1';
        $expectedSnapshotSha256 = '17a889b87f0cca13acc3d736ddba0f4b70901b0560081f10e47cf91b0fc14adf';
        $expectedCanonicalJson = '{"active_slots":["addon:ai_autopilot","app:accounting","conf:holding_vgo","conf:payroll_zup","conf:trade_warehouse"],'
            .'"assignment_revision_id":"trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9",'
            .'"expires_at":"2027-12-03T23:59:59.000000Z",'
            .'"features":{},'
            .'"funding_mode":"hybrid_partner_sponsored",'
            .'"issued_at":"2026-12-03T18:00:00.000000Z",'
            .'"metadata":{"ascii_label":"plane-c-golden",'
            ."\"\u{1F600}_emoji\":\"surrogate-pair-first\","
            ."\"\u{E000}_pua\":\"after-surrogate-too\","
            ."\"\u{FFFD}_bmp_high\":\"after-surrogate\"},"
            .'"paid_through_period":"2027-12",'
            .'"policy_content_sha256":"4f51de939025a6ba4acdf34eaa3e8246540f4e0cda1b8d5803d1c8ca052fd7c1",'
            .'"policy_epoch":4,'
            .'"quotas":{"finite_grants":[{"grant_id":"grant-ai-01","limit_minor":"50000000","remaining_minor":"42000000"}],'
            .'"max_active_orgs":10,'
            .'"max_concurrent_seats":25,'
            .'"max_storage_bytes":"107374182400",'
            .'"monthly_ai_credits_minor":"50000000",'
            .'"seat_occupancy":{"limit":25,"occupied":7},'
            .'"storage_gauge":{"max_storage_bytes":"107374182400","used_bytes":"2147483648"}},'
            .'"schema":"entitlement.snapshot.v1",'
            .'"slot_paid_through":{"app:accounting":"2027-12","conf:payroll_zup":"2027-06","conf:trade_warehouse":"2027-12"},'
            .'"space_id":"01940000-0000-7000-8000-000000000001",'
            .'"subject":{"external_id":"01JEC9Q7K1M4N8P2R6S9T3V5WX","namespace":"org","type":"account"}}';

        self::assertSame($expectedContentSha256, $snapshot->policyContentSha256);
        self::assertSame($expectedCanonicalJson, $snapshot->canonicalJson);
        self::assertSame($expectedSnapshotSha256, hash('sha256', $snapshot->canonicalJson));

        // 3. Plane C commercial fields and 64-bit decimal strings preserved cleanly.
        self::assertSame('entitlement.snapshot.v1', $snapshot->schema);
        self::assertSame('trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9', $snapshot->payload['assignment_revision_id']);
        self::assertSame(4, $snapshot->payload['policy_epoch']);
        self::assertSame('hybrid_partner_sponsored', $snapshot->payload['funding_mode']);
        self::assertSame('2027-12', $snapshot->payload['paid_through_period']);
        self::assertSame([
            'app:accounting' => '2027-12',
            'conf:payroll_zup' => '2027-06',
            'conf:trade_warehouse' => '2027-12',
        ], $snapshot->payload['slot_paid_through']);
        self::assertSame('107374182400', $snapshot->payload['quotas']['max_storage_bytes']);
        self::assertSame('50000000', $snapshot->payload['quotas']['monthly_ai_credits_minor']);

        // 4. Strictly zero Plane A / Plane B / root .axlic fields in canonical JSON.
        self::assertStringNotContainsString('planeAInstance', $snapshot->canonicalJson);
        self::assertStringNotContainsString('planeBRegcontent', $snapshot->canonicalJson);
        self::assertStringNotContainsString('plane_a_instance', $snapshot->canonicalJson);
        self::assertStringNotContainsString('plane_b_regcontent', $snapshot->canonicalJson);
        self::assertStringNotContainsString('hwBinding', $snapshot->canonicalJson);

        // 5. Merkle inclusion proofs work for commercial leaves.
        self::assertTrue(SignedSnapshotExporter::verifyMerkleProof(
            $snapshot->merkleRoot,
            'meta.paid_through_period',
            '2027-12',
            $snapshot->merkleProofs['meta.paid_through_period'],
        ));
    }

    public function test_jcs_conformance_matches_pinned_cross_language_p01_and_p06_golden_vectors(): void
    {
        // P0.6 JCS-V1: UTF-16 code unit key order (U+1F600 before U+E000 and U+FFE0).
        $v1Input = json_decode('{"\uffe0": 1, "\ue000": 2, "\ud83d\ude00": 3, "\u00e9": 4, "a": 5, "": 6}', flags: JSON_THROW_ON_ERROR);
        $v1Canonical = CanonicalJson::encode($v1Input);
        self::assertSame("{\"\":6,\"a\":5,\"\u{00E9}\":4,\"\u{1F600}\":3,\"\u{E000}\":2,\"\u{FFE0}\":1}", $v1Canonical);
        self::assertSame('7b22223a362c2261223a352c22c3a9223a342c22f09f9880223a332c22ee8080223a322c22efbfa0223a317d', bin2hex($v1Canonical));
        self::assertSame('78763af12edfb6b55954ce0b20aa1eb14a072ae61222dcfc1ab60f9adda4659a', hash('sha256', $v1Canonical));

        // P0.6 JCS-V2: RFC 8785 §3.2.3 sorting example.
        $v2Input = json_decode('{"\r": "cr", "1": "one", "10": "ten", "9": "nine", "": "empty", "\u0080": "c1", "ö": "o_umlaut", "😀": "grin", "\ue000": "pua"}', flags: JSON_THROW_ON_ERROR);
        $v2Canonical = CanonicalJson::encode($v2Input);
        self::assertSame("{\"\":\"empty\",\"\\r\":\"cr\",\"1\":\"one\",\"10\":\"ten\",\"9\":\"nine\",\"\u{0080}\":\"c1\",\"\u{00F6}\":\"o_umlaut\",\"\u{1F600}\":\"grin\",\"\u{E000}\":\"pua\"}", $v2Canonical);
        self::assertSame('7b22223a22656d707479222c225c72223a226372222c2231223a226f6e65222c223130223a2274656e222c2239223a226e696e65222c22c280223a226331222c22c3b6223a226f5f756d6c617574222c22f09f9880223a226772696e222c22ee8080223a22707561227d', bin2hex($v2Canonical));
        self::assertSame('9b344fa587a3f4168d6fc446f5f0b2791234621e375b07bf493580936e59c981', hash('sha256', $v2Canonical));

        // P0.6 JCS-V5: safe int53 boundary ±9007199254740991 and int64 decimal strings.
        $v5Input = json_decode('{"maxSafeInt": 9007199254740991, "minSafeInt": -9007199254740991, "int64MaxMinorStr": "9223372036854775807", "int64MinMinorStr": "-9223372036854775808"}', flags: JSON_THROW_ON_ERROR);
        $v5Canonical = CanonicalJson::encode($v5Input);
        self::assertSame('{"int64MaxMinorStr":"9223372036854775807","int64MinMinorStr":"-9223372036854775808","maxSafeInt":9007199254740991,"minSafeInt":-9007199254740991}', $v5Canonical);
        self::assertSame('01f593351207e77ae535dbb20fa5e902e673fd5c72c6ed6e9513c5f2e87bcbb2', hash('sha256', $v5Canonical));

        // P0.6 JCS-V8: empty object {} vs empty list [] structural parity.
        $v8Input = json_decode('{"emptyMap": {}, "emptyList": [], "nested": {"z": [{}], "a": {"k": []}}}', flags: JSON_THROW_ON_ERROR);
        $v8Canonical = CanonicalJson::encode($v8Input);
        self::assertSame('{"emptyList":[],"emptyMap":{},"nested":{"a":{"k":[]},"z":[{}]}}', $v8Canonical);
        self::assertSame('871ace0602b98af139e99c5a5482d402060e7d1660719aa92d5e90283cfcc5b4', hash('sha256', $v8Canonical));

        // P0.1 mixed ASCII, Cyrillic, astral U+1F600 before BMP U+E000.
        $p01Mixed = CanonicalJson::encode([
            "\u{E000}" => 'upper_bmp',
            'я' => 'cyr_ya',
            'a' => 'ascii_a',
            "\u{1F600}" => 'emoji',
            'А' => 'cyr_A',
        ]);
        self::assertSame("{\"a\":\"ascii_a\",\"А\":\"cyr_A\",\"я\":\"cyr_ya\",\"\u{1F600}\":\"emoji\",\"\u{E000}\":\"upper_bmp\"}", $p01Mixed);
        self::assertSame('825cc87b17f3aa8f2d2b9aab1e895eab095f92d25ea0198e96f6e67adb05a472', hash('sha256', $p01Mixed));

        // P0.1 RFC 8785 §3.2.3 official vector.
        $p01Rfc = CanonicalJson::encode([
            "\u{20AC}" => 'Euro Sign',
            "\r" => 'Carriage Return',
            "\u{FB33}" => 'Hebrew Letter Dalet With Dagesh',
            '1' => 'One',
            "\u{0080}" => 'Control',
            "\u{00F6}" => 'Latin Small Letter O With Diaeresis',
            "\u{1F600}" => 'Smiley',
        ]);
        self::assertSame(
            "{\"\\r\":\"Carriage Return\",\"1\":\"One\",\"\u{0080}\":\"Control\",\"\u{00F6}\":\"Latin Small Letter O With Diaeresis\",\"\u{20AC}\":\"Euro Sign\",\"\u{1F600}\":\"Smiley\",\"\u{FB33}\":\"Hebrew Letter Dalet With Dagesh\"}",
            $p01Rfc,
        );
        self::assertSame('48c4b7d3dfdefeffa6ccac527789927e99b2b34e1de6fe9615bfcce19fe66e71', hash('sha256', $p01Rfc));

        // P0.1 minimal control character escaping without escaping forward slash.
        $p01Ctrl = CanonicalJson::encode("\x08\x0c\n\r\t\x00\x1f\"\\/");
        self::assertSame('"\b\f\n\r\t\u0000\u001f\"\\\\/"', $p01Ctrl);
        self::assertSame('886382a68475addf7fe3587faef0d8b61d99e13d8c6ed8fc8103c989c236cc4a', hash('sha256', $p01Ctrl));
    }

    public function test_exports_commercial_snapshot_from_decision_batch_with_authoritative_provenance_and_derivation(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '1048576',
                'max_storage_bytes' => '107374182400',
            ],
        );
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new SubjectRef(new Ref('tariffler', 'space', $spaceId), new Ref('org', 'account', 'acc-42'));
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        $activeRevisions = [
            (object) [
                'id' => 'trf_rev_0009',
                'assignment_id' => 'asg-0009',
                'plan_version_id' => 'pv-0009',
                'funding_mode' => 'direct',
            ],
        ];

        $batch = new DecisionBatch(
            policyEpoch: 9,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-0009',
                    assignmentId: 'asg-0009',
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
                'conf:warehouse' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-0009',
                    assignmentId: 'asg-0009',
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
                'addon:ai_autopilot' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-0009',
                    assignmentId: 'asg-0009',
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Limited,
                    limitMinor: '50000000',
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
                'conf:resto' => new CoverageDecision(
                    DecisionOutcome::Deny,
                    DecisionReason::RuleDenied,
                    ruleState: RuleState::Denied,
                    policyEpoch: 9,
                ),
            ],
        );

        // Authoritative derivation: revision_id, funding_mode, and quotas derived directly
        // from DecisionBatch + active bitemporal revisions + authoritative StorageGauge reader / SeatOccupancy / FiniteGrants.
        $snapshot = $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: null,
            fundingMode: null,
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            paidThroughPeriod: '2026-12',
            seatOccupancy: ['occupied' => 3, 'limit' => 15],
            finiteGrants: [
                ['grant_id' => 'grant-01', 'limit_minor' => '30000000', 'used_minor' => '5000000', 'remaining_minor' => '25000000'],
                ['grant_id' => 'grant-02', 'limit_minor' => '20000000', 'used_minor' => '0', 'remaining_minor' => '20000000'],
            ],
            activeRevisions: $activeRevisions,
        );

        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        self::assertSame('trf_rev_0009', $snapshot->payload['assignment_revision_id']);
        self::assertSame('direct', $snapshot->payload['funding_mode']);
        self::assertSame(['addon:ai_autopilot', 'app:accounting', 'conf:trade_warehouse'], $snapshot->payload['active_slots']);
        self::assertSame('107374182400', $snapshot->payload['quotas']['max_storage_bytes']);
        self::assertSame('50000000', $snapshot->payload['quotas']['monthly_ai_credits_minor']);
        self::assertSame(15, $snapshot->payload['quotas']['max_concurrent_seats']);

        // Hybrid funding (direct + self_pay) automatically derives `hybrid_partner_sponsored`.
        $hybridBatch = new DecisionBatch(
            policyEpoch: 10,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    assignmentRevisionId: 'trf_rev_partner',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 10,
                    fundingMode: FundingMode::Direct,
                ),
                'conf:marketplace_sellers' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::SelfPay,
                    assignmentRevisionId: 'trf_rev_selfpay',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 10,
                    fundingMode: FundingMode::SelfPay,
                ),
            ],
        );
        $hybridExporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '0',
                'max_storage_bytes' => '9223372036854775807',
            ],
        );
        $hybridSnapshot = $hybridExporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $hybridBatch,
            assignmentRevisionId: null,
            fundingMode: null,
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['monthly_ai_credits_minor' => '0'],
            activeRevisions: [
                (object) ['id' => 'trf_rev_partner', 'funding_mode' => 'direct'],
                (object) ['id' => 'trf_rev_selfpay', 'funding_mode' => 'self_pay'],
            ],
        );
        self::assertTrue(SignedSnapshotExporter::verify($hybridSnapshot, $publicKey));
        self::assertSame('trf_rev_partner', $hybridSnapshot->payload['assignment_revision_id']);
        self::assertSame('hybrid_partner_sponsored', $hybridSnapshot->payload['funding_mode']);
        self::assertSame('9223372036854775807', $hybridSnapshot->payload['quotas']['max_storage_bytes']);
    }

    public function test_rejects_mismatched_revision_id_funding_mode_and_tampered_quotas_in_batch_export(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '1024',
                'max_storage_bytes' => '107374182400',
            ],
        );
        $exporterWithoutGauge = $this->makeExporter();
        $exporterIncompleteGauge = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '1024',
            ],
        );
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new SubjectRef(new Ref('tariffler', 'space', $spaceId), new Ref('org', 'account', 'acc-42'));
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        $batch = new DecisionBatch(
            policyEpoch: 9,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-0009',
                    assignmentId: 'asg-0009',
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
                'addon:ai_autopilot' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-0009',
                    assignmentId: 'asg-0009',
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Limited,
                    limitMinor: '50000000',
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
            ],
        );

        $activeRevisions = [
            (object) [
                'id' => 'trf_rev_0009',
                'assignment_id' => 'asg-0009',
                'plan_version_id' => 'pv-0009',
                'funding_mode' => 'direct',
            ],
        ];

        $validQuotas = [
            'max_concurrent_seats' => 10,
            'max_storage_bytes' => '107374182400',
            'monthly_ai_credits_minor' => '50000000',
        ];

        // 1. M7: Mismatched assignment_revision_id (slots of rev_0009 paired with rev_FORGED) MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_FORGED',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            activeRevisions: $activeRevisions,
        ), 'Mismatched assignment_revision_id must be rejected.');

        // 2. M7: Stale DecisionBatch revision not present in active bitemporal trf_assignment_revisions MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: null,
            fundingMode: null,
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            activeRevisions: [
                (object) ['id' => 'trf_rev_NEWER', 'assignment_id' => 'asg-0009', 'plan_version_id' => 'pv-0009', 'funding_mode' => 'direct'],
            ],
        ), 'Stale revision absent from active bitemporal revisions must be rejected.');

        // 3. M7: Tampered funding_mode (`self_pay` vs authoritative `direct`) MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'self_pay',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            activeRevisions: $activeRevisions,
        ), 'Tampered funding_mode must be rejected.');

        // 4. M7: Tampered quotas.max_storage_bytes vs StorageGauge MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '999999999999', 'monthly_ai_credits_minor' => '50000000'],
            storageGauge: ['used_bytes' => '1024', 'max_storage_bytes' => '107374182400'],
            activeRevisions: $activeRevisions,
        ), 'Tampered max_storage_bytes vs StorageGauge must be rejected.');

        // 5. M7: Tampered quotas.max_concurrent_seats vs SeatOccupancy MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_concurrent_seats' => 999, 'max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            seatOccupancy: ['occupied' => 3, 'limit' => 10],
            activeRevisions: $activeRevisions,
        ), 'Tampered max_concurrent_seats vs SeatOccupancy must be rejected.');

        // 6. M7: Tampered quotas.monthly_ai_credits_minor vs FiniteGrants sum MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            finiteGrants: [
                ['grant_id' => 'g-1', 'limit_minor' => '10000000', 'remaining_minor' => '9000000'],
            ],
            activeRevisions: $activeRevisions,
        ), 'Tampered monthly_ai_credits_minor vs FiniteGrants sum must be rejected.');

        // 7. M7: Tampered quotas.monthly_ai_credits_minor vs addon:ai_autopilot DecisionBatch limitMinor MUST be rejected.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '99999999'],
            activeRevisions: $activeRevisions,
        ), 'Tampered monthly_ai_credits_minor vs DecisionBatch limitMinor must be rejected.');

        // 8. M7: Allowed CoverageDecision lacking authoritative assignment_revision_id provenance MUST be rejected.
        $unattributedBatch = new DecisionBatch(
            policyEpoch: 9,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    ruleState: RuleState::Enabled,
                    policyEpoch: 9,
                    fundingMode: FundingMode::Direct,
                ),
            ],
        );
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $unattributedBatch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '0'],
        ), 'Allowed decision without assignment_revision_id provenance must be rejected.');

        // 9. M7: Decision with mismatched policy_epoch vs DecisionBatch MUST be rejected.
        $skewedEpochBatch = new DecisionBatch(
            policyEpoch: 9,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    assignmentRevisionId: 'trf_rev_0009',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 8,
                    fundingMode: FundingMode::Direct,
                ),
            ],
        );
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $skewedEpochBatch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '0'],
        ), 'Skewed policy_epoch between DecisionBatch and CoverageDecision must be rejected.');

        // 10. M7 (R2): Exporting without an authoritative StorageGauge reader MUST fail closed even if caller passes quotas/storageGauge.
        $this->assertRejectsInvalidArgument(static fn () => $exporterWithoutGauge->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            storageGauge: ['used_bytes' => '1024', 'max_storage_bytes' => '107374182400'],
            activeRevisions: $activeRevisions,
        ), 'Batch export without authoritative StorageGauge reader must fail closed.');

        // 11. M7 (R2): Authoritative StorageGauge missing max_storage_bytes MUST fail closed even if caller passes quotas.max_storage_bytes.
        $this->assertRejectsInvalidArgument(static fn () => $exporterIncompleteGauge->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            activeRevisions: $activeRevisions,
        ), 'StorageGauge missing max_storage_bytes must fail closed.');

        // 12. M7 (R2): Caller-supplied storageGauge disagreeing with authoritative StorageGauge reader MUST fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            storageGauge: ['used_bytes' => '999999', 'max_storage_bytes' => '107374182400'],
            activeRevisions: $activeRevisions,
        ), 'Caller-supplied storageGauge mismatching authoritative reader must fail closed.');

        // 13. M7 (R2/R3): Direct exportCommercialSnapshot WITHOUT an authoritative StorageGauge reader
        // MUST fail closed even when caller supplies self-consistent quotas and storageGauge.
        $this->assertRejectsInvalidArgument(static fn () => $exporterWithoutGauge->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            storageGauge: ['used_bytes' => '1024', 'max_storage_bytes' => '107374182400'],
        ), 'Direct exportCommercialSnapshot without authoritative StorageGauge reader must fail closed.');

        // 14. M7 (R3): Direct exportCommercialSnapshot WITH authoritative reader rejects caller-supplied
        // storageGauge or quotas disagreeing with the authoritative StorageGauge reading.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            storageGauge: ['used_bytes' => '999999', 'max_storage_bytes' => '107374182400'],
        ), 'Direct exportCommercialSnapshot with mismatched caller storageGauge must fail closed.');

        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '999999999999', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
        ), 'Direct exportCommercialSnapshot with forged max_storage_bytes must fail closed.');

        // 15. M7 (R2): Direct exportCommercialSnapshot with storageGauge missing max_storage_bytes MUST fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            storageGauge: ['used_bytes' => '1024'],
        ), 'Commercial snapshot with StorageGauge lacking max_storage_bytes must fail closed.');

        // 16. R4 #2: Direct exportCommercialSnapshot WITHOUT finiteGrantsReader MUST fail closed even when
        // caller supplies self-consistent monthly_ai_credits_minor and finiteGrants.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            finiteGrants: [
                ['grant_id' => 'forged-ai-grant', 'limit_minor' => '50000000', 'remaining_minor' => '50000000'],
            ],
        ), 'Direct exportCommercialSnapshot without authoritative FiniteGrants reader must fail closed.');

        // 17. R4 #2: Direct exportCommercialSnapshot when finiteGrantsReader returns null MUST fail closed.
        $exporterNullGrants = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '1024',
                'max_storage_bytes' => '107374182400',
            ],
            finiteGrantsReader: static fn (): ?array => null,
        );
        $this->assertRejectsInvalidArgument(static fn () => $exporterNullGrants->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            finiteGrants: [
                ['grant_id' => 'forged-ai-grant', 'limit_minor' => '50000000', 'remaining_minor' => '50000000'],
            ],
        ), 'Direct exportCommercialSnapshot when finiteGrantsReader returns null must fail closed.');

        // 18. R4 #2: exportCommercialFromBatch when finiteGrantsReader returns null MUST also fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporterNullGrants->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: $validQuotas,
            finiteGrants: [
                ['grant_id' => 'forged-ai-grant', 'limit_minor' => '50000000', 'remaining_minor' => '50000000'],
            ],
            activeRevisions: $activeRevisions,
        ), 'Batch export when finiteGrantsReader returns null must fail closed.');

        // 19. R4 #2: Direct exportCommercialSnapshot with mismatched caller finiteGrants or monthly_ai_credits_minor
        // against authoritative finiteGrantsReader MUST fail closed.
        $exporterWithGrants = $this->makeExporter(
            storageGaugeReader: static fn (): array => [
                'used_bytes' => '1024',
                'max_storage_bytes' => '107374182400',
            ],
            finiteGrantsReader: static fn (): array => [
                ['grant_id' => 'auth-ai-grant', 'limit_minor' => '10000000', 'remaining_minor' => '8000000'],
            ],
        );
        $this->assertRejectsInvalidArgument(static fn () => $exporterWithGrants->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
            finiteGrants: [
                ['grant_id' => 'forged-ai-grant', 'limit_minor' => '50000000', 'remaining_minor' => '50000000'],
            ],
        ), 'Direct exportCommercialSnapshot with forged finiteGrants must fail closed.');
        $this->assertRejectsInvalidArgument(static fn () => $exporterWithGrants->exportCommercialSnapshot(
            $spaceId,
            $subject->beneficiary,
            'trf_rev_0009',
            9,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '50000000'],
            'svc-key-1',
            $secretKey,
        ), 'Direct exportCommercialSnapshot with forged monthly_ai_credits_minor must fail closed.');
    }

    public function test_reads_authoritative_storage_gauge_from_catalog_store_standard_schema_without_subject_ref_column(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        // Exact production column layout: trf_pool_balances has NO subject_ref column.
        $pdo->exec('CREATE TABLE trf_meters (space_id TEXT NOT NULL, id TEXT NOT NULL, meter_key TEXT NOT NULL, aggregation TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pools (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_key TEXT NOT NULL, owner_ref TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pool_balances (space_id TEXT NOT NULL, pool_id TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL, granted TEXT, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0")');
        $pdo->exec('CREATE TABLE trf_gauge_samples (space_id TEXT NOT NULL, id TEXT NOT NULL, series_ref TEXT NOT NULL, meter_id TEXT NOT NULL, sample_key TEXT NOT NULL, revision INTEGER NOT NULL, predecessor_id TEXT, input_partition TEXT NOT NULL, source_seq TEXT NOT NULL, observation_seq TEXT NOT NULL, event_at TEXT NOT NULL, state TEXT NOT NULL, byte_level TEXT)');
        $pdo->exec('CREATE TABLE trf_grants (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_id TEXT NOT NULL, granted TEXT NOT NULL, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0", frozen TEXT NOT NULL DEFAULT "0", priority INTEGER NOT NULL DEFAULT 1, starts_at TEXT NOT NULL, expires_at TEXT, voided_at TEXT, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_movements (space_id TEXT NOT NULL, effect_key TEXT NOT NULL, kind TEXT NOT NULL, pool_id TEXT, grant_id TEXT, delta_granted TEXT NOT NULL DEFAULT "0", delta_held TEXT NOT NULL DEFAULT "0", delta_used TEXT NOT NULL DEFAULT "0", delta_expired TEXT NOT NULL DEFAULT "0", delta_frozen TEXT NOT NULL DEFAULT "0", effective_at TEXT NOT NULL)');

        $spaceId = '01940000-0000-7000-8000-000000000001';
        $meterId = '01940000-0000-7000-8000-000000000010';
        $aiMeterId = '01940000-0000-7000-8000-000000000011';
        $poolId = '01940000-0000-7000-8000-000000000020';
        $aiPoolId = '01940000-0000-7000-8000-000000000021';
        $beneficiary = new Ref('org', 'account', 'acc-schema-1');
        $beneficiaryKey = $beneficiary->key();

        $pdo->prepare('INSERT INTO trf_meters (space_id, id, meter_key, aggregation) VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $meterId, 'storage.bytes', 'storage_gauge']);
        $pdo->prepare('INSERT INTO trf_meters (space_id, id, meter_key, aggregation) VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $aiMeterId, 'ai.credits', 'additive']);
        $pdo->prepare('INSERT INTO trf_pools (space_id, id, pool_key, owner_ref, meter_id, mode) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolId, 'pool:storage:acc-1', $beneficiaryKey, $meterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pools (space_id, id, pool_key, owner_ref, meter_id, mode) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, 'pool:ai:acc-1', $beneficiaryKey, $aiMeterId, 'finite_grants']);
        $pdo->prepare('INSERT INTO trf_pool_balances (space_id, pool_id, meter_id, mode, granted, held, used, expired) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolId, $meterId, 'capacity', '214748364800', '0', '1000', '0']);
        $pdo->prepare('INSERT INTO trf_pool_balances (space_id, pool_id, meter_id, mode, granted, held, used, expired) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, $aiMeterId, 'finite_grants', '1000000', '0', '0', '0']);
        $pdo->prepare('INSERT INTO trf_grants (space_id, id, pool_id, granted, held, used, expired, priority, starts_at, expires_at, voided_at, created_at) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant-ai-schema-1', $aiPoolId, '1000000', '0', '200000', '0', 1, '2026-12-01T00:00:00.000000Z', '2027-01-01T00:00:00.000000Z', null, '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_gauge_samples (space_id, id, series_ref, meter_id, sample_key, revision, predecessor_id, input_partition, source_seq, observation_seq, event_at, state, byte_level) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, '01940000-0000-7000-8000-000000000030', $beneficiaryKey, $meterId, 's1', 1, null, 'p0', '1', '1', '2026-12-03T17:00:00.000000Z', 'active', '8589934592']);
        // R4 #5: A future gauge sample AFTER effectiveAt (2026-12-03T18:00:00Z) MUST NOT leak into historical used_bytes!
        $pdo->prepare('INSERT INTO trf_gauge_samples (space_id, id, series_ref, meter_id, sample_key, revision, predecessor_id, input_partition, source_seq, observation_seq, event_at, state, byte_level) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, '01940000-0000-7000-8000-000000000031', $beneficiaryKey, $meterId, 's2', 1, null, 'p0', '2', '2', '2026-12-04T09:00:00.000000Z', 'active', '99999999999']);

        $executedSql = [];
        $connection = new class($pdo, $executedSql) extends PostgresConnection
        {
            /** @param list<string> $log */
            public function __construct(\PDO $pdo, public array &$log)
            {
                parent::__construct($pdo);
            }

            /**
             * @param  array<array-key, mixed>  $bindings
             * @param  array<array-key, mixed>  $fetchUsing
             * @return list<stdClass>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->log[] = (string) $query;

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        $this->app['config']->set('tariffler.connection', 'pgsql_schema_test');
        $this->app['db']->extend('pgsql_schema_test_driver', static fn (): PostgresConnection => $connection);
        $this->app['config']->set('database.connections.pgsql_schema_test', ['driver' => 'pgsql_schema_test_driver']);

        $catalog = new CatalogStore(new CommandJournal);
        $extensions = $this->createStub(Extensions::class);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            $catalog,
            new ResolveCoverage($extensions),
            new HandlerRegistry($extensions),
        );
        // No injected storageGaugeReader — MUST read authoritatively from CatalogStore schema!
        $exporter = new SignedSnapshotExporter($decide, catalog: $catalog);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $snapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_schema_1',
            policyEpoch: 3,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T18:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T18:00:00Z'),
            quotas: ['monthly_ai_credits_minor' => '1000000'],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );

        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        self::assertSame('214748364800', $snapshot->payload['quotas']['max_storage_bytes']);
        self::assertSame('8589934592', $snapshot->payload['quotas']['storage_gauge']['used_bytes']);
        self::assertSame('1000000', $snapshot->payload['quotas']['monthly_ai_credits_minor']);
        self::assertNotEmpty($executedSql);
        foreach ($executedSql as $sql) {
            self::assertStringNotContainsString('subject_ref', $sql);
        }

        // R4 #5: Exporting at an earlier historical timestamp BEFORE any gauge sample MUST NOT leak later gauge samples or live balance.used.
        $earlierSnapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_schema_1',
            policyEpoch: 3,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T16:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T18:00:00Z'),
            quotas: ['monthly_ai_credits_minor' => '1000000'],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($earlierSnapshot, $publicKey));
        self::assertArrayNotHasKey('used_bytes', $earlierSnapshot->payload['quotas']['storage_gauge']);

        // R4 #4: Adding a second storage pool for the same owner MUST fail closed (never pick first by pool_key).
        $secondPoolId = '01940000-0000-7000-8000-000000000022';
        $pdo->prepare('INSERT INTO trf_pools (space_id, id, pool_key, owner_ref, meter_id, mode) VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $secondPoolId, 'pool:storage:aaa-other', $beneficiaryKey, $meterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pool_balances (space_id, pool_id, meter_id, mode, granted, held, used, expired) VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $secondPoolId, $meterId, 'capacity', '999999999999', '0', '0', '0']);

        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_schema_1',
            policyEpoch: 3,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T18:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T18:00:00Z'),
            quotas: ['monthly_ai_credits_minor' => '1000000'],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        ), 'Multiple owner storage pools in CatalogStore must fail closed instead of picking first by pool_key.');
    }

    public function test_finite_grants_filters_by_ai_credits_meter_subtracts_frozen_and_includes_future_voided_grants(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE trf_meters (space_id TEXT NOT NULL, id TEXT NOT NULL, meter_key TEXT NOT NULL, aggregation TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pools (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_key TEXT NOT NULL, owner_ref TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pool_balances (space_id TEXT NOT NULL, pool_id TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL, granted TEXT, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0", frozen TEXT NOT NULL DEFAULT "0")');
        $pdo->exec('CREATE TABLE trf_gauge_samples (space_id TEXT NOT NULL, id TEXT NOT NULL, series_ref TEXT NOT NULL, meter_id TEXT NOT NULL, sample_key TEXT NOT NULL, revision INTEGER NOT NULL, predecessor_id TEXT, input_partition TEXT NOT NULL, source_seq TEXT NOT NULL, observation_seq TEXT NOT NULL, event_at TEXT NOT NULL, state TEXT NOT NULL, byte_level TEXT)');
        $pdo->exec('CREATE TABLE trf_grants (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_id TEXT NOT NULL, granted TEXT NOT NULL, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0", frozen TEXT NOT NULL DEFAULT "0", priority INTEGER NOT NULL DEFAULT 1, starts_at TEXT NOT NULL, expires_at TEXT, voided_at TEXT, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_movements (space_id TEXT NOT NULL, effect_key TEXT NOT NULL, kind TEXT NOT NULL, pool_id TEXT, grant_id TEXT, delta_granted TEXT NOT NULL DEFAULT "0", delta_held TEXT NOT NULL DEFAULT "0", delta_used TEXT NOT NULL DEFAULT "0", delta_expired TEXT NOT NULL DEFAULT "0", delta_frozen TEXT NOT NULL DEFAULT "0", effective_at TEXT NOT NULL)');

        $spaceId = '01940000-0000-7000-8000-000000000001';
        $storageMeterId = '01940000-0000-7000-8000-000000000010';
        $otherMeterId = '01940000-0000-7000-8000-000000000011';
        $aiMeterId = '01940000-0000-7000-8000-000000000012';
        $storagePoolId = '01940000-0000-7000-8000-000000000020';
        $otherPoolId = '01940000-0000-7000-8000-000000000021';
        $aiPoolId = '01940000-0000-7000-8000-000000000022';
        $beneficiary = new Ref('org', 'account', 'acc-r5-1');
        $beneficiaryKey = $beneficiary->key();

        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $storageMeterId, 'storage.bytes', 'storage_gauge']);
        // R5 #1: Unrelated finite_grants meter (e.g. sms_credits) MUST NEVER be signed as monthly_ai_credits_minor.
        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $otherMeterId, 'sms_credits', 'additive']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $storagePoolId, 'pool:storage:r5', $beneficiaryKey, $storageMeterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $otherPoolId, 'pool:sms:r5', $beneficiaryKey, $otherMeterId, 'finite_grants']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $storagePoolId, $storageMeterId, 'capacity', '107374182400', '0', '0', '0', '0']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $otherPoolId, $otherMeterId, 'finite_grants', '999', '0', '0', '0', '0']);
        $pdo->prepare('INSERT INTO trf_grants VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant-sms-1', $otherPoolId, '999', '0', '0', '0', '0', 1, '2026-12-01T00:00:00.000000Z', null, null, '2026-12-01T00:00:00.000000Z']);

        $connection = new class($pdo) extends PostgresConnection
        {
            public function __construct(\PDO $pdo)
            {
                parent::__construct($pdo);
            }
        };

        $this->app['config']->set('tariffler.connection', 'pgsql_r5_test');
        $this->app['db']->extend('pgsql_r5_test_driver', static fn (): PostgresConnection => $connection);
        $this->app['config']->set('database.connections.pgsql_r5_test', ['driver' => 'pgsql_r5_test_driver']);

        $catalog = new CatalogStore(new CommandJournal);
        $extensions = $this->createStub(Extensions::class);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            $catalog,
            new ResolveCoverage($extensions),
            new HandlerRegistry($extensions),
        );
        $exporter = new SignedSnapshotExporter($decide, catalog: $catalog);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        // R5 #1: With only a non-AI finite_grants pool (`sms_credits`), direct export MUST fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r5_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T18:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T18:00:00Z'),
            quotas: ['monthly_ai_credits_minor' => '999'],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        ), 'Unrelated finite_grants meter (sms_credits) must never be selected as monthly_ai_credits_minor.');

        // Now add a real AI credits finite_grants pool (`monthly_ai_credits`) alongside `sms_credits`.
        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $aiMeterId, 'monthly_ai_credits', 'additive']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, 'pool:ai:r5', $beneficiaryKey, $aiMeterId, 'finite_grants']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, $aiMeterId, 'finite_grants', '300', '10', '20', '5', '55']);

        // R5 #2: Grant of 100 with frozen = 40 (and 0 held/used/expired) MUST yield remaining_minor = 60.
        $pdo->prepare('INSERT INTO trf_grants VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant-ai-frozen', $aiPoolId, '100', '0', '0', '0', '40', 1, '2026-12-01T00:00:00.000000Z', null, null, '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant_issue:grant-ai-frozen', 'grant_issue', $aiPoolId, 'grant-ai-frozen', '100', '0', '0', '0', '0', '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'refund_freeze_prepare:frz-1', 'refund_freeze_prepare', $aiPoolId, 'grant-ai-frozen', '0', '0', '0', '0', '40', '2026-12-02T00:00:00.000000Z']);
        // R5 #2 + #3: Grant of 200 with held=10, used=20, expired=5, frozen=15 (remaining = 150) voided on 2026-12-04T00:00:00Z.
        // At 2026-12-03T18:00:00Z (voided_at > effectiveAt), it MUST be included (total limit=300, total remaining=210).
        // At 2026-12-04T00:00:00Z (voided_at <= effectiveAt), it MUST be excluded (total limit=100, total remaining=60).
        $pdo->prepare('INSERT INTO trf_grants VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant-ai-voided-later', $aiPoolId, '200', '10', '20', '5', '15', 2, '2026-12-01T00:00:00.000000Z', '2027-01-01T00:00:00.000000Z', '2026-12-04T00:00:00.000000Z', '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant_issue:grant-ai-voided-later', 'grant_issue', $aiPoolId, 'grant-ai-voided-later', '200', '0', '0', '0', '0', '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'usage:grant-ai-voided-later', 'record', $aiPoolId, 'grant-ai-voided-later', '0', '10', '20', '5', '15', '2026-12-02T00:00:00.000000Z']);

        // Historical export BEFORE voided_at: includes both grants, ignores sms_credits, subtracts frozen.
        $historicalSnapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r5_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T18:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T18:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '300',
                'remaining_ai_credits_minor' => '210',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($historicalSnapshot, $publicKey));
        self::assertSame('300', $historicalSnapshot->payload['quotas']['monthly_ai_credits_minor']);
        self::assertSame('210', $historicalSnapshot->payload['quotas']['remaining_ai_credits_minor']);
        self::assertCount(2, $historicalSnapshot->payload['quotas']['finite_grants']);
        self::assertSame('60', $historicalSnapshot->payload['quotas']['finite_grants'][0]['remaining_minor']);
        self::assertSame('150', $historicalSnapshot->payload['quotas']['finite_grants'][1]['remaining_minor']);

        // Export AT voided_at: voided grant is excluded, leaving only grant-ai-frozen (limit 100, remaining 60).
        $postVoidSnapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r5_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-04T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-04T00:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '60',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($postVoidSnapshot, $publicKey));
        self::assertSame('100', $postVoidSnapshot->payload['quotas']['monthly_ai_credits_minor']);
        self::assertSame('60', $postVoidSnapshot->payload['quotas']['remaining_ai_credits_minor']);
        self::assertCount(1, $postVoidSnapshot->payload['quotas']['finite_grants']);
        self::assertSame('grant-ai-frozen', $postVoidSnapshot->payload['quotas']['finite_grants'][0]['grant_id']);
        self::assertSame('60', $postVoidSnapshot->payload['quotas']['finite_grants'][0]['remaining_minor']);

        // Claiming remaining_ai_credits_minor = 100 (ignoring frozen = 40) MUST fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r5_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-04T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-04T00:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '100',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        ), 'Snapshot claiming remaining_ai_credits_minor without subtracting frozen must fail closed.');
    }

    public function test_historical_finite_grant_snapshot_computes_frozen_and_remaining_from_movements_as_of_effective_at(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE trf_meters (space_id TEXT NOT NULL, id TEXT NOT NULL, meter_key TEXT NOT NULL, aggregation TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pools (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_key TEXT NOT NULL, owner_ref TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pool_balances (space_id TEXT NOT NULL, pool_id TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL, granted TEXT, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0", frozen TEXT NOT NULL DEFAULT "0")');
        $pdo->exec('CREATE TABLE trf_gauge_samples (space_id TEXT NOT NULL, id TEXT NOT NULL, series_ref TEXT NOT NULL, meter_id TEXT NOT NULL, sample_key TEXT NOT NULL, revision INTEGER NOT NULL, predecessor_id TEXT, input_partition TEXT NOT NULL, source_seq TEXT NOT NULL, observation_seq TEXT NOT NULL, event_at TEXT NOT NULL, state TEXT NOT NULL, byte_level TEXT)');
        $pdo->exec('CREATE TABLE trf_grants (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_id TEXT NOT NULL, granted TEXT NOT NULL, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0", frozen TEXT NOT NULL DEFAULT "0", priority INTEGER NOT NULL DEFAULT 1, starts_at TEXT NOT NULL, expires_at TEXT, voided_at TEXT, created_at TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_movements (space_id TEXT NOT NULL, effect_key TEXT NOT NULL, kind TEXT NOT NULL, pool_id TEXT, grant_id TEXT, delta_granted TEXT NOT NULL DEFAULT "0", delta_held TEXT NOT NULL DEFAULT "0", delta_used TEXT NOT NULL DEFAULT "0", delta_expired TEXT NOT NULL DEFAULT "0", delta_frozen TEXT NOT NULL DEFAULT "0", effective_at TEXT NOT NULL)');

        $spaceId = '01940000-0000-7000-8000-000000000001';
        $storageMeterId = '01940000-0000-7000-8000-000000000010';
        $aiMeterId = '01940000-0000-7000-8000-000000000011';
        $storagePoolId = '01940000-0000-7000-8000-000000000020';
        $aiPoolId = '01940000-0000-7000-8000-000000000021';
        $beneficiary = new Ref('org', 'account', 'acc-r6-1');
        $beneficiaryKey = $beneficiary->key();

        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $storageMeterId, 'storage.bytes', 'storage_gauge']);
        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $aiMeterId, 'ai.credits', 'additive']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $storagePoolId, 'pool:storage:r6', $beneficiaryKey, $storageMeterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, 'pool:ai:r6', $beneficiaryKey, $aiMeterId, 'finite_grants']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $storagePoolId, $storageMeterId, 'capacity', '107374182400', '0', '0', '0', '0']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $aiPoolId, $aiMeterId, 'finite_grants', '100', '0', '0', '0', '40']);

        // Single grant issued Dec 1 for 100; on Dec 2, 40 units are frozen (updating trf_grants.frozen = 40
        // and appending a trf_movements row with delta_frozen = 40 at 2026-12-02T00:00:00.000000Z).
        $pdo->prepare('INSERT INTO trf_grants VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant-ai-r6', $aiPoolId, '100', '0', '0', '0', '40', 1, '2026-12-01T00:00:00.000000Z', '2027-01-01T00:00:00.000000Z', null, '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant_issue:grant-ai-r6', 'grant_issue', $aiPoolId, 'grant-ai-r6', '100', '0', '0', '0', '0', '2026-12-01T00:00:00.000000Z']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'refund_freeze_prepare:frz-r6-1', 'refund_freeze_prepare', $aiPoolId, 'grant-ai-r6', '0', '0', '0', '0', '40', '2026-12-02T00:00:00.000000Z']);

        $connection = new class($pdo) extends PostgresConnection
        {
            public function __construct(\PDO $pdo)
            {
                parent::__construct($pdo);
            }
        };

        $this->app['config']->set('tariffler.connection', 'pgsql_r6_test');
        $this->app['db']->extend('pgsql_r6_test_driver', static fn (): PostgresConnection => $connection);
        $this->app['config']->set('database.connections.pgsql_r6_test', ['driver' => 'pgsql_r6_test_driver']);

        $catalog = new CatalogStore(new CommandJournal);
        $extensions = $this->createStub(Extensions::class);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            $catalog,
            new ResolveCoverage($extensions),
            new HandlerRegistry($extensions),
        );
        $exporter = new SignedSnapshotExporter($decide, catalog: $catalog);

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        // 1. Historical export for Dec 1 AFTER the Dec 2 freeze MUST sign remaining_minor = 100 (NOT 60).
        $dec1Snapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-01T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-01T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '100',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($dec1Snapshot, $publicKey));
        self::assertCount(1, $dec1Snapshot->payload['quotas']['finite_grants']);
        self::assertSame('grant-ai-r6', $dec1Snapshot->payload['quotas']['finite_grants'][0]['grant_id']);
        self::assertSame('100', $dec1Snapshot->payload['quotas']['finite_grants'][0]['limit_minor']);
        self::assertSame('100', $dec1Snapshot->payload['quotas']['finite_grants'][0]['remaining_minor']);
        self::assertSame('100', $dec1Snapshot->payload['quotas']['remaining_ai_credits_minor']);

        // Claiming 60 (leaking Dec 2 freeze into Dec 1 snapshot) MUST fail closed.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-01T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-01T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '60',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        ), 'Historical Dec 1 snapshot must not leak Dec 2 freeze into remaining_ai_credits_minor.');

        // 2. Export on/after Dec 2 freeze MUST sign remaining_minor = 60.
        $dec2Snapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-02T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-02T00:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '60',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertTrue(SignedSnapshotExporter::verify($dec2Snapshot, $publicKey));
        self::assertCount(1, $dec2Snapshot->payload['quotas']['finite_grants']);
        self::assertSame('100', $dec2Snapshot->payload['quotas']['finite_grants'][0]['limit_minor']);
        self::assertSame('60', $dec2Snapshot->payload['quotas']['finite_grants'][0]['remaining_minor']);
        self::assertSame('60', $dec2Snapshot->payload['quotas']['remaining_ai_credits_minor']);

        // 3. After freeze release on Dec 3 (live trf_grants.frozen = 0, delta_frozen = -40 on Dec 3):
        //    Dec 2 historical snapshot MUST still report 60, while Dec 3 snapshot reports 100.
        $pdo->prepare('UPDATE trf_grants SET frozen = ? WHERE space_id = ? AND id = ?')
            ->execute(['0', $spaceId, 'grant-ai-r6']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'refund_freeze_release:frz-r6-1', 'refund_freeze_release', $aiPoolId, 'grant-ai-r6', '0', '0', '0', '0', '-40', '2026-12-03T00:00:00.000000Z']);

        $dec2AfterRelease = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-02T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-02T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '60',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertSame('60', $dec2AfterRelease->payload['quotas']['finite_grants'][0]['remaining_minor']);

        $dec3AfterRelease = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-03T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-03T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '100',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertSame('100', $dec3AfterRelease->payload['quotas']['finite_grants'][0]['remaining_minor']);

        // 4. After future void on Dec 4 (trf_grants.expired = 100, voided_at = Dec 4, delta_expired = 100 on Dec 4):
        //    Dec 1 historical snapshot STILL reports 100, Dec 2 STILL reports 60, and Dec 4 excludes the voided grant.
        $pdo->prepare('UPDATE trf_grants SET expired = ?, voided_at = ? WHERE space_id = ? AND id = ?')
            ->execute(['100', '2026-12-04T00:00:00.000000Z', $spaceId, 'grant-ai-r6']);
        $pdo->prepare('INSERT INTO trf_movements VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'grant_void:grant-ai-r6', 'grant_void', $aiPoolId, 'grant-ai-r6', '0', '0', '0', '100', '0', '2026-12-04T00:00:00.000000Z']);

        $dec1AfterVoid = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-01T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-01T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '100',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertSame('100', $dec1AfterVoid->payload['quotas']['finite_grants'][0]['remaining_minor']);

        $dec2AfterVoid = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-02T12:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-02T12:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '100',
                'remaining_ai_credits_minor' => '60',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertSame('60', $dec2AfterVoid->payload['quotas']['finite_grants'][0]['remaining_minor']);

        $dec4AfterVoid = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $beneficiary,
            assignmentRevisionId: 'trf_rev_r6_1',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-04T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-01-04T00:00:00Z'),
            quotas: [
                'monthly_ai_credits_minor' => '0',
                'remaining_ai_credits_minor' => '0',
            ],
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
        );
        self::assertSame([], $dec4AfterVoid->payload['quotas']['finite_grants']);
    }

    public function test_catalog_store_pool_resolution_uses_binding_at_filters_and_rejects_wrong_assignment_or_selector(): void
    {
        $pdo = new \PDO('sqlite::memory:');
        $pdo->setAttribute(\PDO::ATTR_ERRMODE, \PDO::ERRMODE_EXCEPTION);
        $pdo->exec('CREATE TABLE trf_meters (space_id TEXT NOT NULL, id TEXT NOT NULL, meter_key TEXT NOT NULL, aggregation TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pools (space_id TEXT NOT NULL, id TEXT NOT NULL, pool_key TEXT NOT NULL, owner_ref TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL)');
        $pdo->exec('CREATE TABLE trf_pool_balances (space_id TEXT NOT NULL, pool_id TEXT NOT NULL, meter_id TEXT NOT NULL, mode TEXT NOT NULL, granted TEXT, held TEXT NOT NULL DEFAULT "0", used TEXT NOT NULL DEFAULT "0", expired TEXT NOT NULL DEFAULT "0")');
        $pdo->exec('CREATE TABLE trf_pool_bindings (space_id TEXT NOT NULL, id TEXT NOT NULL, binding_key TEXT NOT NULL, assignment_id TEXT NOT NULL, included_basis_ref TEXT NOT NULL, coverage_selector TEXT NOT NULL, scope_ref TEXT NOT NULL, meter_id TEXT NOT NULL, pool_id TEXT NOT NULL, valid_from TEXT NOT NULL, valid_to TEXT, known_from INTEGER NOT NULL, known_to INTEGER)');
        $pdo->exec('CREATE TABLE trf_gauge_samples (space_id TEXT NOT NULL, id TEXT NOT NULL, series_ref TEXT NOT NULL, meter_id TEXT NOT NULL, sample_key TEXT NOT NULL, revision INTEGER NOT NULL, predecessor_id TEXT, input_partition TEXT NOT NULL, source_seq TEXT NOT NULL, observation_seq TEXT NOT NULL, event_at TEXT NOT NULL, state TEXT NOT NULL, byte_level TEXT)');

        $spaceId = '01940000-0000-7000-8000-000000000001';
        $meterId = '01940000-0000-7000-8000-000000000010';
        $poolWrongKey = '01940000-0000-7000-8000-000000000020';
        $poolRight = '01940000-0000-7000-8000-000000000021';
        $beneficiary = new Ref('org', 'account', 'acc-bind-1');
        $beneficiaryKey = $beneficiary->key();
        $basisA = new Ref('billing', 'subscription', 'sub-A');
        $basisB = new Ref('billing', 'subscription', 'sub-B');

        $pdo->prepare('INSERT INTO trf_meters VALUES (?, ?, ?, ?)')
            ->execute([$spaceId, $meterId, 'storage.bytes', 'storage_gauge']);
        // poolWrongKey sorts alphabetically BEFORE poolRight by pool_key and binding_key!
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolWrongKey, 'pool:aaa-wrong', $beneficiaryKey, $meterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pools VALUES (?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolRight, 'pool:zzz-right', $beneficiaryKey, $meterId, 'capacity']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolWrongKey, $meterId, 'capacity', '999999999999', '0', '0', '0']);
        $pdo->prepare('INSERT INTO trf_pool_balances VALUES (?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, $poolRight, $meterId, 'capacity', '53687091200', '0', '0', '0']);

        // Wrong pool is bound to different assignment / different basis / different selector.
        $pdo->prepare('INSERT INTO trf_pool_bindings VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'b-1', 'bind:aaa-other-asg', 'asg-OTHER', $basisA->key(), 'app:accounting', $beneficiaryKey, $meterId, $poolWrongKey, '2026-01-01T00:00:00.000000Z', null, 1, null]);
        $pdo->prepare('INSERT INTO trf_pool_bindings VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'b-2', 'bind:aab-other-basis', 'asg-TARGET', $basisB->key(), 'app:accounting', $beneficiaryKey, $meterId, $poolWrongKey, '2026-01-01T00:00:00.000000Z', null, 1, null]);
        $pdo->prepare('INSERT INTO trf_pool_bindings VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'b-3', 'bind:aac-other-sel', 'asg-TARGET', $basisA->key(), 'conf:resto', $beneficiaryKey, $meterId, $poolWrongKey, '2026-01-01T00:00:00.000000Z', null, 1, null]);
        // Right pool is bound to exact (asg-TARGET, basisA, app:accounting, beneficiary).
        $pdo->prepare('INSERT INTO trf_pool_bindings VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'b-4', 'bind:zzz-exact', 'asg-TARGET', $basisA->key(), 'app:accounting', $beneficiaryKey, $meterId, $poolRight, '2026-01-01T00:00:00.000000Z', null, 1, null]);

        $pdo->prepare('INSERT INTO trf_gauge_samples VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'g-1', $beneficiaryKey, $meterId, 's1', 1, null, 'p0', '1', '1', '2026-12-03T17:00:00.000000Z', 'active', '1048576']);
        $pdo->prepare('INSERT INTO trf_gauge_samples VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)')
            ->execute([$spaceId, 'g-2', $beneficiaryKey, $meterId, 's2', 1, null, 'p0', '2', '2', '2026-12-05T12:00:00.000000Z', 'active', '88888888']);

        $executedSql = [];
        $connection = new class($pdo, $executedSql) extends PostgresConnection
        {
            /** @param list<string> $log */
            public function __construct(\PDO $pdo, public array &$log)
            {
                parent::__construct($pdo);
            }

            /**
             * @param  array<array-key, mixed>  $bindings
             * @param  array<array-key, mixed>  $fetchUsing
             * @return list<stdClass>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                $this->log[] = (string) $query;
                // Translate PostgreSQL tstzrange/int8range containment predicate for in-memory SQLite verification.
                $translated = str_replace(
                    'pb.valid @> ?::timestamptz AND pb.known @> ?::bigint',
                    '(pb.valid_from <= ? AND (pb.valid_to IS NULL OR pb.valid_to > ?)) AND (pb.known_from <= ? AND (pb.known_to IS NULL OR pb.known_to > ?))',
                    (string) $query,
                );
                if ($translated !== (string) $query) {
                    $expanded = [];
                    $idx = 0;
                    $pos = strpos((string) $query, 'pb.valid @> ?::timestamptz AND pb.known @> ?::bigint');
                    $beforeCount = substr_count(substr((string) $query, 0, (int) $pos), '?');
                    foreach (array_values($bindings) as $bVal) {
                        $expanded[] = $bVal;
                        if ($idx === $beforeCount || $idx === $beforeCount + 1) {
                            $expanded[] = $bVal;
                        }
                        $idx++;
                    }

                    return parent::select($translated, $expanded, $useReadPdo, $fetchUsing);
                }

                return parent::select($query, $bindings, $useReadPdo, $fetchUsing);
            }
        };

        $this->app['config']->set('tariffler.connection', 'pgsql_binding_test');
        $this->app['db']->extend('pgsql_binding_test_driver', static fn (): PostgresConnection => $connection);
        $this->app['config']->set('database.connections.pgsql_binding_test', ['driver' => 'pgsql_binding_test_driver']);

        $catalog = new CatalogStore(new CommandJournal);
        $extensions = $this->createStub(Extensions::class);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            $catalog,
            new ResolveCoverage($extensions),
            new HandlerRegistry($extensions),
        );
        $exporter = new SignedSnapshotExporter(
            $decide,
            catalog: $catalog,
            finiteGrantsReader: static fn (): array => [],
        );

        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $subjectRef = new SubjectRef(new Ref('tariffler', 'space', $spaceId), $beneficiary);
        $effectiveAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        $batch = new DecisionBatch(
            policyEpoch: 5,
            effectiveAt: $effectiveAt,
            knownAt: $effectiveAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-1',
                    assignmentId: 'asg-TARGET',
                    assignmentRevisionId: 'rev-target-1',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 5,
                    fundingMode: FundingMode::Direct,
                    coverageSelector: 'app:accounting',
                    scopeRef: $beneficiary,
                    includedFunding: $basisA,
                ),
            ],
        );

        $snapshot = $exporter->exportCommercialFromBatch(
            subject: $subjectRef,
            batch: $batch,
            assignmentRevisionId: 'rev-target-1',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['monthly_ai_credits_minor' => '0'],
            activeRevisions: [
                (object) ['id' => 'rev-target-1', 'assignment_id' => 'asg-TARGET', 'plan_version_id' => 'pv-1', 'funding_mode' => 'direct', 'included_basis_ref' => $basisA->key(), 'slot' => 'app:accounting'],
            ],
        );

        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        // MUST pick poolRight (53687091200) via exact bindingAt() match, NOT poolWrongKey (999999999999)!
        self::assertSame('53687091200', $snapshot->payload['quotas']['max_storage_bytes']);
        // MUST pick g-1 (1048576 at 17:00 <= 18:00), NOT g-2 (88888888 on Dec 5 > Dec 3)!
        self::assertSame('1048576', $snapshot->payload['quotas']['storage_gauge']['used_bytes']);

        // Querying for an assignment/selector that has NO matching binding MUST fail closed
        // instead of falling back to another pool of the same owner.
        $unmatchedBatch = new DecisionBatch(
            policyEpoch: 5,
            effectiveAt: $effectiveAt,
            knownAt: $effectiveAt,
            decisions: [
                'app:accounting' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    planVersionId: 'pv-1',
                    assignmentId: 'asg-UNBOUND',
                    assignmentRevisionId: 'rev-unbound-1',
                    ruleState: RuleState::Enabled,
                    policyEpoch: 5,
                    fundingMode: FundingMode::Direct,
                    coverageSelector: 'app:accounting',
                    scopeRef: $beneficiary,
                    includedFunding: $basisA,
                ),
            ],
        );

        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialFromBatch(
            subject: $subjectRef,
            batch: $unmatchedBatch,
            assignmentRevisionId: 'rev-unbound-1',
            fundingMode: 'direct',
            serviceKeyId: 'svc-key-1',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['monthly_ai_credits_minor' => '0'],
            activeRevisions: [
                (object) ['id' => 'rev-unbound-1', 'assignment_id' => 'asg-UNBOUND', 'plan_version_id' => 'pv-1', 'funding_mode' => 'direct', 'included_basis_ref' => $basisA->key(), 'slot' => 'app:accounting'],
            ],
        ), 'Unmatched assignment/basis/selector binding must fail closed instead of returning another owner pool.');
    }

    public function test_enforces_required_commercial_quotas_and_strict_64bit_bounds(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);
        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => ['used_bytes' => '0', 'max_storage_bytes' => '107374182400'],
            finiteGrantsReader: static fn (): array => [],
        );
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new Ref('org', 'account', 'acc-1');
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        $invalidQuotaCases = [
            'empty quotas' => [],
            'missing monthly_ai_credits_minor' => ['max_storage_bytes' => '107374182400'],
            'mismatched max_storage_bytes' => ['max_storage_bytes' => '2048', 'monthly_ai_credits_minor' => '0'],
            'negative max_storage_bytes' => ['max_storage_bytes' => '-1', 'monthly_ai_credits_minor' => '0'],
            'negative monthly_ai_credits_minor' => ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '-5'],
            'leading zero malformed string' => ['max_storage_bytes' => '01024', 'monthly_ai_credits_minor' => '0'],
            'exceeds signed int64 max (2^63)' => ['max_storage_bytes' => '9223372036854775808', 'monthly_ai_credits_minor' => '0'],
            'exceeds unsigned uint64 max (2^64)' => ['max_storage_bytes' => '18446744073709551616', 'monthly_ai_credits_minor' => '0'],
            'numeric(38,0) far beyond 64-bit' => ['max_storage_bytes' => '99999999999999999999999999', 'monthly_ai_credits_minor' => '0'],
            'ai credits exceeds signed int64 max' => ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '18446744073709551616'],
        ];

        // Missing max_storage_bytes in both quotas and authoritative StorageGauge fails closed.
        $exporterWithoutMaxStorage = $this->makeExporter(static fn (): array => ['used_bytes' => '0']);
        $this->assertRejectsInvalidArgument(static fn () => $exporterWithoutMaxStorage->exportCommercialSnapshot(
            $spaceId,
            $subject,
            'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
            1,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['monthly_ai_credits_minor' => '0'],
            'svc-key-1',
            $secretKey,
        ), 'Expected commercial snapshot rejection when authoritative StorageGauge lacks max_storage_bytes.');

        foreach ($invalidQuotaCases as $label => $badQuotas) {
            $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
                $spaceId,
                $subject,
                'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                $badQuotas,
                'svc-key-1',
                $secretKey,
            ), "Expected commercial snapshot rejection for [$label].");
        }

        // Verify fail-closed: hand-signed Plane C JSON with empty quotas or >64-bit quota returns false from verify().
        $forgedEmptyQuotasPayload = [
            'schema' => SignedSnapshotExporter::ENVELOPE_SCHEMA,
            'space_id' => $spaceId,
            'subject' => (object) ['namespace' => 'org', 'type' => 'account', 'external_id' => 'acc-1'],
            'assignment_revision_id' => 'trf_rev_1',
            'policy_epoch' => 1,
            'funding_mode' => 'direct',
            'active_slots' => ['app:accounting'],
            'issued_at' => '2026-12-03T18:00:00.000000Z',
            'expires_at' => '2027-01-03T18:00:00.000000Z',
            'features' => (object) [],
            'quotas' => (object) [],
            'policy_content_sha256' => hash('sha256', CanonicalJson::encode([
                'space_id' => $spaceId,
                'subject' => (object) ['namespace' => 'org', 'type' => 'account', 'external_id' => 'acc-1'],
                'policy_epoch' => 1,
                'features' => (object) [],
                'quotas' => (object) [],
                'assignment_revision_id' => 'trf_rev_1',
                'funding_mode' => 'direct',
                'active_slots' => ['app:accounting'],
            ])),
        ];
        $forgedJson = CanonicalJson::encode($forgedEmptyQuotasPayload);
        $forgedSig = base64_encode(sodium_crypto_sign_detached($forgedJson, $secretKey));
        self::assertFalse(SignedSnapshotExporter::verify($forgedJson, $publicKey, $forgedSig));

        $forgedOverflowQuotas = (object) [
            'max_storage_bytes' => '18446744073709551616',
            'monthly_ai_credits_minor' => '0',
        ];
        $forgedOverflowPayload = $forgedEmptyQuotasPayload;
        $forgedOverflowPayload['quotas'] = $forgedOverflowQuotas;
        $forgedOverflowPayload['policy_content_sha256'] = hash('sha256', CanonicalJson::encode([
            'space_id' => $spaceId,
            'subject' => (object) ['namespace' => 'org', 'type' => 'account', 'external_id' => 'acc-1'],
            'policy_epoch' => 1,
            'features' => (object) [],
            'quotas' => $forgedOverflowQuotas,
            'assignment_revision_id' => 'trf_rev_1',
            'funding_mode' => 'direct',
            'active_slots' => ['app:accounting'],
        ]));
        $forgedOverflowJson = CanonicalJson::encode($forgedOverflowPayload);
        $forgedOverflowSig = base64_encode(sodium_crypto_sign_detached($forgedOverflowJson, $secretKey));
        self::assertFalse(SignedSnapshotExporter::verify($forgedOverflowJson, $publicKey, $forgedOverflowSig));

        // Ensure container auto-wires SignedSnapshotExporter with DecideAccess + CatalogStore.
        self::assertInstanceOf(SignedSnapshotExporter::class, $this->app->make(SignedSnapshotExporter::class));
    }

    public function test_rejects_floats_and_forbidden_multi_plane_envelope_fields(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => ['used_bytes' => '0', 'max_storage_bytes' => '107374182400'],
            finiteGrantsReader: static fn (): array => [],
        );
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        // Reject float inside quotas.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            '01940000-0000-7000-8000-000000000001',
            new Ref('org', 'account', 'acc-1'),
            'rev-1',
            1,
            'self_pay',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => 107374182400.5, 'monthly_ai_credits_minor' => '0'],
            'svc-key-1',
            $secretKey,
        ), 'Expected float quota to be rejected.');

        // Reject Plane A / Plane B envelope keys inside metadata.
        $this->assertRejectsInvalidArgument(static fn () => $exporter->exportCommercialSnapshot(
            '01940000-0000-7000-8000-000000000001',
            new Ref('org', 'account', 'acc-1'),
            'rev-1',
            1,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '0'],
            'svc-key-1',
            $secretKey,
            metadata: ['planeAInstance' => ['instanceId' => 'forbidden']],
        ), 'Expected Plane A envelope key to be rejected.');

        // Reject invalid YYYY-MM period format.
        $this->expectException(InvalidArgumentException::class);
        $exporter->exportCommercialSnapshot(
            '01940000-0000-7000-8000-000000000001',
            new Ref('org', 'account', 'acc-1'),
            'rev-1',
            1,
            'direct',
            ['app:accounting'],
            $issuedAt,
            $expiresAt,
            ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '0'],
            'svc-key-1',
            $secretKey,
            paidThroughPeriod: '2027-13',
        );
    }

    private function assertRejectsInvalidArgument(callable $fn, string $message): void
    {
        try {
            $fn();
            self::fail($message);
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @param  list<stdClass>  $termRows
     */
    private function fakeTermRowConnection(array $termRows): PostgresConnection
    {
        return new class($termRows) extends PostgresConnection
        {
            /** @param list<stdClass> $rows */
            public function __construct(private readonly array $rows)
            {
                parent::__construct(static fn (): never => throw new RuntimeException('Live PDO is not used in unit compilation test.'));
            }

            /**
             * @param  array<array-key, mixed>  $bindings
             * @param  array<array-key, mixed>  $fetchUsing
             * @return list<stdClass>
             */
            public function select($query, $bindings = [], $useReadPdo = true, array $fetchUsing = []): array
            {
                return $this->rows;
            }
        };
    }

    /**
     * @param  (Closure(SubjectRef, DecisionBatch, ?string): array<string, mixed>)|null  $storageGaugeReader
     * @param  (Closure(SubjectRef, DecisionBatch, ?string): ?list<array<string, mixed>>)|null  $finiteGrantsReader
     */
    private function makeExporter(?Closure $storageGaugeReader = null, ?Closure $finiteGrantsReader = null): SignedSnapshotExporter
    {
        $extensions = $this->createStub(Extensions::class);
        $handlers = new HandlerRegistry($extensions);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            new CatalogStore(new CommandJournal),
            new ResolveCoverage($extensions),
            $handlers,
        );

        return new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: $storageGaugeReader,
            finiteGrantsReader: $finiteGrantsReader,
        );
    }

    public function test_slot_paid_through_allows_expired_inactive_slot_but_rejects_expired_active_slot_and_profile_check(): void
    {
        SignedSnapshotExporter::assertProfileCompatible(SnapshotProfile::TarifflerPhpExtendedV1);
        $this->addToAssertionCount(1);

        try {
            SignedSnapshotExporter::assertProfileCompatible(SnapshotProfile::ParitoneClosedV1);
            self::fail('Expected InvalidArgumentException for ParitoneClosedV1.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        $exporter = $this->makeExporter(
            storageGaugeReader: static fn (): array => ['used_bytes' => '0', 'max_storage_bytes' => '1024'],
            finiteGrantsReader: static fn (): array => [],
        );
        $secretKey = sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(str_repeat("\x42", SODIUM_CRYPTO_SIGN_SEEDBYTES)));
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00.000000Z');
        $expiresAt = new DateTimeImmutable('2027-12-03T23:59:59.000000Z');
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new Ref('org', 'account', '01JEC9Q7K1M4N8P2R6S9T3V5WX');

        $quotas = ['monthly_ai_credits_minor' => '0', 'max_storage_bytes' => '1024'];
        $storageGauge = ['used_bytes' => '0', 'max_storage_bytes' => '1024'];

        // Inactive slot (conf:payroll_zup) expired prior to issuance period (2026-12) is allowed.
        $snapshot = $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $subject,
            assignmentRevisionId: 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            quotas: $quotas,
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            slotPaidThrough: [
                'app:accounting' => '2026-12',
                'conf:payroll_zup' => '2026-06',
            ],
            storageGauge: $storageGauge,
        );
        self::assertSame([
            'app:accounting' => '2026-12',
            'conf:payroll_zup' => '2026-06',
        ], $snapshot->payload['slot_paid_through']);

        // Active slot (app:accounting) expired prior to issuance period (2026-12) is rejected.
        $this->expectException(InvalidArgumentException::class);
        $exporter->exportCommercialSnapshot(
            spaceId: $spaceId,
            subject: $subject,
            assignmentRevisionId: 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
            policyEpoch: 1,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: $issuedAt,
            expiresAt: $expiresAt,
            quotas: $quotas,
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            slotPaidThrough: [
                'app:accounting' => '2026-11',
            ],
            storageGauge: $storageGauge,
        );
    }
}
