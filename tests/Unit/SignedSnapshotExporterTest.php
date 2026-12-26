<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ResolveCoverage;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\FeatureEvaluation;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\HandlerRegistry;

final class SignedSnapshotExporterTest extends TestCase
{
    public function test_exports_jcs_ed25519_snapshot_with_null_unlimited_and_merkle_proofs(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter();
        $spaceId = '01940000-0000-7000-8000-000000000001';
        $subject = new SubjectRef(new Ref('tariffler', 'space', $spaceId), new Ref('acme', 'workspace', 'ws-1'));
        $issuedAt = new DateTimeImmutable('2026-11-30T00:00:00Z');
        $expiresAt = new DateTimeImmutable('2026-11-30T00:05:00Z');

        $batch = new DecisionBatch(
            7,
            $issuedAt,
            $issuedAt,
            [
                'api.unlimited' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    ruleState: RuleState::Unlimited,
                    limitMinor: null,
                    policyEpoch: 7,
                    attributes: ['tier' => 'enterprise'],
                ),
                'seats.cap' => new CoverageDecision(
                    DecisionOutcome::Allow,
                    DecisionReason::Allowed,
                    ruleState: RuleState::Limited,
                    limitMinor: '250',
                    policyEpoch: 7,
                    attributes: ['seat_type' => 'editor'],
                ),
            ],
        );

        $snapshot = $exporter->exportFromBatch(
            $subject,
            $batch,
            7,
            'trf-ed25519-2026-01',
            $secretKey,
            $expiresAt,
            ['storage.bytes' => ['limit_minor' => null, 'used_minor' => '1024', 'remaining_minor' => null]],
            $issuedAt,
        );

        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        self::assertNull($snapshot->payload['features']['api.unlimited']['limit_minor']);
        self::assertSame('250', $snapshot->payload['features']['seats.cap']['limit_minor']);
        self::assertNull($snapshot->payload['quotas']['storage.bytes']['limit_minor']);

        // Scalar/JSON array roundtrip compatible with Laravel 13 cache.serializable_classes = false.
        $roundtrip = SignedSnapshot::fromArray(json_decode(json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR), true, flags: JSON_THROW_ON_ERROR));
        self::assertTrue(SignedSnapshotExporter::verify($roundtrip, $publicKey));
        $batchArray = $batch->toArray();
        self::assertNull($batchArray['decisions']['api.unlimited']['limit_minor']);
        self::assertSame(['tier' => 'enterprise'], $batchArray['decisions']['api.unlimited']['attributes']);

        // Merkle leaf proof verification (positive + 1-byte tampered leaf fails).
        $seatProof = $snapshot->merkleProofs['features.seats.cap'];
        self::assertTrue(SignedSnapshotExporter::verifyMerkleProof(
            $snapshot->merkleRoot,
            'features.seats.cap',
            $snapshot->payload['features']['seats.cap'],
            $seatProof,
        ));
        self::assertFalse(SignedSnapshotExporter::verifyMerkleProof(
            $snapshot->merkleRoot,
            'features.seats.cap',
            ['limit_minor' => '251'] + $snapshot->payload['features']['seats.cap'],
            $seatProof,
        ));

        // Same-epoch renewal produces identical policy_content_sha256 with newer issued_at.
        $renewed = $exporter->exportFromBatch(
            $subject,
            $batch,
            7,
            'trf-ed25519-2026-01',
            $secretKey,
            $expiresAt->modify('+5 minutes'),
            ['storage.bytes' => ['limit_minor' => null, 'used_minor' => '1024', 'remaining_minor' => null]],
            $issuedAt->modify('+2 minutes'),
        );
        self::assertSame($snapshot->policyContentSha256, $renewed->policyContentSha256);
        self::assertTrue(SignedSnapshotExporter::verify($renewed, $publicKey));
    }

    public function test_tampered_jcs_payload_or_policy_epoch_fails_closed(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter();
        $snapshot = $exporter->exportPayload(
            '01940000-0000-7000-8000-000000000001',
            new Ref('acme', 'workspace', 'ws-1'),
            11,
            new DateTimeImmutable('2026-11-30T00:00:00Z'),
            new DateTimeImmutable('2026-11-30T00:05:00Z'),
            ['crm.deals' => ['outcome' => 'allow', 'reason' => 'allowed', 'rule_state' => 'limited', 'limit_minor' => '100', 'attributes' => []]],
            [],
            'kid-1',
            $secretKey,
        );

        // Mutate 1 byte in canonical JCS payload ("100" -> "101").
        $tamperedBytes = str_replace('"100"', '"101"', $snapshot->canonicalJson);
        self::assertNotSame($snapshot->canonicalJson, $tamperedBytes);
        self::assertFalse(SignedSnapshotExporter::verify($tamperedBytes, $publicKey, $snapshot->signature, $snapshot->merkleRoot));

        // Mutate policy_epoch (11 -> 12).
        $tamperedEpoch = str_replace('"policy_epoch":11', '"policy_epoch":12', $snapshot->canonicalJson);
        self::assertNotSame($snapshot->canonicalJson, $tamperedEpoch);
        self::assertFalse(SignedSnapshotExporter::verify($tamperedEpoch, $publicKey, $snapshot->signature, $snapshot->merkleRoot));

        // Mutate 1 byte in signature.
        $rawSig = base64_decode($snapshot->signature, true);
        self::assertIsString($rawSig);
        $flippedSig = $rawSig;
        $flippedSig[0] = chr(ord($flippedSig[0]) ^ 0x01);
        self::assertFalse(SignedSnapshotExporter::verify($snapshot->canonicalJson, $publicKey, base64_encode($flippedSig), $snapshot->merkleRoot));

        // Tampering with exposed SignedSnapshot fields (payload, policy_content_sha256, merkle_root, merkle_proofs) must fail closed.
        $payloadTampered = $snapshot->toArray();
        $payloadTampered['payload']['features']['crm.deals']['limit_minor'] = '999999';
        self::assertFalse(SignedSnapshotExporter::verify(SignedSnapshot::fromArray($payloadTampered), $publicKey));

        $digestTampered = $snapshot->toArray();
        $digestTampered['policy_content_sha256'] = str_repeat('0', 64);
        self::assertFalse(SignedSnapshotExporter::verify(SignedSnapshot::fromArray($digestTampered), $publicKey));

        $proofTampered = $snapshot->toArray();
        $proofTampered['merkle_proofs']['features.crm.deals']['leaf_hash'] = str_repeat('a', 64);
        self::assertFalse(SignedSnapshotExporter::verify(SignedSnapshot::fromArray($proofTampered), $publicKey));
    }

    public function test_public_payload_preserves_json_types_and_large_numbers_for_verification(): void
    {
        $keypair = sodium_crypto_sign_keypair();
        $secretKey = sodium_crypto_sign_secretkey($keypair);
        $publicKey = sodium_crypto_sign_publickey($keypair);

        $exporter = $this->makeExporter();
        /** @var array<string, array<string, mixed>> $features */
        $features = [
            'empty.obj' => [
                'outcome' => 'allow',
                'reason' => 'allowed',
                'rule_state' => 'enabled',
                'limit_minor' => null,
                'attributes' => (object) [
                    'nested_obj' => (object) [],
                    'nested_list' => [],
                    'numeric_key_obj' => (object) ['0' => 'zero'],
                    'large_number' => 1e20,
                    'large_string' => '100000000000000000000',
                ],
            ],
            '42' => [
                'outcome' => 'allow',
                'reason' => 'allowed',
                'rule_state' => 'unlimited',
                'limit_minor' => null,
                'attributes' => (object) [],
            ],
        ];
        $snapshot = $exporter->exportPayload(
            '01940000-0000-7000-8000-000000000001',
            new Ref('acme', 'workspace', 'ws-1'),
            3,
            new DateTimeImmutable('2026-11-30T00:00:00Z'),
            new DateTimeImmutable('2026-11-30T00:05:00Z'),
            $features,
            [],
            'kid-obj',
            $secretKey,
        );

        self::assertStringContainsString('"nested_obj":{}', $snapshot->canonicalJson);
        self::assertStringContainsString('"nested_list":[]', $snapshot->canonicalJson);
        self::assertStringContainsString('"42":{"attributes":{}', $snapshot->canonicalJson);
        self::assertStringContainsString('"large_number":100000000000000000000', $snapshot->canonicalJson);
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $publicKey));
        self::assertTrue(SignedSnapshotExporter::verify($snapshot->canonicalJson, $publicKey, $snapshot->signature, $snapshot->merkleRoot));
        $roundtrip = SignedSnapshot::fromArray($snapshot->toArray());
        self::assertTrue(SignedSnapshotExporter::verify($roundtrip, $publicKey));

        foreach ($roundtrip->payload['features'] as $key => $feature) {
            $leafKey = 'features.'.$key;
            self::assertTrue(SignedSnapshotExporter::verifyMerkleProof($roundtrip->merkleRoot, $leafKey, $feature, $roundtrip->merkleProofs[$leafKey]));
        }

        $tampered = $roundtrip->toArray();
        $tampered['payload']['features']['empty.obj']['attributes']['nested_obj'] = [];
        $leafKey = 'features.empty.obj';
        self::assertFalse(SignedSnapshotExporter::verify(SignedSnapshot::fromArray($tampered), $publicKey));
        self::assertFalse(SignedSnapshotExporter::verifyMerkleProof(
            $roundtrip->merkleRoot, $leafKey, $tampered['payload']['features']['empty.obj'], $roundtrip->merkleProofs[$leafKey],
        ));
    }

    public function test_unlimited_and_negative_sentinel_validation(): void
    {
        $eval = new FeatureEvaluation(RuleState::Unlimited, null, ['cap_unit' => 'seats']);
        self::assertSame(['cap_unit' => 'seats'], $eval->attributes);
        self::assertNull($eval->limitMinor);

        $keypair = sodium_crypto_sign_keypair();
        $exporter = $this->makeExporter();
        $this->expectException(InvalidArgumentException::class);
        $exporter->exportPayload(
            '01940000-0000-7000-8000-000000000001',
            new Ref('acme', 'workspace', 'ws-1'),
            1,
            new DateTimeImmutable('2026-11-30T00:00:00Z'),
            new DateTimeImmutable('2026-11-30T00:05:00Z'),
            ['api' => ['outcome' => 'allow', 'reason' => 'allowed', 'rule_state' => 'unlimited', 'limit_minor' => '-1', 'attributes' => []]],
            [],
            'kid-1',
            sodium_crypto_sign_secretkey($keypair),
        );
    }

    private function makeExporter(): SignedSnapshotExporter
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

        return new SignedSnapshotExporter($decide);
    }
}
