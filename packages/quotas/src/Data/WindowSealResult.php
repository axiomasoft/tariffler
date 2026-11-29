<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

final readonly class WindowSealResult
{
    public function __construct(
        public ?WindowManifest $manifest = null,
        public ?string $reason = null,
        public ?string $partition = null,
    ) {}
}
