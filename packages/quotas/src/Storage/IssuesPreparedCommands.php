<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Storage;

use LogicException;
use WeakMap;

/** @internal */
trait IssuesPreparedCommands
{
    /** @var WeakMap<object, string> */
    private readonly WeakMap $issued;

    /**
     * @template T of object
     *
     * @param  T  $command
     * @return T
     */
    private function issue(object $command): object
    {
        // Readonly DTOs can contain nested JSON objects from a fact or a billing adapter.
        $this->issued[$command] = hash('sha256', serialize($command));

        return $command;
    }

    private function requireIssued(object $command): void
    {
        if (! isset($this->issued[$command]) || ! hash_equals($this->issued[$command], hash('sha256', serialize($command)))) {
            throw new LogicException('The command must be prepared by this service instance.');
        }
    }
}
