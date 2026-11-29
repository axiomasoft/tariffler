<?php

declare(strict_types=1);

namespace Tariffler\Sponsorship\Coverage;

use Tariffler\Core\Data\AuthorityEvidence;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;

/** The authority and subject scope the host must prove for this particular edge. */
final readonly class CoverageRelationship
{
    public function __construct(
        public Ref $authority,
        public Ref $stream,
        public Ref $subject,
    ) {}

    public static function key(AuthorityEvidence $evidence): string
    {
        return self::encode($evidence->authorityRef, $evidence->streamScopeRef, $evidence->subjectScopeRef);
    }

    public function storageKey(): string
    {
        return self::encode($this->authority, $this->stream, $this->subject);
    }

    private static function encode(Ref $authority, Ref $stream, Ref $subject): string
    {
        return CanonicalJson::encode([$authority, $stream, $subject]);
    }
}
