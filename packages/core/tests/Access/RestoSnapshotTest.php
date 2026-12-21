<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Access;

use DateTimeImmutable;
use DomainException;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\Access\RestoSnapshot;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\RestoTariff;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Storage\CommandJournal;
use Tariffler\Core\TarifflerServiceProvider;

final class RestoSnapshotTest extends TestCase
{
    private const string ROOT = __DIR__.'/../../../../';

    private const string SPACE = '01940000-0000-7000-8000-000000000001';

    private const string ACCOUNT = 'ten_01J00000000000000000000001';

    private const string THIRD = 'ven_01J00000000000000000000003';

    private const string SCOPE = 'venue:'.self::THIRD;

    private const string REVISION = 'trf_rev_01J00000000000000000000001';

    private const string OCTOBER = 'trf_rev_01J00000000000000000000003';

    private const string NEXT = 'trf_rev_01J00000000000000000000002';

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    public function test_scoped_signed_export_survives_response_loss_and_rejects_conflict(): void
    {
        $db = CentralConnection::database();
        self::assertGreaterThanOrEqual(190000, (int) $db->scalar('SHOW server_version_num'));
        $schema = 'snapshot_'.bin2hex(random_bytes(6));
        $db->statement("CREATE SCHEMA $schema");
        try {
            $db->statement("SET search_path TO $schema, public");
            $db->unprepared(file_get_contents(self::ROOT.'migrations/pg19/001_core_catalog.sql'));
            $db->table('trf_spaces')->insert([
                'id' => self::SPACE, 'seller_namespace' => 'test', 'seller_type' => 'seller',
                'seller_external_id' => 'demo', 'environment' => 'test', 'namespace' => 'test', 'space_key' => 'main',
            ]);
            $this->checkExports();
            self::assertSame(3, $db->table('trf_commands')->count());
        } finally {
            $db->statement("DROP SCHEMA $schema CASCADE");
            $db->statement('RESET search_path');
        }
    }

    private function checkExports(): void
    {
        $fixture = json_decode(file_get_contents(self::ROOT.'tests/fixtures/resto/t17-quote.json'), true, flags: JSON_THROW_ON_ERROR);
        $tariff = RestoTariff::reconcile(
            self::ACCOUNT, $fixture['venues'], new DateTimeImmutable('2026-09-01 Europe/Berlin'),
            new DateTimeImmutable($fixture['activation']), $fixture['quote'],
        );
        $keys = sodium_crypto_sign_seed_keypair(hash('sha256', 'public T17 fixture only', true));
        $secret = sodium_crypto_sign_secretkey($keys);
        $public = sodium_crypto_sign_publickey($keys);
        $reads = 0;
        $exporter = new SignedSnapshotExporter(
            $this->app->make(DecideAccess::class),
            storageGaugeReader: static function () use (&$reads): array {
                return ['used_bytes' => (string) ++$reads, 'max_storage_bytes' => '8589934592'];
            },
            finiteGrantsReader: static fn (): array => [],
        );
        $publisher = new RestoSnapshot($exporter, new CommandJournal, self::SPACE, self::ACCOUNT, self::THIRD);
        foreach (['zero' => [self::REVISION, 0], 'unlimited' => [self::NEXT, null], 'october' => [self::OCTOBER, 5]] as $name => [$revision, $limit]) {
            $october = $name === 'october';
            if ($october) {
                $fixture = json_decode(file_get_contents(self::ROOT.'tests/fixtures/resto/t17-october-quote.json'), true, flags: JSON_THROW_ON_ERROR);
                $tariff = RestoTariff::reconcile(
                    self::ACCOUNT, $fixture['venues'], new DateTimeImmutable('2026-10-01 Europe/Berlin'),
                    new DateTimeImmutable($fixture['activation']), $fixture['quote'],
                );
            }
            $first = $publisher->export($tariff, self::SCOPE, $revision, 4, $limit, 2, 'demo', $secret);
            $retry = (new RestoSnapshot($exporter, new CommandJournal, self::SPACE, self::ACCOUNT, self::THIRD))
                ->export($tariff, self::SCOPE, $revision, 4, $limit, 2, 'demo', $secret);
            self::assertSame($first->policyContentSha256, $retry->policyContentSha256);
            self::assertSame($first->canonicalJson, $retry->canonicalJson);
            self::assertSame($first->signature, $retry->signature);
            self::assertTrue(SignedSnapshotExporter::verify($retry, $public));
            $wire = json_decode($retry->canonicalJson, true, flags: JSON_THROW_ON_ERROR);
            self::assertArrayHasKey('max_active_venues', $wire['quotas']);
            self::assertSame($limit, $wire['quotas']['max_active_venues']);
            self::assertSame(1, $wire['quotas']['max_concurrent_seats']);
            self::assertSame(['coldReserve' => 2, 'limit' => 1, 'occupied' => 1], $wire['quotas']['seat_occupancy']);
            self::assertSame(['app:resto_core', 'mod:resto_orders'], $wire['active_slots']);
            self::assertSame(self::SCOPE, $wire['scope_key']);
            self::assertSame(['deliveryFrom' => $october ? '2026-10-01' : '2026-09-16', 'period' => $october ? '2026-10' : '2026-09', 'venueId' => self::THIRD], $wire['scope_attrs']);
            self::assertSame($october ? '2026-10' : '2026-09', $wire['paid_through_period']);
            self::assertSame($october ? '73500' : '72750', $wire['metadata']['total']['minor']);
            $path = self::ROOT."tests/fixtures/resto/t17-$name.json";
            $published = json_decode(file_get_contents($path), flags: JSON_THROW_ON_ERROR);
            self::assertSame($published->canonical_json, CanonicalJson::encode($published->payload));
            self::assertSame('demo', $published->key_id);
            self::assertSame($published->canonical_json, $retry->canonicalJson);
            self::assertSame($published->policy_content_sha256, $retry->policyContentSha256);
            self::assertSame($published->signature, $retry->signature);
            self::assertSame(base64_encode($public), $published->publicKey);
            self::assertFalse(SignedSnapshotExporter::verify(
                str_replace(self::THIRD, 'ven_01J00000000000000000000002', $retry->canonicalJson), $public, $retry->signature,
            ));
        }
        foreach (['FOREIGN_SCOPE' => 'venue:'.$fixture['venues'][0], 'idempotency_conflict' => self::SCOPE] as $error => $scope) {
            try {
                $publisher->export($tariff, $scope, self::OCTOBER, 4, null, 2, 'demo', $secret);
                self::fail('Unexpected grant');
            } catch (DomainException $e) {
                self::assertSame($error, $e->getMessage());
            }
        }
        $foreign = new RestoSnapshot($exporter, new CommandJournal, self::SPACE, 'ten_01J00000000000000000000002', self::THIRD);
        try {
            $foreign->export($tariff, self::SCOPE, self::OCTOBER, 4, 5, 2, 'demo', $secret);
            self::fail('Unexpected cross-account export');
        } catch (DomainException $e) {
            self::assertSame('FOREIGN_SCOPE', $e->getMessage());
        }
        self::assertSame(3, $reads);
    }
}
