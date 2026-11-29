<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use InvalidArgumentException;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Funding\MinorUnits;
use Tariffler\Quotas\Storage\UsageStore;

final readonly class SourcePosition
{
    public string $windowId;

    public string $partition;

    /** @var numeric-string */
    public string $sequence;

    public function __construct(string $windowId, string $partition, string $sequence, public string $digest)
    {
        $this->windowId = UsageStore::uuid($windowId);
        $this->partition = Ref::normalizeId($partition);
        $this->sequence = MinorUnits::validate($sequence);
        if ($partition === '' || $sequence === '0' || preg_match('/^[0-9a-f]{64}$/D', $digest) !== 1) {
            throw new InvalidArgumentException('A source input requires a partition, positive sequence and SHA-256 digest.');
        }
    }

    /** @return array{window_id: string, partition: string, sequence: numeric-string, digest: string} */
    public function input(): array
    {
        return ['window_id' => $this->windowId, 'partition' => $this->partition, 'sequence' => $this->sequence, 'digest' => $this->digest];
    }
}
