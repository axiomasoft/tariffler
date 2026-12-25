<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Catalog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\LegacySlotRecordReader;
use Tariffler\Core\Catalog\SlotRegistry;

final class LegacySlotRecordReaderTest extends TestCase
{
    public function test_same_fields_without_product_code_accept_only_confirmed_legacy_source(): void
    {
        $rawBytes = '{"slots":["conf:warehouse","conf:trade_warehouse","app:accounting"]}';
        $rawSha = hash('sha256', $rawBytes);

        // Confirmed legacy accounting origin resolves to aifina@v1 and preserves exact raw bytes.
        $legacy = LegacySlotRecordReader::readJson(
            $rawBytes,
            source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
        );
        self::assertSame('aifina', $legacy['product_code']);
        self::assertSame('v1', $legacy['profile_version']);
        self::assertSame(['app:accounting', 'conf:trade_warehouse'], $legacy['normalized_slots']);
        self::assertTrue($legacy['used_legacy_origin']);
        self::assertSame($rawBytes, $legacy['raw_bytes']);
        self::assertSame($rawSha, $legacy['raw_sha256']);

        // Same exact payload from unknown source MUST fail closed (no fallback to aifina).
        try {
            LegacySlotRecordReader::readJson($rawBytes, source: 'unknown_import');
            self::fail('Expected unconfirmed source to fail closed.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Missing product_code for unconfirmed source [unknown_import].', $e->getMessage());
        }

        // Same exact payload with null source MUST fail closed.
        try {
            LegacySlotRecordReader::readJson($rawBytes, source: null);
            self::fail('Expected null source to fail closed.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Missing product_code for unconfirmed source [null].', $e->getMessage());
        }

        // Same exact payload treated as a new record MUST fail closed even with a legacy source hint.
        try {
            LegacySlotRecordReader::readJson(
                $rawBytes,
                source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
                isNewRecord: true,
            );
            self::fail('Expected new record without product_code to fail closed.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('New catalog record requires an explicit product_code.', $e->getMessage());
        }

        // Same exact payload with source = new_record MUST fail closed.
        try {
            LegacySlotRecordReader::readJson($rawBytes, source: LegacySlotRecordReader::SOURCE_NEW_RECORD);
            self::fail('Expected new_record source without product_code to fail closed.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('New catalog record requires an explicit product_code.', $e->getMessage());
        }
    }

    public function test_foreign_product_code_and_unknown_product_do_not_select_aifina(): void
    {
        // Foreign product_code airesto with accounting slot MUST be rejected even with legacy accounting origin.
        $foreign = [
            'product_code' => 'airesto',
            'active_slots' => ['app:accounting'],
        ];
        try {
            LegacySlotRecordReader::read(
                $foreign,
                source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
            );
            self::fail('Expected airesto record with app:accounting to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Unregistered slot identifier [app:accounting].', $e->getMessage());
        }

        // Unknown product_code MUST be rejected, never selecting aifina.
        try {
            LegacySlotRecordReader::read(
                ['product_code' => 'unknown', 'active_slots' => ['app:accounting']],
                source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
            );
            self::fail('Expected unknown product_code to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Unknown slot product [unknown].', $e->getMessage());
        }

        // Valid airesto record from confirmed legacy resto origin without product_code.
        $resto = LegacySlotRecordReader::read(
            ['slots' => ['mod:resto_orders', 'app:resto_core']],
            source: LegacySlotRecordReader::SOURCE_LEGACY_RESTO_V1,
        );
        self::assertSame('airesto', $resto['product_code']);
        self::assertSame(['app:resto_core', 'mod:resto_orders'], $resto['normalized_slots']);
        self::assertTrue($resto['used_legacy_origin']);

        // Dynamic extension in airesto legacy record is rejected.
        try {
            LegacySlotRecordReader::read(
                ['slots' => ['app:resto_core', 'reghub:plg_demo']],
                source: LegacySlotRecordReader::SOURCE_LEGACY_RESTO_V1,
            );
            self::fail('Expected dynamic extension in airesto to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Dynamic extension slot [reghub:plg_demo] is not supported by profile [airesto@v1].', $e->getMessage());
        }
    }

    /** @return iterable<string, array{array<string, mixed>, ?string, bool, string}> */
    public static function invalidRecords(): iterable
    {
        yield 'null product_code' => [
            ['product_code' => null, 'slots' => ['app:accounting']],
            LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
            false,
            'Record product_code must be a non-empty string.',
        ];
        yield 'empty product_code' => [
            ['product_code' => '   ', 'slots' => ['app:accounting']],
            LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
            false,
            'Record product_code must be a non-empty string.',
        ];
        yield 'non-string product_code' => [
            ['product_code' => 42, 'slots' => ['app:accounting']],
            null,
            false,
            'Record product_code must be a non-empty string.',
        ];
        yield 'unknown profile_version' => [
            ['product_code' => 'aifina', 'profile_version' => 'v99', 'slots' => ['app:accounting']],
            null,
            true,
            'Unknown slot profile version [v99] for product [aifina].',
        ];
        yield 'both active_slots and slots' => [
            ['product_code' => 'aifina', 'active_slots' => ['app:accounting'], 'slots' => ['app:accounting']],
            null,
            true,
            'Catalog record must not declare both active_slots and slots.',
        ];
        yield 'missing slots' => [
            ['product_code' => 'aifina'],
            null,
            true,
            'Catalog record requires active_slots or slots.',
        ];
    }

    #[DataProvider('invalidRecords')]
    public function test_rejects_malformed_or_ambiguous_records(
        array $record,
        ?string $source,
        bool $isNewRecord,
        string $expectedMessage,
    ): void {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^'.preg_quote($expectedMessage, '/').'$/D');
        LegacySlotRecordReader::read($record, $source, $isNewRecord);
    }

    public function test_rollback_preserves_original_bytes_and_matches_legacy_slot_registry(): void
    {
        $rawBytes = '{"slots":["conf:warehouse","conf:trade_warehouse"]}';
        $input = json_decode($rawBytes, true, flags: JSON_THROW_ON_ERROR);
        $inputCopy = $input;

        $read = LegacySlotRecordReader::readJson(
            $rawBytes,
            source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
        );
        self::assertSame($rawBytes, $read['raw_bytes']);
        self::assertSame(
            SlotRegistry::normalizeActiveSlots($input['slots']),
            $read['normalized_slots'],
        );

        LegacySlotRecordReader::read($input, source: LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1);
        self::assertSame($inputCopy, $input);
        self::assertSame(
            [
                LegacySlotRecordReader::SOURCE_LEGACY_ACCOUNTING_V1,
                LegacySlotRecordReader::SOURCE_LEGACY_RESTO_V1,
            ],
            LegacySlotRecordReader::confirmedLegacySources(),
        );
    }
}
