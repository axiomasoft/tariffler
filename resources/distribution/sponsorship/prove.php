<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Illuminate\Support\Facades\Artisan;
use Illuminate\Support\Facades\Schema;
use Packman\Plugins\Contracts\Contributions\Extensions;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\Access\ExplainAccess;
use Tariffler\Core\Contracts\CoverageContributor;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Database\CentralConnection;
use Tariffler\Core\Enums\DecisionOutcome;
use Tariffler\Core\Enums\DecisionReason;
use Tariffler\Sponsorship\Coverage\CoverageEdge;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Tests\Consumer\SponsorshipApplication;

require __DIR__.'/vendor/autoload.php';
require __DIR__.'/SponsorshipApplication.php';

$app = Application::configure(__DIR__)->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();

foreach (['tariffler', 'tariffler-sponsorship'] as $name) {
    if (realpath(InstalledVersions::getInstallPath("axiomasoft/$name")) !== __DIR__."/vendor/axiomasoft/$name") {
        throw new RuntimeException("Expected an independent Composer archive installation of $name.");
    }
}
if (InstalledVersions::isInstalled('axiomasoft/tariffler-quotas') || class_exists('Tariffler\\Quotas\\QuotasServiceProvider')) {
    throw new RuntimeException('The sponsorship consumer must run without the quotas package.');
}
$plugins = $app->make(PluginInspector::class)->describe();
$contributors = $app->make(Extensions::class)->resolve(CoverageContributor::class);
if ($app->getProvider(SponsorshipServiceProvider::class) === null
    || ! in_array('tariffler.sponsorship', array_column($plugins, 'id'), true)
    || count($contributors) !== 1 || ! $contributors[0] instanceof DelegatedCoverage
) {
    throw new RuntimeException('Laravel and Packman must discover the sponsorship contributor.');
}

// Isolate the fixture's migration ledger and data from any other consumer.
$database = CentralConnection::name();
$schema = Schema::connection($database);
$connection = $schema->getConnection();
$sandbox = 'sponsorship_consumer_'.bin2hex(random_bytes(8));
$connection->statement('CREATE EXTENSION IF NOT EXISTS btree_gist WITH SCHEMA public');
$connection->statement("CREATE SCHEMA $sandbox");
try {
    $connection->selectOne("SELECT set_config('search_path', ?, false)", [$sandbox], false);
    if (Artisan::call('migrate', ['--database' => $database, '--force' => true]) !== 0) {
        throw new RuntimeException(Artisan::output());
    }
    if (! $schema->hasTable('trf_coverages')) {
        throw new RuntimeException('The discovered package must migrate trf_coverages.');
    }
    $quotaTables = ['trf_pools', 'trf_pool_bindings', 'trf_reservations', 'trf_consents', 'trf_meters'];
    foreach ($quotaTables as $table) {
        if ($schema->hasTable($table)) {
            throw new RuntimeException("Unexpected quotas table: $table");
        }
    }

    $fixture = new SponsorshipApplication($app);
    $sponsor = new Ref('test', 'school', 'sponsor');
    $school = new Ref('test', 'school', 'beneficiary');
    $assignment = $fixture->assignment($sponsor);
    $fixture->requireResult($fixture->set('journal', new CoverageEdge(
        $assignment, $sponsor, $school, $fixture->grantRelationship('journal'), SponsorshipApplication::CONTEXT, SponsorshipApplication::FEATURE,
    )));
    $decision = $app->make(ExplainAccess::class)->explain($fixture->query($school));
    if ($decision->outcome !== DecisionOutcome::Allow || $decision->reason !== DecisionReason::Delegated
        || $decision->assignmentId !== $assignment || $decision->includedFunding !== null || $decision->overageFunding !== null
        || $decision->coverageSelector !== 'journal' || $decision->payerRef !== null
    ) {
        throw new RuntimeException('The sponsored boolean call must allow access with no financial binding.');
    }

    echo json_encode([
        'profile' => 'core+sponsorship',
        'quota_tables' => 0,
        'decision' => $decision,
    ], JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $connection->statement("DROP SCHEMA $sandbox CASCADE");
}
