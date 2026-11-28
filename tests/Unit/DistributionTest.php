<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use Illuminate\Filesystem\Filesystem;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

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
