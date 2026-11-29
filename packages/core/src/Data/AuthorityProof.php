<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;

final readonly class AuthorityProof
{
    public ?string $operationKey;

    /** @var list<AuthorityEvidence> */
    public array $evidences;

    /** @param array<array-key, mixed> $evidences */
    public function __construct(
        public string $action,
        public Ref $actor,
        public Ref $beneficiary,
        public ?string $context,
        ?string $operationKey,
        array $evidences,
    ) {
        $validated = [];
        foreach ($evidences as $evidence) {
            if (! $evidence instanceof AuthorityEvidence) {
                throw new InvalidArgumentException('Authority proofs require typed evidence.');
            }
            $validated[] = $evidence;
        }
        $this->evidences = $validated;
        $this->operationKey = Ref::normalizeId($operationKey);
    }
}
