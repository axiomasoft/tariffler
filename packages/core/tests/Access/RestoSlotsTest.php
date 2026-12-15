<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use InvalidArgumentException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PDO;
use PHPUnit\Framework\Attributes\DataProvider;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\CoverageDecision;
use Tariffler\Core\Data\DecisionBatch;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Data\SubjectRef;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Core\Enums\FundingMode;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\TarifflerServiceProvider;

final class RestoSlotsTest extends TestCase
{
    private const array EXPECT = [
        'app:resto_core', 'mod:resto_ai', 'mod:resto_analytics', 'mod:resto_kds',
        'mod:resto_loyalty', 'mod:resto_orders', 'mod:resto_studio',
    ];

    private const string SPACE = '01940000-0000-7000-8000-000000000001';

    private const string REVISION = 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C9';

    private SignedSnapshotExporter $exporter;

    private string $secretKey;

    private string $publicKey;

    private DateTimeImmutable $issued;

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function setUp(): void
    {
        parent::setUp();
        $db = new PDO(
            sprintf('pgsql:host=%s;port=%s;dbname=%s', getenv('DB_HOST'), getenv('DB_PORT'), getenv('DB_DATABASE')),
            getenv('DB_USERNAME'),
            getenv('DB_PASSWORD'),
        );
        self::assertGreaterThanOrEqual(190000, (int) $db->query('SHOW server_version_num')->fetchColumn());
        $db->exec('CREATE TEMP TABLE storage_usage (space_id uuid PRIMARY KEY, used_bytes bigint, max_storage_bytes bigint)');
        $db->prepare('INSERT INTO storage_usage VALUES (?, 4096, 8589934592)')->execute([self::SPACE]);
        $this->exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            storageGaugeReader: static function (SubjectRef $subject) use ($db): array {
                $query = $db->prepare('SELECT used_bytes::text, max_storage_bytes::text FROM storage_usage WHERE space_id = ?');
                $query->execute([$subject->space->externalId]);

                return $query->fetch(PDO::FETCH_ASSOC);
            },
            finiteGrantsReader: static fn (): array => [],
        );
        $keys = sodium_crypto_sign_keypair();
        $this->secretKey = sodium_crypto_sign_secretkey($keys);
        $this->publicKey = sodium_crypto_sign_publickey($keys);
        $this->issued = new DateTimeImmutable('2026-12-03T18:00:00Z');
    }

    private function export(array $slots, array $metadata, array $paid = []): SignedSnapshot
    {
        return $this->exporter->exportCommercialSnapshot(
            spaceId: self::SPACE,
            subject: new Ref('org', 'account', '01JEC9Q7K1M4N8P2R6S9T3V5WX'),
            assignmentRevisionId: self::REVISION,
            policyEpoch: 4,
            fundingMode: 'direct',
            activeSlots: $slots,
            issuedAt: $this->issued,
            expiresAt: $this->issued->modify('+1 month'),
            quotas: ['monthly_ai_credits_minor' => '0'],
            serviceKeyId: 'snapshot-test',
            secretKey: $this->secretKey,
            slotPaidThrough: $paid,
            metadata: $metadata,
        );
    }

    public function test_signed_product_slots_and_accounting_default_are_isolated(): void
    {
        self::assertCount(13, SlotRegistry::forProduct('aifina')->keys);
        self::assertEqualsCanonicalizing(self::EXPECT, SlotRegistry::forProduct('airesto')->keys);
        $snapshot = $this->export([
            'mod:resto_studio', 'mod:resto_orders', 'mod:resto_ai', 'app:resto_core',
            'mod:resto_analytics', 'mod:resto_loyalty', 'mod:resto_kds', 'mod:resto_orders',
        ], ['product_code' => 'airesto'], ['mod:resto_orders' => '2027-01']);
        $wire = json_decode($snapshot->canonicalJson, true, flags: JSON_THROW_ON_ERROR);
        self::assertSame(self::EXPECT, $wire['active_slots']);
        self::assertSame('airesto', $wire['product_code']);
        self::assertSame(['product_code' => 'airesto'], $wire['metadata']);
        self::assertSame(['mod:resto_orders' => '2027-01'], $wire['slot_paid_through']);
        self::assertSame(['max_storage_bytes' => '8589934592', 'used_bytes' => '4096'], $wire['quotas']['storage_gauge']);
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $this->publicKey));
        self::assertTrue(sodium_crypto_sign_verify_detached(base64_decode($snapshot->signature, true), $snapshot->canonicalJson, $this->publicKey));

        // Even a valid signature cannot authorize conflicting product selectors.
        $payload = json_decode($snapshot->canonicalJson, flags: JSON_THROW_ON_ERROR);
        $payload->product_code = 'aifina';
        $conflict = CanonicalJson::encode($payload);
        $signature = base64_encode(sodium_crypto_sign_detached($conflict, $this->secretKey));
        self::assertFalse(SignedSnapshotExporter::verify($conflict, $this->publicKey, $signature));

        $legacy = $this->export(['conf:warehouse', 'app:accounting'], []);
        self::assertSame(['app:accounting', 'conf:trade_warehouse'], $legacy->payload['active_slots']);
        self::assertTrue(SignedSnapshotExporter::verify($legacy, $this->publicKey));
    }

    public function test_batch_selects_core_revision_and_only_permitted_slots(): void
    {
        $decisions = [];
        foreach (['mod:resto_orders' => 'trf_rev_01JEC9R2T5V8W1X4Y7Z0A3B6C8', 'app:resto_core' => self::REVISION] as $slot => $revision) {
            $decisions[$slot] = new CoverageDecision(
                DecisionOutcome::Allow,
                DecisionReason::Allowed,
                assignmentRevisionId: $revision,
                ruleState: RuleState::Enabled,
                policyEpoch: 4,
                fundingMode: FundingMode::Direct,
            );
        }
        $snapshot = $this->exporter->exportCommercialFromBatch(
            subject: new SubjectRef(new Ref('tariffler', 'space', self::SPACE), new Ref('org', 'account', '01JEC9Q7K1M4N8P2R6S9T3V5WX')),
            batch: new DecisionBatch(4, $this->issued, $this->issued, $decisions),
            assignmentRevisionId: null,
            fundingMode: null,
            serviceKeyId: 'snapshot-test',
            secretKey: $this->secretKey,
            expiresAt: $this->issued->modify('+1 month'),
            quotas: ['monthly_ai_credits_minor' => '0'],
            metadata: ['product_code' => 'airesto'],
        );
        self::assertSame(self::REVISION, $snapshot->payload['assignment_revision_id']);
        self::assertSame(['app:resto_core', 'mod:resto_orders'], $snapshot->payload['active_slots']);
        self::assertTrue(SignedSnapshotExporter::verify($snapshot, $this->publicKey));
    }

    public static function invalidSlots(): iterable
    {
        yield [['app:resto_core'], [], [], 'Unregistered slot identifier [app:resto_core].'];
        yield [['mod:resto_ai'], ['product_code' => 'aifina'], [], 'Unregistered slot identifier [mod:resto_ai].'];
        yield [['conf:warehouse'], ['product_code' => 'airesto'], [], 'Unregistered slot identifier [conf:warehouse].'];
        yield [['mod:resto_other'], ['product_code' => 'airesto'], [], 'Unregistered slot identifier [mod:resto_other].'];
        yield [['app:resto_core'], ['product_code' => 'airesto'], ['app:accounting' => '2027-01'], 'Unknown slot in slot_paid_through [app:accounting].'];
        yield [['app:accounting'], ['product_code' => 'unknown'], [], 'Unknown slot product [unknown].'];
    }

    #[DataProvider('invalidSlots')]
    public function test_rejects_invalid_product_slots(array $slots, array $metadata, array $paid, string $message): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^'.preg_quote($message, '/').'$/D');
        $this->export($slots, $metadata, $paid);
    }
}
