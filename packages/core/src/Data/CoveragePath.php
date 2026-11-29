<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

final class CoveragePath
{
    private const string LABEL_PATTERN = '/\A[a-zA-Z0-9_]+(?:\.[a-zA-Z0-9_]+)*\z/';

    public static function validate(string $path): string
    {
        if (preg_match(self::LABEL_PATTERN, $path) !== 1) {
            throw new InvalidArgumentException('Coverage path must be a non-empty ltree-compatible dot path.');
        }

        return $path;
    }

    /** @return list<string> Ordered from root ancestor to leaf path. */
    public static function ancestors(string $path): array
    {
        $segments = explode('.', self::validate($path));
        $ancestors = [];
        $current = '';
        foreach ($segments as $segment) {
            $current = $current === '' ? $segment : $current.'.'.$segment;
            $ancestors[] = $current;
        }

        return $ancestors;
    }

    public static function matches(string $ancestorOrExact, string $path): bool
    {
        $prefix = self::validate($ancestorOrExact);
        $target = self::validate($path);

        return $target === $prefix || str_starts_with($target, $prefix.'.');
    }
}
