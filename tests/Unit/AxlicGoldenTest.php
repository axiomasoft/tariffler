<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use DateTimeImmutable;
use DomainException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use PHPUnit\Framework\Attributes\TestWith;
use stdClass;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\Tariff1c;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Data\SignedSnapshot;
use Tariffler\Core\Licensing\Axlic;
use Tariffler\Core\Licensing\AxlicIssuer;
use Tariffler\Core\Licensing\ProductMismatch;
use Tariffler\Core\TarifflerServiceProvider;

final class AxlicGoldenTest extends TestCase
{
    private const string ACCOUNT = 'ten_01JEC9M4R8W2X7K5N3P6Q1V8YZ';

    private const string REVISION = 'trf_rev_01JEC9N8Z1A2B3C4D5E6F7G8H9';

    private const string TIME = '2026-12-15T10:00:00Z';

    private const string KEY = 'axioma-lic-ed25519-2026-q4';

    private const string PATH = __DIR__.'/../Fixtures/Axlic/';

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    protected function defineEnvironment($app): void
    {
        $app['config']->set('database.default', 'pgsql');
    }

    public function test_native_commercial_snapshot_compiles_to_enterprise_golden(): void
    {
        $plan = new Tariff1c('enterprise', 50, ['addon:ai_subscription']);
        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            storageGaugeReader: static fn () => ['max_storage_bytes' => '10737418240'],
            finiteGrantsReader: static fn () => [['limit_minor' => '9007199254740993']],
        );
        $snapshot = $exporter->exportCommercialSnapshot(
            'space', new Ref('commercial', 'tenant', self::ACCOUNT), self::REVISION, 19, 'direct',
            $plan->slots, new DateTimeImmutable(self::TIME), new DateTimeImmutable('2026-12-16Z'),
            $plan->quotas() + [
                'max_active_venues' => null, 'monthly_ai_credits_minor' => '9007199254740993',
                'extra_quotas' => ['terminals' => null, 'dailyDocs' => 0, 'archive' => '9223372036854775807'],
            ],
            'service', self::secret('tariffler-golden-service'), slotPaidThrough: ['conf:resto' => '2026-11'],
            metadata: ['product_code' => 'aifina', 'edition' => 'enterprise', 'scope_key' => 'group:alpha', 'scope_attrs' => ['office' => 'Север']],
        );
        $digests = [];
        foreach (['os_machine_id', 'smbios_uuid', 'cpu_topology', 'boot_volume_uuid', 'primary_nic_pcie'] as $i => $trait) {
            $digests[] = $trait.':sha256:'.str_repeat((string) ($i + 1), 64);
        }
        $instance = [
            'contour' => 'onprem_enterprise', 'leaseMode' => 'annual_subscription', 'expiresAt' => '2027-12-15T10:00:00Z',
            'onlineLeaseUntil' => '2026-12-30T10:00:00Z', 'activationHoldUntil' => '2027-01-14T10:00:00Z',
            'hubIdentityPubKey' => 'Cg4JsMkFiMzwcUqZ6pCJJeJBqaX47sWze8cVIYMxkF8=', 'rebindLineageParent' => 'inst_01JEC9Q7K1M4N8P2R6S9T3V5WY',
            'hwBinding' => ['thresholdK' => 3, 'totalN' => 5, 'traitDigests' => $digests, 'installSaltHex' => '0123456789abcdef0123456789abcdef'],
        ];
        self::assertSameFileBytes('enterprise', self::issue($snapshot, $instance));
        self::assertSameFileBytes('enterprise', self::issue(json_decode(json_encode($snapshot->toArray(), JSON_THROW_ON_ERROR)), $instance));
        $instance['hwBinding']['thresholdK'] = 2;
        $this->expectExceptionMessage('INVALID_HW_QUORUM');
        self::issue($snapshot, $instance);
    }

    public function test_camel_case_snapshot_compiles_to_shared_golden(): void
    {
        self::assertSameFileBytes('shared', self::issue(self::signed()));
    }

    #[TestWith(['shared', 'd2399ce50b671b0e55f0578bd4848f58b8f1dbccdf9f4a7e5330ec303a787395', false])]
    #[TestWith(['enterprise', 'a5f2640c6a0da883e2c3d4d7a15f81156ae7a61438154ab8571954544ba1f070', false])]
    #[TestWith(['legacy', '2a34cc4ce9d275ca7ec180fc5c09c546c904113a2e7583600b0fbf5507f2f3ac', true])]
    public function test_pinned_payload(string $name, string $sha, bool $legacy): void
    {
        $verified = Axlic::verify(self::fixture($name), self::keys(), 'aifina', $legacy);
        self::assertSame($sha, hash('sha256', $verified->payloadJcs));
        self::assertSame([19, 3], [$verified->accountPolicyEpoch, $verified->instanceEnvelopeSeq]);
    }

    #[TestWith(['shared', 'other', false, 'PRODUCT_MISMATCH'])]
    #[TestWith(['enterprise', 'other', true, 'PRODUCT_MISMATCH'])]
    #[TestWith(['legacy', 'aifina', false, 'LEGACY_DISABLED'])]
    #[TestWith(['missing-product', 'aifina', true, 'INVALID_PRODUCT_CODE'])]
    public function test_forbidden(string $name, string $product, bool $optIn, string $code): void
    {
        $this->expectException(DomainException::class);
        $this->expectExceptionCode(403);
        $this->expectExceptionMessageMatches('/^'.$code.'$/D');
        Axlic::verify(self::fixture($name), self::keys(), $product, $optIn);
    }

    public function test_product_problem_and_pretty_printed_input(): void
    {
        $json = json_encode(json_decode(self::fixture('shared')), JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        try {
            Axlic::verify($json, self::keys(), 'another');
            self::fail('Foreign product accepted');
        } catch (ProductMismatch $error) {
            $problem = $error->problem();
            self::assertSame(403, $problem['status']);
            self::assertSame('axioma.license.product_mismatch', $problem['code']);
            self::assertSame([['field' => 'productCode', 'code' => 'PRODUCT_MISMATCH']], $problem['violations']);
        }
    }

    public function test_duplicate_escaped_product_key_is_rejected(): void
    {
        $json = str_replace('"productCode":', '"product\u0043ode":"another","productCode":', self::fixture('shared'));
        $this->expectExceptionMessage('INVALID_AXLIC');
        Axlic::verify($json, self::keys(), 'aifina');
    }

    public function test_legacy_revision_and_statutory_horizon(): void
    {
        $wire = self::issue(self::signed([
            'assignmentRevisionId' => '018f0000-0000-7000-8000-00000000001f',
            'paidThroughPeriod' => '2026-10',
        ]));
        $p = json_decode($wire)->payload;
        self::assertSame('trf_rev_01HW000000E00800000000000Z', $p->planeCTariffler->assignmentRevisionId);
        self::assertSame('2026-10', $p->planeAInstance->paidThroughPeriod);
    }

    public function test_changed_product_does_not_verify(): void
    {
        $this->expectExceptionCode(403);
        $this->expectExceptionMessage('INVALID_SIGNATURE');
        Axlic::verify(str_replace('aifina', 'other', self::fixture('shared')), self::keys(), 'other');
    }

    #[TestWith(['maxActiveOrgs', -1])]
    #[TestWith(['maxConcurrentSeats', 4294967296])]
    #[TestWith(['maxActiveVenues', '2'])]
    #[TestWith(['productLimits', ['venues' => -1]])]
    public function test_invalid_quota(string $key, mixed $value): void
    {
        $this->expectExceptionMessage('INVALID_INTEGER');
        self::issue(self::signed([], [$key => $value]));
    }

    #[TestWith([['productCode' => null], 'INVALID_PRODUCT_CODE'])]
    #[TestWith([['edition' => 'base'], 'SINGLE_SEAT_ONLY'])]
    #[TestWith([['accountId' => 'acc_01JEC9M4R8W2X7K5N3P6Q1V8YZ'], 'INVALID_AXLIC_FIELD'])]
    #[TestWith([['activeSlots' => ['app:resto_core', 'conf:resto']], 'ACCOUNTING_BRIDGE_REQUIRED'])]
    #[TestWith([['issued_at' => '2026-12-01Z', 'expires_at' => '2026-12-15T10:00:00Z'], 'SNAPSHOT_OUTSIDE_VALIDITY'])]
    #[TestWith([['policy_epoch' => 1], 'AMBIGUOUS_SNAPSHOT_FIELD'])]
    public function test_invalid_claims(array $claims, string $reason): void
    {
        $this->expectExceptionMessage($reason);
        self::issue(self::signed($claims));
    }

    public function test_snapshot_signature_is_checked_before_mapping(): void
    {
        $snapshot = self::signed();
        $snapshot->payload->policyEpoch = 20;
        $this->expectExceptionMessage('INVALID_SNAPSHOT');
        self::issue($snapshot);
    }

    #[TestWith(['venue_fleet'])]
    #[TestWith(['kiosk_pos'])]
    public function test_product_scoped_contours(string $contour): void
    {
        $wire = self::issue(self::signed([
            'productCode' => 'canteen', 'edition' => 'chain', 'activeSlots' => ['app:resto_core', 'mod:resto_orders'],
            'scopeAttrs' => ['zone' => 'north'], 'scopeKey' => 'zone:north',
        ], ['maxConcurrentSeats' => null, 'maxActiveVenues' => 0]), ['contour' => $contour]);
        $p = json_decode($wire)->payload;
        self::assertSame('chain', $p->edition);
        self::assertSame('zone:north', $p->planeCTariffler->scopeKey);
        self::assertSame(0, $p->planeCTariffler->quotas->maxActiveVenues);
        self::assertNull($p->planeCTariffler->quotas->maxConcurrentSeats);
    }

    private static function signed(array $claims = [], array $limits = []): stdClass
    {
        $payload = (object) ($claims + [
            'schema' => 'entitlement.snapshot.v1', 'productCode' => 'aifina', 'accountId' => self::ACCOUNT,
            'assignmentRevisionId' => self::REVISION, 'policyEpoch' => 19, 'fundingMode' => 'direct',
            'activeSlots' => ['addon:seat_single', 'app:accounting'], 'airgapLocalAiEd25519Pub' => null,
            'quotas' => (object) ($limits + [
                'maxActiveOrgs' => 10, 'maxConcurrentSeats' => 2, 'maxStorageBytes' => '10737418240',
                'monthlyAiCreditsMinor' => '0', 'productLimits' => ['documents' => 42],
            ]),
        ]);

        return (object) [
            'tarifflerKeyId' => 'service', 'payload' => $payload,
            'signatureEd25519' => base64_encode(sodium_crypto_sign_detached(CanonicalJson::encode($payload), self::secret('tariffler-golden-service'))),
        ];
    }

    private static function issue(SignedSnapshot|stdClass $snapshot, array $instance = []): string
    {
        $issuer = new AxlicIssuer(['service' => base64_decode('8zG4KrgD4OzN14PSEEb+mIjCNi9+3kTfK+TnQ9I68oM=')]);
        $now = new DateTimeImmutable(self::TIME);

        return $issuer->issue($snapshot, 'ext_01JEC9P0A4B8C2D6E1F5G9H3JM', 3, $now, $instance + [
            'contour' => 'smb_team', 'instanceId' => 'inst_01JEC9Q7K1M4N8P2R6S9T3V5WX',
            'leaseMode' => 'monthly_cloud_slice', 'expiresAt' => '2027-01-15T10:00:00Z',
            'graceDays' => 14, 'warnBeforeDays' => 7, 'monotonicClockAnchorEpochSec' => 1797328800, 'hwBinding' => null,
        ], (new Tariff1c('prof'))->regcontent($now), self::KEY, self::secret('axioma-lic-ed25519-2026-q4-test-seed-v1'));
    }

    private static function secret(string $seed): string
    {
        return sodium_crypto_sign_secretkey(sodium_crypto_sign_seed_keypair(hash('sha256', $seed, true)));
    }

    private static function fixture(string $name): string
    {
        return trim(file_get_contents(self::PATH.$name.'.axlic'));
    }

    private static function assertSameFileBytes(string $name, string $wire): void
    {
        self::assertSame(self::fixture($name), $wire);
    }

    private static function keys(): array
    {
        return array_map(base64_decode(...), json_decode(file_get_contents(self::PATH.'keys.json'), true));
    }
}
