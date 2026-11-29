<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Data;

use DateTimeImmutable;
use InvalidArgumentException;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Core\Storage\CatalogStore;
use Tariffler\Quotas\Enums\GaugeSampleState;
use Tariffler\Quotas\Funding\MinorUnits;

final readonly class GaugeSample
{
    public string $sampleKey;

    /** @var numeric-string|null */
    public ?string $byteLevel;

    public SourcePosition $position;

    public function __construct(
        public Ref $series,
        string $sampleKey,
        public int $revision,
        public DateTimeImmutable $eventAt,
        public GaugeSampleState $state,
        ?string $byteLevel,
        string $inputWindow,
        string $inputPartition,
        string $sourceSeq,
        public ?string $predecessorDigest = null,
        public ?Ref $correction = null,
    ) {
        if ($sampleKey === '' || $revision < 1 || ($revision === 1) !== ($predecessorDigest === null)
            || ($predecessorDigest !== null && preg_match('/^[0-9a-f]{64}$/D', $predecessorDigest) !== 1)
            || ($state === GaugeSampleState::Active) !== ($byteLevel !== null)
            || ($revision === 1 && $state === GaugeSampleState::Retracted)) {
            throw new InvalidArgumentException('Invalid gauge revision, predecessor or byte level.');
        }
        $this->sampleKey = Ref::normalizeId($sampleKey);
        $this->byteLevel = $byteLevel === null ? null : MinorUnits::validate($byteLevel);
        $this->position = new SourcePosition($inputWindow, $inputPartition, $sourceSeq, CanonicalJson::commandDigest([
            'series' => $series, 'sample_key' => $this->sampleKey, 'revision' => (string) $revision,
            'event_at' => CatalogStore::timestamp($eventAt), 'state' => $state->value, 'byte_level' => $this->byteLevel,
            'input_window' => Ref::normalizeId($inputWindow), 'input_partition' => Ref::normalizeId($inputPartition),
            'source_seq' => $sourceSeq, 'predecessor_digest' => $predecessorDigest, 'correction_ref' => $correction,
        ]));
    }
}
