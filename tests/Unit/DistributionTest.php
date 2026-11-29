<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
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
        $manifest = $archive->getFromName('tariffler/packages/core/composer.json');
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
        $manifest = $archive->getFromName('tariffler/packages/quotas/composer.json');
        $archive->close();
        self::assertIsString($manifest);
        $manifest = json_decode($manifest, true, flags: JSON_THROW_ON_ERROR);
        $feed = json_decode(file_get_contents("$dist/packages.json"), true, flags: JSON_THROW_ON_ERROR);
        self::assertSame($manifest['require'], $feed['packages']['axiomasoft/tariffler-quotas']['0.1.0']['require']);
        self::assertSame('*', $manifest['require']['ext-bcmath']);
        self::assertSame('^0.1.2', $manifest['require']['axiomasoft/packman']);
        self::assertArrayNotHasKey('axiomasoft/tariffler-sponsorship', $manifest['require']);

        self::assertSame(0, file_put_contents($path, ''));
        $verify = $this->verifyDist($dist);
        self::assertNotSame(0, $verify->run());
        self::assertStringContainsString("Candidate archive checksum mismatch: $path", $verify->getErrorOutput());
    }

    public function test_external_composer_resolution_rejects_packman_0_1_1(): void
    {
        $dist = $this->buildDist();
        $consumer = [
            'repositories' => [
                ['type' => 'composer', 'url' => "$dist/packages.json"],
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

    public function test_consumer_retries_transport_failure_and_stops_on_dependency_conflict(): void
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
                exit 100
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
            ],
        );

        self::assertSame(2, $process->run(), $process->getOutput().$process->getErrorOutput());
        self::assertSame("require\nrequire\n", file_get_contents($calls));
        self::assertStringContainsString('-> exit 100', $process->getOutput());
        self::assertStringContainsString('-> exit 2', $process->getOutput());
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
}
