<?php

declare(strict_types=1);

namespace Tariffler\Core\Storage;

use LogicException;
use Packman\Plugins\Contracts\Contributions\Extensions;

final readonly class HandlerRegistry
{
    public function __construct(private Extensions $extensions) {}

    /**
     * @template T of object
     *
     * @param  class-string<T>  $slotContract
     * @return T
     */
    public function resolve(string $slotContract, string $handlerId, string $version): object
    {
        $handler = $this->extensions->handler($slotContract, $handlerId.'@'.$version);

        if (! $handler instanceof $slotContract) {
            throw new LogicException('Packman handler does not implement its declared slot.');
        }

        return $handler;
    }
}
