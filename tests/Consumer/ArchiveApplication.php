<?php

declare(strict_types=1);

use Composer\InstalledVersions;
use Illuminate\Contracts\Console\Kernel;
use Illuminate\Contracts\Container\BindingResolutionException;
use Illuminate\Foundation\Application;
use Illuminate\Foundation\Bootstrap\HandleExceptions;
use Illuminate\Support\ServiceProvider;
use Packman\Plugins\Contracts\Registry\PluginInspector;
use Tariffler\Core\Access\DecideAccess;
use Tariffler\Core\TarifflerServiceProvider;
use Tariffler\Quotas\QuotasServiceProvider;
use Tariffler\Quotas\Usage\ReserveUsage;
use Tariffler\Quotas\Usage\SettleUsage;
use Tariffler\Sponsorship\Coverage\DelegatedCoverage;
use Tariffler\Sponsorship\SponsorshipServiceProvider;
use Tariffler\Testkit\FakeAuthority;
use Tariffler\Testkit\FrozenClock;
use TarifflerExample\DurationMeter\MeterServiceProvider;
use TarifflerExample\DurationMeter\MeterV1;
use TarifflerExample\DurationMeter\MeterV2;
use TarifflerExample\DurationMeter\SnapshotMeter;

final readonly class ArchiveApplication
{
    public const string CORE = 'axiomasoft/tariffler';

    public const string QUOTAS = 'axiomasoft/tariffler-quotas';

    public const string SPONSORSHIP = 'axiomasoft/tariffler-sponsorship';

    public const string TESTKIT = 'axiomasoft/tariffler-testkit';

    public const string METER = 'tariffler-example/tariffler-external-meter';

    public Application $app;

    private array $feed;

    public function __construct(private string $candidate)
    {
        $this->feed = json_decode(file_get_contents("$candidate/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        $this->app = Application::configure(__DIR__)->withExceptions()->create();
        $this->app->bind(HandleExceptions::class, ConsumerErrors::class);
        $this->app->make(Kernel::class)->bootstrap();
    }

    public function installation(string $profile, string $meterVersion): array
    {
        $packages = [self::CORE => [TarifflerServiceProvider::class, DecideAccess::class]];
        $plugins = ['tariffler.core'];
        if (in_array($profile, ['core+quotas', 'runtime-all', 'external-meter'], true)) {
            $packages[self::QUOTAS] = [QuotasServiceProvider::class, ReserveUsage::class, SettleUsage::class];
            $plugins[] = 'tariffler.quotas';
        }
        if (in_array($profile, ['core+sponsorship', 'runtime-all'], true)) {
            $packages[self::SPONSORSHIP] = [SponsorshipServiceProvider::class, DelegatedCoverage::class];
            $plugins[] = 'tariffler.sponsorship';
        }
        if ($profile === 'external-meter') {
            $packages[self::METER] = [MeterServiceProvider::class, MeterV1::class];
            if ($meterVersion === '2.0.0') {
                array_push($packages[self::METER], MeterV2::class, SnapshotMeter::class);
            }
            $plugins[] = 'example.duration-meter';
        }
        if ($profile === 'dev-testkit') {
            $packages[self::TESTKIT] = [FrozenClock::class, FakeAuthority::class];
        }
        $project = json_decode(file_get_contents(__DIR__.'/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        foreach ($project['repositories'] as $repository) {
            self::check(($repository['type'] ?? null) === 'composer', 'Consumer must use Composer repositories.');
        }
        $lock = json_decode(file_get_contents(__DIR__.'/composer.lock'), true, flags: JSON_THROW_ON_ERROR);
        $runtime = array_column($lock['packages'], null, 'name');
        $dev = array_column($lock['packages-dev'], null, 'name');
        self::check($profile === 'dev-testkit'
            ? isset($dev[self::TESTKIT]) && ($project['require-dev'] ?? []) === [self::TESTKIT => '0.1.0']
            : $dev === [] && ($project['require-dev'] ?? []) === [], 'Unexpected dev packages.');
        self::check(! isset($runtime[self::TESTKIT]) && ! isset($project['require'][self::TESTKIT]), 'Testkit is dev-only.');

        $installed = array_values(array_intersect(InstalledVersions::getInstalledPackages(), array_keys($this->feed['packages'])));
        $expected = array_keys($packages);
        sort($installed);
        sort($expected);
        self::check($installed === $expected, 'Unexpected installed Tariffler package set.');
        foreach ([self::SPONSORSHIP => SponsorshipServiceProvider::class, self::QUOTAS => QuotasServiceProvider::class,
            self::TESTKIT => FrozenClock::class, self::METER => MeterServiceProvider::class] as $package => $class) {
            self::check(class_exists($class) === isset($packages[$package]), "Unexpected autoload availability for $class.");
        }
        if ($profile === 'core') {
            self::check(! InstalledVersions::isInstalled('axiomasoft/billium') && ! InstalledVersions::isInstalled('filament/filament'),
                'The core profile must exclude Billium and Filament.');
            foreach ([ReserveUsage::class, DelegatedCoverage::class, 'Billium\\BilliumServiceProvider', 'Filament\\FilamentServiceProvider'] as $class) {
                try {
                    $this->app->make($class);
                } catch (BindingResolutionException) {
                    self::check(! class_exists($class), "Unexpected class in the core profile: $class");

                    continue;
                }
                throw new RuntimeException("Core resolved an unavailable class: $class");
            }
        }
        $actualPlugins = array_values(array_filter(array_column($this->app->make(PluginInspector::class)->describe(), 'id'),
            static fn (string $id): bool => str_starts_with($id, 'tariffler.') || $id === 'example.duration-meter'));
        sort($actualPlugins);
        sort($plugins);
        self::check($actualPlugins === $plugins, 'Unexpected discovered plugins.');

        $origins = [];
        foreach ($packages as $name => $classes) {
            $version = $name === self::METER ? $meterVersion : '0.1.0';
            self::check(InstalledVersions::getPrettyVersion($name) === $version, "Unexpected version for $name.");
            $manifest = $this->feed['packages'][$name][$version];
            $archive = basename($name)."-$version.zip";
            $path = "$this->candidate/$archive";
            $digest = $manifest['dist']['shasum'];
            $download = ($runtime[$name] ?? $dev[$name])['dist'] ?? [];
            self::check($digest === hash_file('sha256', $path)
                && ($download['url'] ?? null) === $manifest['dist']['url']
                && ($download['shasum'] ?? null) === sha1_file($path), "Installed candidate digest mismatch for $name.");
            $vendor = __DIR__."/vendor/$name";
            self::check(realpath($vendor) === $vendor && realpath(InstalledVersions::getInstallPath($name)) === $vendor,
                "Expected a local archive installation for $name.");
            $entries = $this->assertArchiveContents($path, $vendor);
            $reflections = [];
            foreach ($classes as $class) {
                $file = (new ReflectionClass($class))->getFileName();
                self::check(is_string($file) && realpath($file) === $file && str_starts_with($file, "$vendor/"),
                    "Unexpected Reflection file for $class.");
                $member = substr($file, strlen($vendor) + 1);
                self::check(in_array($member, $entries, true), "Class file missing from the archive: $class");
                $reflections[$class] = "vendor/$name/$member";
                if (is_subclass_of($class, ServiceProvider::class)) {
                    self::check($this->app->getProvider($class) !== null, "Provider discovery missed $class.");
                }
            }
            $origins[$name] = ['version' => $version, 'archive' => $archive, 'sha256' => $digest,
                'archive_members' => count($entries), 'classes' => $reflections];
        }

        return ['packages' => $origins, 'plugins' => $plugins];
    }

    public function tables(string $profile, array $tables, string $prefix): array
    {
        $expected = ['migrations', 'trf_spaces', 'trf_commands', 'trf_authority_heads', 'trf_plans', 'trf_features',
            'trf_plan_versions', 'trf_plan_terms', 'trf_assignments', 'trf_assignment_revisions', 'trf_overrides'];
        if (in_array($profile, ['core+sponsorship', 'runtime-all'], true)) {
            $expected[] = 'trf_coverages';
        }
        if (in_array($profile, ['core+quotas', 'runtime-all', 'external-meter'], true)) {
            array_push($expected, 'trf_meters', 'trf_pools', 'trf_pool_bindings', 'trf_pool_binding_pools', 'trf_consents',
                'trf_pool_balances', 'trf_grants', 'trf_grant_freezes', 'trf_binding_windows', 'trf_consent_windows',
                'trf_movements', 'trf_decision_snapshots', 'trf_reservations', 'trf_reservation_parts',
                'trf_stream_windows', 'trf_window_work', 'trf_usage_revisions', 'trf_usage_allocations',
                'trf_resolutions', 'trf_window_sources', 'trf_source_inputs', 'trf_source_attestations',
                'trf_outbox_sequences', 'trf_outbox', 'trf_window_manifests', 'trf_seat_allocations',
                'trf_gauge_samples', 'trf_window_series', 'trf_capacity_holds', 'trf_delivery_receipts');
        }
        $expected = array_map(static fn (string $table): string => $prefix.$table, $expected);
        sort($expected);
        sort($tables);
        self::check($expected === $tables, 'Unexpected migration tables: '.json_encode(['missing' => array_values(array_diff($expected, $tables)),
            'additional' => array_values(array_diff($tables, $expected))], JSON_THROW_ON_ERROR));

        return $tables;
    }

    public function candidate(): array
    {
        return ['commit' => $this->feed['candidate']['commit'], 'index_sha256' => hash_file('sha256', "$this->candidate/packages.json")];
    }

    private function assertArchiveContents(string $path, string $vendor): array
    {
        $archive = new ZipArchive;
        self::check($archive->open($path, ZipArchive::CHECKCONS) === true, "Cannot open $path.");
        $entries = [];
        for ($i = 0; $i < $archive->numFiles; $i++) {
            $entry = $archive->getNameIndex($i);
            self::check(str_starts_with($entry, 'tariffler/'), "Unexpected ZIP path: $entry.");
            $member = substr($entry, strlen('tariffler/'));
            $installed = "$vendor/$member";
            $bytes = $archive->getFromIndex($i);
            self::check($bytes !== false && realpath($installed) === $installed && is_file($installed)
                && hash('sha256', $bytes) === hash_file('sha256', $installed), "Installed file differs from candidate: $installed.");
            $entries[] = $member;
        }
        $archive->close();
        $files = [];
        $directory = new RecursiveDirectoryIterator($vendor, FilesystemIterator::SKIP_DOTS);
        foreach (new RecursiveIteratorIterator($directory) as $file) {
            $files[] = substr($file->getPathname(), strlen($vendor) + 1);
        }
        sort($files);
        sort($entries);
        self::check($files === $entries, "Unexpected installed archive contents in $vendor.");

        return $entries;
    }

    public static function check(bool $condition, string $message): void
    {
        if (! $condition) {
            throw new RuntimeException($message);
        }
    }
}

final class ConsumerErrors extends HandleExceptions
{
    public function handleError($level, $message, $file = '', $line = 0): bool
    {
        if ((error_reporting() & $level) !== 0) {
            throw new ErrorException($message, 0, $level, $file, $line);
        }

        return false;
    }

    public function handleException(Throwable $error): never
    {
        fwrite(STDERR, (string) $error.PHP_EOL);
        exit(1);
    }
}
