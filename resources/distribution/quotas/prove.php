<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Foundation\Application;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;
use Tariffler\Testkit\ScenarioFixtures;
use Tariffler\Tests\Consumer\QuotaFixture as Check;
use Tariffler\Tests\Consumer\QuotaSandbox;
use Tariffler\Tests\Consumer\QuotaScenarios;

$loader = require __DIR__.'/vendor/autoload.php';
$loader->addPsr4('Tariffler\\Testkit\\', __DIR__.'/fixture-testkit');
require __DIR__.'/QuotaFixture.php';
require __DIR__.'/QuotaSandbox.php';
require __DIR__.'/QuotaScenarios.php';

$profile = $argv[1] ?? 'quotas';
$sponsored = $profile === 'sponsored-quotas';
$app = Application::configure(__DIR__)->withExceptions()->create();
$app->make(Kernel::class)->bootstrap();
set_exception_handler(static function (Throwable $error): never {
    fwrite(STDERR, (string) $error.PHP_EOL);
    exit(1);
});

$packages = [
    'tariffler' => [DecideAccess::class],
    'tariffler-quotas' => [ReserveUsage::class, SettleUsage::class],
];
if ($sponsored) {
    $packages['tariffler-sponsorship'] = [DelegatedCoverage::class];
}
$installed = array_values(array_filter(InstalledVersions::getInstalledPackages(),
    static fn (string $package): bool => $package === 'axiomasoft/tariffler' || str_starts_with($package, 'axiomasoft/tariffler-')));
$expected = array_map(static fn (string $package): string => 'axiomasoft/'.$package, array_keys($packages));
sort($installed);
sort($expected);
Check::same($expected, $installed, 'Installed package matrix');
Check::same($sponsored, class_exists(DelegatedCoverage::class), 'Sponsorship autoload availability');

$origins = [];
foreach ($packages as $name => $classes) {
    $package = 'axiomasoft/'.$name;
    $vendor = realpath(InstalledVersions::getInstallPath($package));
    Check::same(realpath(__DIR__).'/vendor/'.$package, $vendor, 'Composer installation path');
    Check::same(false, is_link(__DIR__.'/vendor/'.$package), 'Archive installation');
    Check::same('0.1.0', InstalledVersions::getPrettyVersion($package), 'Package version');
    foreach ($classes as $class) {
        $path = realpath((new ReflectionClass($class))->getFileName());
        Check::same(true, str_starts_with($path, $vendor.'/'), 'Reflection origin for '.$class);
        $origins[$package]['classes'][$class] = substr($path, strlen(__DIR__) + 1);
    }
    $origins[$package]['vendor'] = substr($vendor, strlen(__DIR__) + 1);
    $origins[$package]['version'] = InstalledVersions::getPrettyVersion($package);
}
$plugins = array_column($app->make(PluginInspector::class)->describe(), 'id');
Check::same(true, in_array('tariffler.quotas', $plugins, true), 'Quotas discovered through Packman');
Check::same($sponsored, in_array('tariffler.sponsorship', $plugins, true), 'Sponsorship profile discovery');

$sandbox = new QuotaSandbox;
try {
    $sandbox->open();
    $scenarios = new QuotaScenarios($app, $sandbox, $sponsored);
    $proof = [
        'fixture' => ScenarioFixtures::E35,
        'profile' => $sponsored ? 'core+sponsorship+quotas' : 'core+quotas',
        'packages' => $origins,
        'self_pay' => $scenarios->direct(),
        'shared' => $scenarios->shared(),
        'replacements' => $scenarios->replacements(),
        'annual' => $scenarios->annual(),
    ];
    $s12 = json_decode(file_get_contents(__DIR__.'/e34-receipt.json'), true, flags: JSON_THROW_ON_ERROR | JSON_BIGINT_AS_STRING);
    Check::same($s12['old_window_generations'][0]['payload']['generation'], $proof['shared']['reseal'][0], 'E3.4 first generation');
    Check::same($s12['old_window_generations'][1]['payload']['generation'], $proof['shared']['reseal'][1], 'E3.4 repaired generation');
    Check::same($s12['outbox_revisions'][0]['quantity'], $proof['shared']['B_initial_export']['quantity'], 'E3.4 original export');
    Check::same($s12['outbox_revisions'][1]['quantity'], $proof['replacements']['150'][1], 'E3.4 zero replacement');
    $proof['upstream']['E3.4'] = hash_file('sha256', __DIR__.'/e34-receipt.json');
    if ($sponsored) {
        $e23 = json_decode(file_get_contents(__DIR__.'/e23-receipt.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach (['outcome', 'reason', 'selector', 'included', 'overage', 'payer'] as $field) {
            Check::same($e23['mixed'][$field], $proof['shared']['coverage'][$field], 'E2.3 mixed coverage '.$field);
        }
        $proof['upstream']['E2.3'] = hash_file('sha256', __DIR__.'/e23-receipt.json');
        $proof['tranche'] = $scenarios->tranche();
    }

    echo json_encode($proof, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR).PHP_EOL;
} finally {
    $sandbox->close();
}
