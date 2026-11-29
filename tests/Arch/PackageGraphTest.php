<?php

declare(strict_types=1);

namespace Tariffler\Tests\Arch;

use PHPUnit\Framework\TestCase;
use RecursiveDirectoryIterator;
use RecursiveIteratorIterator;
use SplFileInfo;

abstract class PackageGraphTest extends TestCase
{
    public function test_core_sources_do_not_reference_optional_package_namespaces(): void
    {
        $source = dirname(__DIR__, 2).'/packages/core/src';
        $forbidden = ['tariffler\\quotas', 'tariffler\\sponsorship', 'billium', 'filament', 'aicore'];
        $files = new RecursiveIteratorIterator(new RecursiveDirectoryIterator($source));
        foreach ($files as $file) {
            if (! $file instanceof SplFileInfo || $file->getExtension() !== 'php') {
                continue;
            }

            $contents = file_get_contents($file->getPathname());
            self::assertIsString($contents);
            foreach (token_get_all($contents) as $token) {
                if (is_array($token) && in_array($token[0], [T_NAME_QUALIFIED, T_NAME_FULLY_QUALIFIED], true)) {
                    $name = strtolower(ltrim($token[1], '\\'));
                    foreach ($forbidden as $namespace) {
                        self::assertFalse(str_starts_with($name, $namespace.'\\') || $name === $namespace, $file->getPathname());
                    }
                }
            }
        }
    }
}
