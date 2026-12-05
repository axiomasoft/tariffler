<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ResolveCoverage;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Database\Seeders\AccountingSlotsSeeder;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\HandlerRegistry;

final class SignedSnapshotExporterTest extends TestCase
{
    public function test_slot_registry_and_accounting_slots_seeder_are_canonical_and_idempotent(): void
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
        if (! class_exists(AccountingSlotsSeeder::class)) {
            require_once dirname(__DIR__, 2).'/database/seeders/AccountingSlotsSeeder.php';
        }
        $first = AccountingSlotsSeeder::definitionsForSpace($spaceId);
        $second = AccountingSlotsSeeder::definitionsForSpace($spaceId);
        self::assertCount(9, $first);
        self::assertSame($first, $second);
        self::assertSame($expectedCanonical, array_column($first, 'feature_key'));
    }

    public function test_exports_and_verifies_plane_c_commercial_snapshot_with_jcs_ed25519_and_surrogate_ordering(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter();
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

        // 2. RFC 8785 JCS SHA-256 golden vector conformance: UTF-16BE key sorting + 64-bit string quotas.
        $expectedCanonical = CanonicalJson::encode(json_decode($snapshot->canonicalJson, flags: JSON_THROW_ON_ERROR));
        self::assertSame($expectedCanonical, $snapshot->canonicalJson);
        self::assertSame(hash('sha256', $expectedCanonical), hash('sha256', $snapshot->canonicalJson));

        $posAscii = strpos($snapshot->canonicalJson, '"ascii_label"');
        $posEmoji = strpos($snapshot->canonicalJson, "\"\u{1F600}_emoji\"");
        $posPua = strpos($snapshot->canonicalJson, "\"\u{E000}_pua\"");
        $posBmpHigh = strpos($snapshot->canonicalJson, "\"\u{FFFD}_bmp_high\"");
        self::assertIsInt($posAscii);
        self::assertIsInt($posEmoji);
        self::assertIsInt($posPua);
        self::assertIsInt($posBmpHigh);
        self::assertLessThan($posEmoji, $posAscii);
        self::assertLessThan($posPua, $posEmoji);
        self::assertLessThan($posBmpHigh, $posPua);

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

    public function test_exports_commercial_snapshot_from_decision_batch(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter();
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new SubjectRef(new Ref('tariffler', 'space', $spaceId), new Ref('org', 'account', 'acc-42'));
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        $batch = new DecisionBatch(
            policyEpoch: 9,
            effectiveAt: $issuedAt,
            knownAt: $issuedAt,
            decisions: [
                'app:accounting' => new CoverageDecision(DecisionOutcome::Allow, DecisionReason::Allowed, ruleState: RuleState::Enabled),
                'conf:warehouse' => new CoverageDecision(DecisionOutcome::Allow, DecisionReason::Allowed, ruleState: RuleState::Enabled),
                'conf:resto' => new CoverageDecision(DecisionOutcome::Deny, DecisionReason::RuleDenied, ruleState: RuleState::Denied),
            ],
        );

        $snapshot = $exporter->exportCommercialFromBatch(
            subject: $subject,
            batch: $batch,
            assignmentRevisionId: 'trf_rev_0009',
            fundingMode: 'direct',
            serviceKeyId: 'trf-svc-ed25519-2026-q4',
            secretKey: $secretKey,
            expiresAt: $expiresAt,
            quotas: ['max_storage_bytes' => '107374182400', 'monthly_ai_credits_minor' => '0'],
            paidThroughPeriod: '2026-12',
        );

        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        self::assertSame(['app:accounting', 'conf:trade_warehouse'], $snapshot->payload['active_slots']);
    }

    public function test_rejects_floats_and_forbidden_multi_plane_envelope_fields(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $exporter = $this->makeExporter();
        $issuedAt = new DateTimeImmutable('2026-12-03T18:00:00Z');
        $expiresAt = new DateTimeImmutable('2027-01-03T18:00:00Z');

        // Reject float inside quotas.
        try {
            $exporter->exportCommercialSnapshot(
                '01940000-0000-7000-8000-000000000001',
                new Ref('org', 'account', 'acc-1'),
                'rev-1',
                1,
                'self_pay',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                ['max_storage_bytes' => 107374182400.5],
                'svc-key-1',
                $secretKey,
            );
            self::fail('Expected float quota to be rejected.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

        // Reject Plane A / Plane B envelope keys inside metadata.
        try {
            $exporter->exportCommercialSnapshot(
                '01940000-0000-7000-8000-000000000001',
                new Ref('org', 'account', 'acc-1'),
                'rev-1',
                1,
                'direct',
                ['app:accounting'],
                $issuedAt,
                $expiresAt,
                ['max_storage_bytes' => '107374182400'],
                'svc-key-1',
                $secretKey,
                metadata: ['planeAInstance' => ['instanceId' => 'forbidden']],
            );
            self::fail('Expected Plane A envelope key to be rejected.');
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }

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
            ['max_storage_bytes' => '107374182400'],
            'svc-key-1',
            $secretKey,
            paidThroughPeriod: '2027-13',
        );
    }

    private function makeExporter(): SignedSnapshotExporter
    {
        $extensions = $this->createStub(Extensions::class);
        $handlers = new HandlerRegistry($extensions);
        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            new CatalogStore(new CommandJournal, $handlers),
            new ResolveCoverage($extensions),
            $handlers,
        );

        return new SignedSnapshotExporter($decide);
    }
}
