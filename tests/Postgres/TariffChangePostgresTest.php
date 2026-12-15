<?php

declare(strict_types=1);

namespace Tariffler\Tests\Postgres;

use DateTimeImmutable;
use Illuminate\Support\Facades\Artisan;
use Orchestra\Testbench\TestCase;
use Packman\Plugins\Laravel\PluginsServiceProvider;
use Tariffler\Core\Catalog\AssignPlan;
use Tariffler\Core\Catalog\PublishPlanVersion;
use Tariffler\Core\Catalog\Tariff1c;
use Tariffler\Core\Data\AdminProof;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Database\Seeders\AccountingSlotsSeeder;
use Tariffler\Core\Enums\RuleState;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Core\TarifflerServiceProvider;

require_once __DIR__.'/../../packages/core/database/seeders/AccountingSlotsSeeder.php';

final class TariffChangePostgresTest extends TestCase
{
    private const string SPACE = '01940000-0000-7000-8000-000000000001';

    protected function getPackageProviders($app): array
    {
        return [PluginsServiceProvider::class, TarifflerServiceProvider::class];
    }

    public function test_bitemporal_assignment_preserves_paid_seats_until_boundary(): void
    {
        $store = $this->app->make(CatalogStore::class);
        $db = $store->connection();
        self::assertSame(19, $db->scalar("SELECT current_setting('server_version_num')::int / 10000"));
        $schema = 'tariff_change_'.bin2hex(random_bytes(6));
        $db->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
        $db->statement("CREATE SCHEMA $schema");
        try {
            foreach ([$db, CentralConnection::database(direct: true)] as $connection) {
                $connection->statement("SET search_path TO $schema");
            }
            $this->app->make('migrator')->path(dirname(__DIR__, 2).'/packages/core/database/migrations');
            self::assertSame(0, Artisan::call('migrate', ['--database' => $db->getName(), '--force' => true]), Artisan::output());
            $db->table('trf_spaces')->insert([
                'id' => self::SPACE, 'seller_namespace' => 'commerce', 'seller_type' => 'organization',
                'seller_external_id' => 'seller', 'environment' => 'test', 'namespace' => 'commerce', 'space_key' => 'main',
            ]);
            (new AccountingSlotsSeeder)->seedForSpace($db, self::SPACE);
            $features = $db->table('trf_features')->pluck('id', 'feature_key');
            $base = new Tariff1c('base');
            $prof = new Tariff1c('prof', 1, ['addon:seat_single'], true);
            $publish = $this->app->make(PublishPlanVersion::class);
            $versions = [];
            foreach ([$base, $prof] as $i => $plan) {
                $planId = '01940000-0000-7000-8000-00000000001'.$i;
                $db->table('trf_plans')->insert([
                    'space_id' => self::SPACE, 'id' => $planId, 'plan_key' => $plan->edition, 'family_key' => 'accounting', 'title' => $plan->edition,
                ]);
                $terms = [];
                foreach ($plan->slots as $slot) {
                    $terms[$slot] = ['featureId' => $features[$slot], 'ruleState' => RuleState::Enabled];
                }
                $version = $store->createDraft(self::SPACE, $planId, 1, terms: $terms);
                $versions[$version] = $plan->edition;
                $revision = $db->table('trf_plan_versions')->where('id', $version)->value('draft_revision');
                $key = 'publish-'.$plan->edition;
                $proof = self::proof(PublishPlanVersion::ACTION, $version, $key, $revision, $publish->input(self::SPACE, $version));
                self::assertNull($publish->publish(self::SPACE, $version, $revision, $key, $proof)->rejection);
            }
            $subject = new Ref('commercial', 'tenant', 'ten_01JEC9M4R8W2X7K5N3P6Q1V8YZ');
            $source = new Ref('commercial', 'order', 'accepted');
            $start = new DateTimeImmutable('2026-12-01Z');
            $mid = new DateTimeImmutable('2026-12-15Z');
            $end = new DateTimeImmutable('2027-01-01Z');
            $dates = [$start, $base->changeTo($prof, $mid, $end)['validFrom'], $prof->changeTo($base, $mid, $end)['validFrom']];
            foreach ($dates as $i => $date) {
                $version = array_search($i === 1 ? 'prof' : 'base', $versions, true);
                $input = AssignPlan::input($version, $subject, $date, null, $source);
                $proof = self::proof(AssignPlan::ACTION, 'subscription', "change-$i", $i, $input);
                $result = $this->app->make(AssignPlan::class)->assign(
                    self::SPACE, 'subscription', $version, $subject, $date, null, $i, "change-$i", $proof, $source,
                );
                self::assertSame(3 + $i, $result->policyEpoch, $result->rejection ?? '');
            }
            foreach ([
                [5, '2026-12-14T23:59:59Z', 'base'], [5, '2026-12-15Z', 'prof'],
                [5, '2026-12-31T23:59:59Z', 'prof'], [5, '2027-01-01Z', 'base'], [4, '2027-01-01Z', 'prof'],
            ] as [$epoch, $date, $expected]) {
                $rows = $store->assignmentsAt(self::SPACE, $subject, null, new DateTimeImmutable($date), $epoch);
                self::assertCount(1, $rows);
                self::assertSame($expected, $versions[$rows[0]->plan_version_id]);
            }
        } finally {
            $db->statement("DROP SCHEMA $schema CASCADE");
        }
    }

    private static function proof(string $action, string $resource, string $key, int $revision, array $input): AdminProof
    {
        $actor = new Ref('commerce', 'operator', 'admin');
        $source = new Ref('commerce', 'command-source', 'test');
        $digest = AdminProof::digest($actor, $source, self::SPACE, $action, $resource, $key, $revision, $input);

        return new AdminProof($actor, $source, self::SPACE, $action, $resource, $key, $digest, new DateTimeImmutable('+5 minutes'));
    }
}
