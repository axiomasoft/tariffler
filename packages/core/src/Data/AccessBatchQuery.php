<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use DateTimeImmutable;
use InvalidArgumentException;

final readonly class AccessBatchQuery
{
    public ?string $serviceContext;

    public ?string $coveragePath;

    /** @var non-empty-list<string> */
    public array $featureKeys;

    /** @param array<array-key,mixed> $featureKeys */
    public function __construct(
        public Ref $space,
        public Ref $actor,
        public Ref $beneficiary,
        array $featureKeys,
        ?string $serviceContext = null,
        public ?DateTimeImmutable $effectiveAt = null,
        public ?DateTimeImmutable $knownAt = null,
        public ?int $knownEpoch = null,
        public ?Ref $viewer = null,
        public ?Ref $seller = null,
        public ?string $environment = null,
        ?string $coveragePath = null,
    ) {
        if ($featureKeys === [] || ! array_is_list($featureKeys) || $serviceContext === '' || $environment === ''
            || ($knownEpoch !== null && ($knownEpoch < 0 || $knownAt !== null))) {
            throw new InvalidArgumentException('Invalid access query or knowledge position.');
        }
        $keys = [];
        foreach ($featureKeys as $key) {
            if (! is_string($key) || $key === '') {
                throw new InvalidArgumentException('Batch feature keys must be non-empty strings.');
            }
            $keys[] = $key;
        }
        $this->featureKeys = $keys;
        $this->serviceContext = Ref::normalizeId($serviceContext);
        $this->coveragePath = $coveragePath === null ? null : CoveragePath::validate($coveragePath);
    }
}
