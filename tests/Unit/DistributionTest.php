<?php

declare(strict_types=1);

namespace Tariffler\Tests\Unit;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DistributionTest extends TestCase
{
    public function test_missing_feed_fails_before_installation(): void
    {
        $root = dirname(__DIR__, 2);
        $process = new Process([PHP_BINARY, "$root/scripts/localize-feed.php", __DIR__, sys_get_temp_dir().'/unused-tariffler-feed.json']);

        self::assertNotSame(0, $process->run());
        self::assertStringContainsString('Missing Composer index in candidate', $process->getErrorOutput());
    }
}
