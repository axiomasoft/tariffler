<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use Packman\Plugins\Contracts\Contributions\Extensions;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use stdClass;
use Tariffler\Core\Access\AuthorityHeads;
use Tariffler\Core\Access\CompatibleSnapshotReader;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\ResolveCoverage;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Access\UnavailableAuthorityVerifier;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Enums\SnapshotProfile;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\Storage\HandlerRegistry;

final class CompatibleSnapshotReaderTest extends TestCase
{
    /** @return array{signing_key_id: string, signing_public_key_b64: string, cases: list<array<string, mixed>>} */
    private static function loadY3Fixtures(): array
    {
        $local = __DIR__.'/Fixtures/entitlement-snapshot-y3.v1.json';
        self::assertFileExists($local, 'Expected bundled S03a Y3 fixture file.');
        $sibling = dirname(__DIR__, 5).'/paritone/fixtures/v1/entitlement-snapshot-y3.v1.json';
        if (is_file($sibling)) {
            self::assertSame(
                hash_file('sha256', $sibling),
                hash_file('sha256', $local),
                'Bundled S03a Y3 fixture drifted from sibling Paritone fixture.',
            );
        }
        $raw = file_get_contents($local);
        self::assertIsString($raw);
        $decoded = json_decode($raw, associative: true, flags: JSON_THROW_ON_ERROR);
        self::assertIsArray($decoded);

        /** @var array{signing_key_id: string, signing_public_key_b64: string, cases: list<array<string, mixed>>} $decoded */
        return $decoded;
    }

    /** @return array<string, string> */
    private static function trustedKeys(array $fixtures): array
    {
        $pub = base64_decode((string) $fixtures['signing_public_key_b64'], true);
        self::assertIsString($pub);
        self::assertSame(SODIUM_CRYPTO_SIGN_PUBLICKEYBYTES, strlen($pub));

        return [(string) $fixtures['signing_key_id'] => $pub];
    }

    public function test_reads_all_s03a_y3_cases_with_explicit_profile_and_preserves_raw_bytes(): void
    {
        $fixtures = self::loadY3Fixtures();
        $keys = self::trustedKeys($fixtures);
        self::assertCount(12, $fixtures['cases']);

        foreach ($fixtures['cases'] as $case) {
            $id = (string) $case['id'];
            $rawJson = (string) $case['raw_json'];
            $rawSha = (string) $case['raw_sha256'];
            self::assertSame($rawSha, hash('sha256', $rawJson), "Raw fixture SHA-256 mismatch for $id");

            $expClosed = (bool) $case['php_s03b_closed_reader'];
            $expExtended = (bool) $case['php_s03b_extended_reader'];
            $expLegacy = (bool) $case['php_legacy_verify'];

            if ($expClosed) {
                $parsed = CompatibleSnapshotReader::read($rawJson, SnapshotProfile::ParitoneClosedV1, $keys);
                self::assertSame(SnapshotProfile::ParitoneClosedV1, $parsed->profile, $id);
                self::assertSame($rawJson, $parsed->rawBytes, $id);
                self::assertSame($rawSha, $parsed->rawSha256, $id);
                $this->assertExpectedFields($id, $parsed->productCode, $parsed->edition, $parsed->accountId, $parsed->scopeKey, $parsed->assignmentRevisionId, $parsed->policyEpoch, $parsed->fundingMode, $parsed->activeSlots, $parsed->expiresAt, $parsed->slotPaidThrough, $case['expected_fields']);
            } else {
                $this->assertThrowsInvalid($rawJson, SnapshotProfile::ParitoneClosedV1, $keys, "$id (closed reader)");
            }

            if ($expExtended) {
                $parsed = CompatibleSnapshotReader::read($rawJson, SnapshotProfile::TarifflerPhpExtendedV1, $keys);
                self::assertSame(SnapshotProfile::TarifflerPhpExtendedV1, $parsed->profile, $id);
                self::assertSame($rawJson, $parsed->rawBytes, $id);
                self::assertSame($rawSha, $parsed->rawSha256, $id);
                $this->assertExpectedFields($id, $parsed->productCode, $parsed->edition, $parsed->accountId, $parsed->scopeKey, $parsed->assignmentRevisionId, $parsed->policyEpoch, $parsed->fundingMode, $parsed->activeSlots, $parsed->expiresAt, $parsed->slotPaidThrough, $case['expected_fields']);
            } else {
                $this->assertThrowsInvalid($rawJson, SnapshotProfile::TarifflerPhpExtendedV1, $keys, "$id (extended reader)");
            }

            // Rollback parity: verify original legacy SignedSnapshotExporter::verify() directly on the same bytes.
            $legacyVerified = self::legacyVerifyRaw($rawJson, $keys[(string) $fixtures['signing_key_id']]);
            self::assertSame($expLegacy, $legacyVerified, "$id (legacy SignedSnapshotExporter::verify)");
        }
    }

    public function test_rejects_duplicate_escaped_key_and_untrusted_key_and_re_signed_wrong_scope(): void
    {
        $fixtures = self::loadY3Fixtures();
        $keys = self::trustedKeys($fixtures);
        $closedCase = self::findCase($fixtures, 'y3_closed_paritone_v1_valid');
        $rawClosed = (string) $closedCase['raw_json'];

        // Duplicate escaped key alias in payload must fail closed.
        $dupJson = str_replace('"policyEpoch":4', '"policyEpoch":4,"policy\\u0045poch":99', $rawClosed);
        self::assertNotSame($rawClosed, $dupJson);
        $this->assertThrowsInvalid($dupJson, SnapshotProfile::ParitoneClosedV1, $keys, 'duplicate escaped key');

        // Untrusted key ring must fail closed even when signature and schema are valid.
        $this->assertThrowsInvalid($rawClosed, SnapshotProfile::ParitoneClosedV1, [], 'untrusted key');

        // Wrong public key must fail closed.
        $wrongKp = sodium_crypto_sign_keypair();
        $wrongKeys = [(string) $fixtures['signing_key_id'] => sodium_crypto_sign_publickey($wrongKp)];
        $this->assertThrowsInvalid($rawClosed, SnapshotProfile::ParitoneClosedV1, $wrongKeys, 'wrong pubkey');

        // Tampering scope_key on extended PHP snapshot must fail closed in both new reader and legacy verifier.
        $tampered = self::findCase($fixtures, 'y3_php_extended_v1_negative_tampered_scope');
        $tamperedRaw = (string) $tampered['raw_json'];
        $this->assertThrowsInvalid($tamperedRaw, SnapshotProfile::TarifflerPhpExtendedV1, $keys, 'tampered scope');
        self::assertFalse(self::legacyVerifyRaw($tamperedRaw, $keys[(string) $fixtures['signing_key_id']]));

        // Extra field in closed profile must fail closed even with a valid signature.
        $extra = self::findCase($fixtures, 'y3_closed_paritone_v1_negative_extra_field');
        $extraRaw = (string) $extra['raw_json'];
        $this->assertThrowsInvalid($extraRaw, SnapshotProfile::ParitoneClosedV1, $keys, 'extra field closed');

        // Retry after rejecting invalid input still reads the untouched original cleanly.
        $reparsed = CompatibleSnapshotReader::read($rawClosed, SnapshotProfile::ParitoneClosedV1, $keys);
        self::assertSame($rawClosed, $reparsed->rawBytes);
        self::assertSame(4, $reparsed->policyEpoch);
    }

    public function test_live_export_commercial_snapshot_round_trips_through_compatible_reader(): void
    {
        $extensions = new class implements Extensions
        {
            public function contributions(string $slot): array
            {
                return [];
            }

            public function resolve(string $slot): array
            {
                return [];
            }

            public function handlerKeys(string $slot): array
            {
                return [];
            }

            public function handler(string $slot, string $key): object
            {
                throw new RuntimeException('unused');
            }

            public function handlerClass(string $slot, string $key): string
            {
                throw new RuntimeException('unused');
            }
        };

        $kp = sodium_crypto_sign_keypair();
        $sk = sodium_crypto_sign_secretkey($kp);
        $pk = sodium_crypto_sign_publickey($kp);

        $decide = new DecideAccess(
            new UnavailableAuthorityVerifier,
            new AuthorityHeads,
            new CatalogStore(new CommandJournal),
            new ResolveCoverage($extensions),
            new HandlerRegistry($extensions),
        );
        $exporter = new SignedSnapshotExporter(
            $decide,
            storageGaugeReader: static fn (): array => ['used_bytes' => '512', 'max_storage_bytes' => '10240'],
            finiteGrantsReader: static fn (): array => [['grant_id' => 'g1', 'limit_minor' => '1000', 'remaining_minor' => '800']],
        );

        $snapshot = $exporter->exportCommercialSnapshot(
            spaceId: '01940000-0000-7000-8000-000000000002',
            subject: new Ref('org', 'account', 'ten_01JEC9Q7K1M4N8P2R6S9T3V5WX'),
            assignmentRevisionId: 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9',
            policyEpoch: 9,
            fundingMode: 'direct',
            activeSlots: ['app:accounting'],
            issuedAt: new DateTimeImmutable('2026-12-01T00:00:00Z'),
            expiresAt: new DateTimeImmutable('2027-12-01T00:00:00Z'),
            quotas: [
                'max_active_orgs' => 2,
                'max_concurrent_seats' => 5,
                'max_storage_bytes' => '10240',
                'monthly_ai_credits_minor' => '1000',
            ],
            serviceKeyId: 'trf-live-s03b',
            secretKey: $sk,
            paidThroughPeriod: '2027-12',
            slotPaidThrough: ['app:accounting' => '2027-12'],
            seatOccupancy: ['occupied' => 2, 'limit' => 5],
            metadata: [
                'product_code' => 'aifina',
                'edition' => 'standard',
                'scope_key' => 'venue:ven_01JEC9M4R8W2X7K5N3P6Q1V8YZ',
                'scope_attrs' => ['region' => 'eu-west'],
            ],
        );

        $envObj = json_decode(CanonicalJson::encode($snapshot->toArray()), associative: false, flags: JSON_THROW_ON_ERROR);
        self::assertInstanceOf(stdClass::class, $envObj);
        $envObj->payload = json_decode($snapshot->canonicalJson, associative: false, flags: JSON_THROW_ON_ERROR);
        $rawJson = CanonicalJson::encode($envObj);

        $parsed = CompatibleSnapshotReader::read(
            $rawJson,
            SnapshotProfile::TarifflerPhpExtendedV1,
            ['trf-live-s03b' => $pk],
        );
        self::assertSame($rawJson, $parsed->rawBytes);
        self::assertSame('aifina', $parsed->productCode);
        self::assertSame('standard', $parsed->edition);
        self::assertSame('venue:ven_01JEC9M4R8W2X7K5N3P6Q1V8YZ', $parsed->scopeKey);
        self::assertSame(['region' => 'eu-west'], $parsed->scopeAttrs);
        self::assertSame(9, $parsed->policyEpoch);
        self::assertSame(['app:accounting'], $parsed->activeSlots);
        self::assertSame('2027-12-01T00:00:00.000000Z', $parsed->expiresAt);

        // Legacy reader continues to accept the exact same snapshot.
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $pk));
    }

    /** @param array<string, string> $keys */
    private function assertThrowsInvalid(string $rawJson, SnapshotProfile $profile, array $keys, string $label): void
    {
        try {
            CompatibleSnapshotReader::read($rawJson, $profile, $keys);
            self::fail("Expected InvalidArgumentException for $label");
        } catch (InvalidArgumentException) {
            self::addToAssertionCount(1);
        }
    }

    /**
     * @param  list<string>  $activeSlots
     * @param  array<string, string>|null  $slotPaidThrough
     * @param  array<string, mixed>  $expected
     */
    private function assertExpectedFields(
        string $id,
        ?string $productCode,
        ?string $edition,
        string $accountId,
        ?string $scopeKey,
        string $revisionId,
        int $policyEpoch,
        string $fundingMode,
        array $activeSlots,
        ?string $expiresAt,
        ?array $slotPaidThrough,
        array $expected,
    ): void {
        self::assertSame($expected['product_code'], $productCode, "$id product_code");
        self::assertSame($expected['edition'], $edition, "$id edition");
        self::assertSame($expected['account_id'], $accountId, "$id account_id");
        self::assertSame($expected['scope_key'], $scopeKey, "$id scope_key");
        self::assertSame($expected['assignment_revision_id'], $revisionId, "$id assignment_revision_id");
        self::assertSame($expected['policy_epoch'], $policyEpoch, "$id policy_epoch");
        self::assertSame($expected['funding_mode'], $fundingMode, "$id funding_mode");
        self::assertSame($expected['active_slots'], $activeSlots, "$id active_slots");
        self::assertSame($expected['expires_at'], $expiresAt, "$id expires_at");
        self::assertSame($expected['slot_paid_through'], $slotPaidThrough, "$id slot_paid_through");
    }

    /** @param array<string, mixed> $fixtures */
    private static function findCase(array $fixtures, string $id): array
    {
        /** @var list<array<string, mixed>> $cases */
        $cases = $fixtures['cases'];
        foreach ($cases as $case) {
            if (($case['id'] ?? null) === $id) {
                return $case;
            }
        }
        self::fail("Fixture case [$id] not found.");
    }

    private static function legacyVerifyRaw(string $rawJson, string $publicKey): bool
    {
        try {
            $root = json_decode($rawJson, associative: false, flags: JSON_THROW_ON_ERROR);
            if (! $root instanceof stdClass) {
                return false;
            }
            $vars = get_object_vars($root);
            if (! isset($vars['payload'], $vars['merkle_proofs'])
                || ! $vars['payload'] instanceof stdClass
                || ! $vars['merkle_proofs'] instanceof stdClass) {
                return false;
            }
            $vars['merkle_proofs'] = json_decode(json_encode($vars['merkle_proofs'], JSON_THROW_ON_ERROR), associative: true, flags: JSON_THROW_ON_ERROR);
            $vars['payload'] = get_object_vars($vars['payload']);
            $snapshot = SignedSnapshot::fromArray($vars);

            return SignedSnapshotExporter::verify($snapshot, $publicKey);
        } catch (\Throwable) {
            return false;
        }
    }

    public function test_read_rejects_malformed_json_non_object_and_duplicate_keys(): void
    {
        foreach ([
            '{not-json',
            '[]',
            '{"a":1,"a":2}',
            '{"tarifflerKeyId":"k1","payload":{},"signatureEd25519":"AAAA","extra":1}',
        ] as $raw) {
            try {
                CompatibleSnapshotReader::read($raw, SnapshotProfile::ParitoneClosedV1, []);
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
