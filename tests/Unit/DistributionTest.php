<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\Attributes\TestWith;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;
use ZipArchive;

final class DistributionTest extends TestCase
{
    private string $workspace;

    protected function setUp(): void
    {
        parent::setUp();

        $this->workspace = sys_get_temp_dir().'/tariffler-dist-'.bin2hex(random_bytes(8));
        (new Filesystem)->ensureDirectoryExists($this->workspace);
    }

    protected function tearDown(): void
    {
        (new Filesystem)->deleteDirectory($this->workspace);

        parent::tearDown();
    }

    public function test_missing_feed_fails_before_installation(): void
    {
        $process = $this->verifyDist($this->workspace);

        self::assertNotSame(0, $process->run());
        self::assertStringContainsString('Missing Composer index in candidate', $process->getErrorOutput());
    }

    public function test_original_feed_resolves_the_archive_after_relocation(): void
    {
        $dist = $this->buildDist();
        $moved = "$this->workspace/moved dist";
        self::assertTrue(rename($dist, $moved));

        $index = "$moved/packages.json";
        $original = file_get_contents($index);
        self::assertIsString($original);
        $feed = json_decode($original, true, flags: JSON_THROW_ON_ERROR);
        $distribution = $feed['packages']['axiomasoft/tariffler']['0.1.0']['dist'];
        $archive = file_get_contents("$moved/tariffler-0.1.0.zip");
        self::assertIsString($archive);
        self::assertSame(hash('sha256', $archive), $distribution['shasum']);
        self::assertSame($archive, file_get_contents($distribution['url']));

        $process = $this->verifyDist($moved)->mustRun();
        self::assertSame($index, trim($process->getOutput()));
        self::assertSame($original, file_get_contents($index));
    }

    public function test_corrupted_candidate_archive_fails_even_with_an_intact_feed(): void
    {
        $dist = $this->buildDist();
        self::assertSame(0, file_put_contents("$dist/tariffler-0.1.0.zip", ''));

        $process = $this->verifyDist($dist);

        self::assertNotSame(0, $process->run());
        self::assertStringContainsString('Candidate archive checksum mismatch', $process->getErrorOutput());
    }

    public function test_core_declares_both_packman_dependency_floors_in_archive_and_feed(): void
    {
        $dist = $this->buildDist();
        $archive = new ZipArchive;
        self::assertTrue($archive->open("$dist/tariffler-0.1.0.zip"));
        $manifest = $archive->getFromName('tariffler/composer.json');
        $archive->close();
        self::assertIsString($manifest);
        $manifest = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);

        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manifest['require'], $feed['packages']['axiomasoft/tariffler']['0.1.0']['require']);
        self::assertSame('^0.1.2', $manifest['require']['axiomasoft/packman'] ?? null);
        self::assertSame('^0.1.2', $manifest['require']['axiomasoft/packman-plugins'] ?? null);
    }

    public function test_sponsorship_feed_pins_core_and_verifies_the_satellite_archive(): void
    {
        $dist = $this->buildDist();
        $core = 'axiomasoft/tariffler';
        $satellite = 'axiomasoft/tariffler-sponsorship';
        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR)['packages'];
        self::assertArrayNotHasKey($satellite, $feed[$core]['0.1.0']['require']);
        $dependencies = $feed[$satellite]['0.1.0']['require'];
        self::assertSame('0.1.0', $dependencies[$core]);
        self::assertSame('^0.1.2', $dependencies['axiomasoft/packman']);
        self::assertSame('^0.1.2', $dependencies['axiomasoft/packman-plugins']);
        self::assertArrayNotHasKey('axiomasoft/tariffler-quotas', $dependencies);

        self::assertSame(0, file_put_contents("$dist/tariffler-sponsorship-0.1.0.zip", ''));
        $process = $this->verifyDist($dist);
        self::assertNotSame(0, $process->run());
        self::assertStringContainsString('Candidate archive checksum mismatch', $process->getErrorOutput());
        self::assertStringContainsString('tariffler-sponsorship-0.1.0.zip', $process->getErrorOutput());
    }

    public function test_quotas_archive_has_direct_dependencies_and_is_verified_independently(): void
    {
        $dist = $this->buildDist();
        $path = "$dist/tariffler-quotas-0.1.0.zip";
        $archive = new ZipArchive;
        self::assertTrue($archive->open($path));
        $manifest = $archive->getFromName('tariffler/composer.json');
        $archive->close();
        self::assertIsString($manifest);
        $manifest = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manifest['require'], $feed['packages']['axiomasoft/tariffler-quotas']['0.1.0']['require']);
        self::assertSame('0.1.0', $manifest['require']['axiomasoft/tariffler']);
        self::assertSame('*', $manifest['require']['ext-bcmath']);
        self::assertSame('^0.1.2', $manifest['require']['axiomasoft/packman']);
        self::assertArrayNotHasKey('axiomasoft/tariffler-sponsorship', $manifest['require']);

        self::assertSame(0, file_put_contents($path, ''));
        $verify = $this->verifyDist($dist);
        self::assertNotSame(0, $verify->run());
        self::assertStringContainsString("Candidate archive checksum mismatch: $path", $verify->getErrorOutput());
    }

    public function test_missing_migration_fails_with_a_matching_zip_digest(): void
    {
        $dist = $this->buildDist();
        $path = "$dist/tariffler-0.1.0.zip";
        $migration = '2026_11_28_000001_create_trf_catalog_tables.php';
        $archive = new ZipArchive;
        self::assertTrue($archive->open($path));
        self::assertTrue($archive->deleteName("tariffler/database/migrations/$migration"));
        self::assertTrue($archive->close());
        $contents = file_get_contents($path);
        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        $feed['packages']['axiomasoft/tariffler']['0.1.0']['dist'] = [
            'type' => 'zip', 'url' => 'data:application/zip;base64,'.base64_encode($contents), 'shasum' => hash('sha256', $contents),
        ];
        file_put_contents("$dist/packages.json", json_encode($feed, JSON_THROW_ON_ERROR));

        $process = $this->verifyDist($dist);
        self::assertNotSame(0, $process->run());
        self::assertStringContainsString("Missing required migration in $path: $migration", $process->getErrorOutput());
    }

    public function test_matching_satellite_manifest_and_feed_still_require_exact_core_version(): void
    {
        $dist = $this->buildDist();
        $path = "$dist/tariffler-testkit-0.1.0.zip";
        $archive = new ZipArchive;
        self::assertTrue($archive->open($path));
        $manifest = json_decode($archive->getFromName('tariffler/composer.json'), true, flags: JSON_THROW_ON_ERROR);
        $manifest['require']['axiomasoft/tariffler'] = '^0.1.0';
        self::assertTrue($archive->addFromString('tariffler/composer.json', json_encode($manifest, JSON_THROW_ON_ERROR)));
        self::assertTrue($archive->close());
        $contents = file_get_contents($path);
        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        $feed['packages']['axiomasoft/tariffler-testkit']['0.1.0'] = $manifest + ['dist' => [
            'type' => 'zip', 'url' => 'data:application/zip;base64,'.base64_encode($contents), 'shasum' => hash('sha256', $contents),
        ]];
        file_put_contents("$dist/packages.json", json_encode($feed, JSON_THROW_ON_ERROR));

        $process = $this->verifyDist($dist);
        self::assertNotSame(0, $process->run());
        self::assertStringContainsString("Invalid archive manifest in $path", $process->getErrorOutput());
    }

    public function test_archive_is_reproducible_with_a_fixed_source_date_epoch(): void
    {
        $root = dirname(__DIR__, 2);
        foreach (['first' => 'Europe/Astrakhan', 'second' => 'America/New_York'] as $folder => $timezone) {
            (new Process(command: [PHP_BINARY, "$root/scripts/build-dist.php"], env: [
                'TARIFFLER_DIST' => "$this->workspace/$folder", 'SOURCE_DATE_EPOCH' => '1795910400', 'TZ' => $timezone,
            ]))->mustRun();
        }
        foreach (glob("$this->workspace/first/*") as $path) {
            self::assertFileEquals($path, "$this->workspace/second/".basename($path));
        }
        $archive = new ZipArchive;
        self::assertTrue($archive->open("$this->workspace/first/tariffler-0.1.0.zip"));
        $timestamp = new Process(command: [PHP_BINARY, '-r', '$a = new ZipArchive; $a->open($argv[1]); echo $a->statIndex(0)["mtime"];',
            "$this->workspace/first/tariffler-0.1.0.zip"], env: ['TZ' => 'UTC']);
        self::assertSame('1795910400', $timestamp->mustRun()->getOutput());
        self::assertTrue($archive->getExternalAttributesIndex(0, $system, $attributes));
        self::assertSame(ZipArchive::OPSYS_UNIX, $system);
        self::assertSame(0100644, $attributes >> 16);
        $archive->close();
    }

    public function test_external_composer_resolution_rejects_packman_0_1_1(): void
    {
        $dist = $this->buildDist();
        $index = $this->composerIndex($dist);
        $consumer = [
            'repositories' => [
                ['type' => 'composer', 'url' => $index],
                ['type' => 'package', 'package' => [
                    ['name' => 'axiomasoft/packman', 'version' => '0.1.1', 'type' => 'metapackage'],
                    ['name' => 'axiomasoft/packman', 'version' => '0.1.2', 'type' => 'metapackage'],
                    [
                        'name' => 'axiomasoft/packman-plugins',
                        'version' => '0.1.2',
                        'type' => 'metapackage',
                        'require' => ['axiomasoft/packman' => '^0.1.1'],
                    ],
                ]],
                ['packagist.org' => false],
            ],
            'provide' => [
                'illuminate/contracts' => '13.0.0',
                'illuminate/database' => '13.0.0',
                'illuminate/support' => '13.0.0',
            ],
            'config' => ['platform' => [
                'php' => PHP_VERSION,
                'ext-pdo' => PHP_VERSION,
                'ext-pdo_pgsql' => PHP_VERSION,
            ]],
        ];
        file_put_contents("$this->workspace/composer.json", json_encode($consumer, JSON_THROW_ON_ERROR));
        $process = new Process(
            command: [
                'composer', 'require', '--dry-run', '--no-interaction',
                'axiomasoft/tariffler:0.1.0', 'axiomasoft/packman-plugins:0.1.2', 'axiomasoft/packman:0.1.1',
            ],
            cwd: $this->workspace,
            env: [
                'COMPOSER' => 'composer.json',
                'COMPOSER_HOME' => "$this->workspace/composer-home",
                'COMPOSER_CACHE_DIR' => "$this->workspace/composer-cache",
                'COMPOSER_DISABLE_NETWORK' => '1',
            ],
        );

        self::assertSame(2, $process->run(), $process->getErrorOutput());
        self::assertStringContainsString('axiomasoft/tariffler 0.1.0 requires axiomasoft/packman ^0.1.2', $process->getErrorOutput());
    }

    public function test_relocated_archive_installs_cold_and_a_warm_cache_cannot_hide_tampering(): void
    {
        $dist = $this->buildDist();
        $moved = "$this->workspace/relocated feed";
        self::assertTrue(rename($dist, $moved));
        $index = $this->composerIndex($moved);
        $project = [
            'name' => 'example/cold-consumer',
            'repositories' => [
                ['type' => 'composer', 'url' => $index],
                ['packagist.org' => false],
            ],
            'require' => ['axiomasoft/tariffler' => '0.1.0'],
            'provide' => [
                'axiomasoft/packman' => '0.1.2', 'axiomasoft/packman-plugins' => '0.1.2',
                'illuminate/contracts' => '13.0.0', 'illuminate/database' => '13.0.0', 'illuminate/support' => '13.0.0',
            ],
        ];
        file_put_contents("$this->workspace/composer.json", json_encode($project, JSON_THROW_ON_ERROR));
        $cache = "$this->workspace/cache";
        (new Process(command: ['composer', 'install', '--no-dev', '--prefer-dist', '--no-interaction'], cwd: $this->workspace, env: [
            'COMPOSER' => 'composer.json', 'COMPOSER_HOME' => "$this->workspace/home", 'COMPOSER_CACHE_DIR' => $cache,
            'COMPOSER_DISABLE_NETWORK' => '1',
        ]))->mustRun();
        self::assertFileExists("$this->workspace/vendor/axiomasoft/tariffler/src/TarifflerServiceProvider.php");
        self::assertNotEmpty(glob("$cache/files/axiomasoft/tariffler/*.zip"));

        file_put_contents("$moved/tariffler-0.1.0.zip", 'tampered');
        $root = dirname(__DIR__, 2);
        $process = new Process(command: ['bash', "$root/scripts/consumer.sh", 'core'], cwd: $this->workspace, env: [
            'TARIFFLER_DIST' => $moved, 'COMPOSER_CACHE_DIR' => $cache,
        ]);
        self::assertNotSame(0, $process->run());
        self::assertStringContainsString('Candidate archive checksum mismatch', $process->getErrorOutput());
    }

    #[TestWith([100, 'curl error 28 while downloading package metadata', 2, 2])]
    #[TestWith([1, 'Failed to download league/uri-interfaces from dist: curl error 28 while downloading https://api.github.com/example: SSL connection timeout', 2, 2])]
    #[TestWith([1, 'Archive extraction failed', 1, 1])]
    public function test_consumer_retries_only_transport_failures(int $firstStatus, string $diagnostic, int $expectedStatus, int $attempts): void
    {
        $dist = $this->buildDist();
        $bin = "$this->workspace/bin";
        mkdir($bin);
        file_put_contents("$bin/composer", <<<'BASH'
            #!/usr/bin/env bash
            set -euo pipefail
            if [[ $1 == config ]]; then
                exit 0
            fi
            if [[ $1 != require ]]; then
                exit 70
            fi
            printf '%s\n' "$1" >>"$TARIFFLER_TEST_COMPOSER_CALLS"
            if [[ ! -f $COMPOSER_CACHE_DIR/downloaded ]]; then
                mkdir -p "$COMPOSER_CACHE_DIR"
                touch "$COMPOSER_CACHE_DIR/downloaded"
                printf '%s\n' "$TARIFFLER_TEST_COMPOSER_DIAGNOSTIC" >&2
                exit "$TARIFFLER_TEST_COMPOSER_STATUS"
            fi
            exit 2
            BASH);
        chmod("$bin/composer", 0755);

        $calls = "$this->workspace/composer-calls";
        $root = dirname(__DIR__, 2);
        $process = new Process(
            command: ['bash', "$root/scripts/consumer.sh"],
            cwd: $this->workspace,
            env: [
                'PATH' => $bin.PATH_SEPARATOR.getenv('PATH'),
                'TARIFFLER_DIST' => $dist,
                'TARIFFLER_TEST_COMPOSER_CALLS' => $calls,
                'TARIFFLER_TEST_COMPOSER_DIAGNOSTIC' => $diagnostic,
                'TARIFFLER_TEST_COMPOSER_STATUS' => (string) $firstStatus,
            ],
        );

        self::assertSame($expectedStatus, $process->run(), $process->getOutput().$process->getErrorOutput());
        self::assertSame(str_repeat("require\n", $attempts), file_get_contents($calls));
        self::assertStringContainsString($diagnostic, $process->getErrorOutput());
        self::assertStringContainsString("-> exit $firstStatus", $process->getErrorOutput());
        self::assertStringContainsString("-> exit $expectedStatus", $process->getErrorOutput());
    }

    private function buildDist(): string
    {
        $root = dirname(__DIR__, 2);
        $dist = "$this->workspace/dist";
        (new Process(command: [PHP_BINARY, "$root/scripts/build-dist.php"], env: ['TARIFFLER_DIST' => $dist]))->mustRun();

        return $dist;
    }

    private function verifyDist(string $dist): Process
    {
        $root = dirname(__DIR__, 2);

        return new Process(command: [PHP_BINARY, "$root/scripts/verify-dist.php", $dist], cwd: $this->workspace);
    }

    private function composerIndex(string $dist): string
    {
        $index = "$this->workspace/composer-packages.json";
        $root = dirname(__DIR__, 2);
        (new Process(command: [PHP_BINARY, "$root/scripts/verify-dist.php", $dist, $index], cwd: $this->workspace))->mustRun();

        return $index;
    }
}
