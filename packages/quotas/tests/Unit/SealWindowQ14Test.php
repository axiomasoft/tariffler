<?php

declare(strict_types=1);

namespace Tariffler\Quotas\Tests\Unit;

use PHPUnit\Framework\TestCase;
use stdClass;
use Tariffler\Core\Catalog\CatalogRejection;
use Tariffler\Core\Data\CanonicalJson;
use Tariffler\Core\Data\Ref;
use Tariffler\Quotas\Data\WindowManifest;
use Tariffler\Quotas\Data\WindowSealResult;
use Tariffler\Quotas\Delivery\DeliveryDigest;
use Tariffler\Quotas\Storage\StreamStore;

final class SealWindowQ14Test extends TestCase
{
    public function test_delivery_digest_detects_missing_position_2_and_recovers_on_restore(): void
    {
        $d1 = hash('sha256', 'input-1');
        $d2 = hash('sha256', 'input-2');
        $d3 = hash('sha256', 'input-3');

        $attested = DeliveryDigest::pairs([['1', $d1], ['2', $d2], ['3', $d3]]);
        $withGap = DeliveryDigest::pairs([['1', $d1], ['3', $d3]]);
        $wrongOrder = DeliveryDigest::pairs([['1', $d1], ['3', $d3], ['2', $d2]]);
        $wrongDigest = DeliveryDigest::pairs([['1', $d1], ['2', hash('sha256', 'tampered-2')], ['3', $d3]]);

        self::assertNotSame($attested, $withGap);
        self::assertNotSame($attested, $wrongOrder);
        self::assertNotSame($attested, $wrongDigest);
        self::assertSame($attested, DeliveryDigest::pairs([['1', $d1], ['2', $d2], ['3', $d3]]));

        // Empty window digest is deterministic and matches SHA-256 of canonical "[]".
        self::assertSame(hash('sha256', '[]'), DeliveryDigest::pairs([]));

        // Large 64-bit decimal-string sequence stays exact without float loss.
        $bigSeq = '9007199254740993';
        $bigDigest = DeliveryDigest::pairs([[$bigSeq, $d1]]);
        self::assertSame(hash('sha256', CanonicalJson::encode([[$bigSeq, $d1]])), $bigDigest);
    }

    public function test_window_manifest_distinguishes_empty_covered_and_reverse_to_zero_and_links_generations(): void
    {
        $space = '00000000-0000-4000-8000-0000000000AA';
        $window = '00000000-0000-4000-8000-0000000000BB';
        $emptyDigest = DeliveryDigest::pairs([]);

        $emptyPayload = CanonicalJson::encode((object) [
            'bills_count' => '0',
            'generation' => 1,
            'input_count' => '0',
            'out_through' => '0',
            'prior_digest' => null,
            'zero_billable' => true,
        ]);
        $empty = new WindowManifest(
            $space,
            $window,
            1,
            null,
            true,
            '0',
            '0',
            $emptyDigest,
            $emptyPayload,
            hash('sha256', $emptyPayload),
        );

        $coveredPayload = CanonicalJson::encode((object) [
            'bills_count' => '0',
            'generation' => 1,
            'input_count' => '1',
            'out_through' => '0',
            'prior_digest' => null,
            'zero_billable' => true,
        ]);
        $covered = new WindowManifest(
            $space,
            $window,
            1,
            null,
            true,
            '0',
            '0',
            $emptyDigest,
            $coveredPayload,
            hash('sha256', $coveredPayload),
        );

        $reversedPayload = CanonicalJson::encode((object) [
            'bills_count' => '1',
            'generation' => 2,
            'input_count' => '2',
            'out_through' => '2',
            'prior_digest' => $covered->digest,
            'zero_billable' => false,
        ]);
        $reversed = new WindowManifest(
            $space,
            $window,
            2,
            $covered->digest,
            false,
            '1',
            '2',
            DeliveryDigest::pairs([['line-1', hash('sha256', 'rev2-zero')]]),
            $reversedPayload,
            hash('sha256', $reversedPayload),
        );

        // UUIDs are normalized to lowercase.
        self::assertSame(strtolower($space), $empty->spaceId);
        self::assertSame(strtolower($window), $empty->windowId);

        // Empty vs covered both have zeroBillable=true, outThrough=0, but distinct payloads/digests (input_count 0 vs 1).
        self::assertTrue($empty->zeroBillable);
        self::assertTrue($covered->zeroBillable);
        self::assertNotSame($empty->digest, $covered->digest);

        // Reverse-to-zero has zeroBillable=false, billsCount=1, outThrough=2, and links priorDigest to g1.
        self::assertFalse($reversed->zeroBillable);
        self::assertSame('1', $reversed->billsCount);
        self::assertSame('2', $reversed->outThrough);
        self::assertSame(2, $reversed->generation);
        self::assertSame($covered->digest, $reversed->priorDigest);
    }

    public function test_seal_result_and_required_source_validation_fail_closed(): void
    {
        $gap = new WindowSealResult(reason: 'source_input_gap', partition: 'worker/period');
        self::assertNull($gap->manifest);
        self::assertSame('source_input_gap', $gap->reason);
        self::assertSame('worker/period', $gap->partition);

        $source = new Ref('test', 'source', 'worker');
        $other = new Ref('test', 'source', 'other');
        $encoded = CanonicalJson::encode((object) ['worker/period' => $source]);

        $parsed = StreamStore::requiredInputs($encoded);
        self::assertArrayHasKey('worker/period', $parsed);
        self::assertSame($source->key(), $parsed['worker/period']->key());

        /** @var stdClass&object{id: string, space_id: string, export_partition: string, period_ref: string, starts_at: string, ends_at: string, status: string, generation: int, sealed_out_through: ?numeric-string, required_inputs: string, input_watermark_at: ?string, dirty: bool, series_revision_digest: ?string, seller_ref: ?string, environment: ?string, billium_source_ref: ?string} $window */
        $window = (object) [
            'id' => '00000000-0000-4000-8000-000000000001',
            'space_id' => '00000000-0000-4000-8000-000000000002',
            'export_partition' => 'M1',
            'period_ref' => '2026-11',
            'starts_at' => '2026-11-01T00:00:00.000000Z',
            'ends_at' => '2026-12-01T00:00:00.000000Z',
            'status' => 'open',
            'generation' => 1,
            'sealed_out_through' => null,
            'required_inputs' => $encoded,
            'input_watermark_at' => null,
            'dirty' => false,
            'series_revision_digest' => null,
            'seller_ref' => null,
            'environment' => null,
            'billium_source_ref' => null,
        ];

        StreamStore::requireSource($window, 'worker/period', $source);

        $this->expectException(CatalogRejection::class);
        $this->expectExceptionMessage('unknown_input_source');
        StreamStore::requireSource($window, 'worker/period', $other);
    }
}
