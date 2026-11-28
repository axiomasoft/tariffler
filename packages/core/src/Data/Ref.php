<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

final readonly class Ref
{
    public function __construct(
        public string $namespace,
        public string $type,
        public string $externalId,
    ) {
        foreach ([$namespace, $type, $externalId] as $part) {
            if ($part === '' || str_contains($part, "\0") || preg_match('//u', $part) !== 1) {
                throw new InvalidArgumentException('Ref parts must be nonempty UTF-8 strings without NUL.');
            }
        }
    }

    /** @internal */
    public function key(): string
    {
        return CanonicalJson::encode($this);
    }
}
