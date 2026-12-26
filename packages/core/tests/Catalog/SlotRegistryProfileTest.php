<?php

declare(strict_types=1);

namespace Tariffler\Core\Tests\Catalog;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tariffler\Core\Catalog\SlotRegistry;

final class SlotRegistryProfileTest extends TestCase
{
    public function test_profile_switching_aifina_airesto_aifina_is_isolated_and_identical(): void
    {
        $first = SlotRegistry::forProfile('aifina', 'v1');
        $firstSnapshot = $first->toArray();

        $airesto = SlotRegistry::forProfile('airesto', 'v1');
        $airestoSnapshot = $airesto->toArray();

        $last = SlotRegistry::forProfile('aifina', 'v1');
        $lastSnapshot = $last->toArray();

        self::assertSame($firstSnapshot, $lastSnapshot);
        self::assertSame('slot-profile.v1', $firstSnapshot['contract_version']);
        self::assertSame('aifina@v1', $first->profileId());
        self::assertSame('airesto@v1', $airesto->profileId());
        self::assertSame(SlotRegistry::SLOT_APP_ACCOUNTING, $first->coreSlot);
        self::assertSame(SlotRegistry::SLOT_APP_RESTO_CORE, $airesto->coreSlot);
        self::assertCount(13, $first->keys);
        self::assertCount(7, $airesto->keys);
        self::assertTrue($first->supportsDynamicExtensions);
        self::assertFalse($airesto->supportsDynamicExtensions);
        self::assertSame(['v1'], SlotRegistry::profileVersions('aifina'));
        self::assertSame(['v1'], SlotRegistry::profileVersions('airesto'));
        self::assertSame([], $airestoSnapshot['aliases']);
        self::assertSame(
            [
                'conf:holding_ifrs' => 'conf:holding_vgo',
                'conf:sellers' => 'conf:marketplace_sellers',
                'conf:warehouse' => 'conf:trade_warehouse',
            ],
            $firstSnapshot['aliases'],
        );
    }

    public function test_j2_warehouse_alias_deduplication_only_in_allowed_profile(): void
    {
        $aifina = SlotRegistry::forProfile('aifina', 'v1');
        $airesto = SlotRegistry::forProfile('airesto', 'v1');

        self::assertSame(
            ['conf:trade_warehouse'],
            $aifina->normalize(['conf:warehouse', 'conf:trade_warehouse']),
        );
        self::assertSame(
            ['app:accounting', 'conf:trade_warehouse'],
            SlotRegistry::normalizeActiveSlots(['conf:warehouse', 'app:accounting', 'conf:trade_warehouse']),
        );

        try {
            $airesto->normalize(['conf:warehouse']);
            self::fail('Expected Airesto to reject conf:warehouse.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Unregistered slot identifier [conf:warehouse].', $e->getMessage());
        }

        try {
            $airesto->normalize(['app:accounting']);
            self::fail('Expected Airesto to reject app:accounting.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Unregistered slot identifier [app:accounting].', $e->getMessage());
        }
    }

    public function test_dynamic_extension_respects_profile_capability_and_flag(): void
    {
        $aifina = SlotRegistry::forProfile('aifina', 'v1');
        $aifinaBefore = $aifina->toArray();
        $airesto = SlotRegistry::forProfile('airesto', 'v1');
        $airestoBefore = $airesto->toArray();

        self::assertTrue($aifina->allowsDynamicExtension('reghub:plg_demo'));
        self::assertFalse($airesto->allowsDynamicExtension('reghub:plg_demo'));
        self::assertSame(['reghub:plg_demo'], $aifina->normalize(['reghub:plg_demo']));

        try {
            $aifina->normalize(['reghub:plg_demo'], allowDynamicExtensions: false);
            self::fail('Expected disabled dynamic extension to be rejected on aifina.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Dynamic extension slot [reghub:plg_demo] is disabled for profile [aifina@v1].', $e->getMessage());
        }

        try {
            $airesto->normalize(['reghub:plg_demo'], allowDynamicExtensions: true);
            self::fail('Expected unsupported dynamic extension to be rejected on airesto.');
        } catch (InvalidArgumentException $e) {
            self::assertSame('Dynamic extension slot [reghub:plg_demo] is not supported by profile [airesto@v1].', $e->getMessage());
        }

        self::assertSame($aifinaBefore, $aifina->toArray());
        self::assertSame($airestoBefore, $airesto->toArray());
    }

    /** @return iterable<string, array{string, string, string}> */
    public static function unknownProductsAndVersions(): iterable
    {
        yield 'empty product' => ['', 'v1', 'Unknown slot product [].'];
        yield 'unknown product' => ['unknown', 'v1', 'Unknown slot product [unknown].'];
        yield 'padded product' => [' aifina ', 'v1', 'Unknown slot product [ aifina ].'];
        yield 'edufy not registered' => ['edufy', 'v1', 'Unknown slot product [edufy].'];
        yield 'missing version on aifina' => ['aifina', 'v2', 'Unknown slot profile version [v2] for product [aifina].'];
        yield 'empty version on airesto' => ['airesto', '', 'Unknown slot profile version [] for product [airesto].'];
    }

    #[DataProvider('unknownProductsAndVersions')]
    public function test_unknown_product_or_version_fails_closed(string $product, string $version, string $expectedMessage): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessageMatches('/^'.preg_quote($expectedMessage, '/').'$/D');
        SlotRegistry::forProfile($product, $version);
    }

    public function test_for_product_never_falls_back_to_aifina(): void
    {
        $this->expectException(InvalidArgumentException::class);
        $this->expectExceptionMessage('Unknown slot product [missing].');
        SlotRegistry::forProduct('missing');
    }

    public function test_alias_conflict_is_rejected_without_mutating_profile(): void
    {
        $aifina = SlotRegistry::forProfile('aifina', 'v1');
        $before = $aifina->toArray();

        try {
            $aifina->withAlias('conf:warehouse', SlotRegistry::SLOT_CONF_MARKETPLACE_SELLERS);
            self::fail('Expected conflicting alias remap to be rejected.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Conflicting alias [conf:warehouse]', $e->getMessage());
        }

        // Rejected pair leaves the original profile intact.
        self::assertSame($before, $aifina->toArray());
        self::assertSame(SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE, $aifina->lookup('conf:warehouse'));

        // Same canonical target is idempotent and returns an equal immutable profile.
        $same = $aifina->withAlias('conf:warehouse', SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE);
        self::assertSame($before, $same->toArray());

        // Adding a non-conflicting alias returns a new instance without mutating original.
        $extended = $aifina->withAlias('conf:wh_legacy', SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE);
        self::assertSame($before, $aifina->toArray());
        self::assertNull($aifina->lookup('conf:wh_legacy'));
        self::assertSame(SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE, $extended->lookup('conf:wh_legacy'));
    }

    public function test_define_rejects_conflicting_or_invalid_definitions(): void
    {
        // Two trimmed-identical aliases targeting different canonical slots in one version.
        try {
            SlotRegistry::define(
                productCode: 'custom',
                profileVersion: 'v1',
                coreSlot: 'app:core',
                keys: ['app:core', 'conf:a', 'conf:b'],
                aliasMap: [
                    'conf:dup' => 'conf:a',
                    ' conf:dup ' => 'conf:b',
                ],
            );
            self::fail('Expected duplicate trimmed alias conflict.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('Conflicting alias [conf:dup]', $e->getMessage());
        }

        // Alias colliding with canonical key pointing elsewhere.
        try {
            SlotRegistry::define(
                productCode: 'custom',
                profileVersion: 'v1',
                coreSlot: 'app:core',
                keys: ['app:core', 'conf:a', 'conf:b'],
                aliasMap: ['conf:a' => 'conf:b'],
            );
            self::fail('Expected canonical slot collision.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('conflicts with canonical slot [conf:a]', $e->getMessage());
        }

        // Alias pointing to unknown canonical target.
        try {
            SlotRegistry::define(
                productCode: 'custom',
                profileVersion: 'v1',
                coreSlot: 'app:core',
                keys: ['app:core'],
                aliasMap: ['conf:old' => 'conf:missing'],
            );
            self::fail('Expected unknown alias target rejection.');
        } catch (InvalidArgumentException $e) {
            self::assertStringContainsString('targets unknown canonical slot [conf:missing]', $e->getMessage());
        }
    }

    public function test_legacy_static_api_and_rollback_compatibility_preserved(): void
    {
        self::assertSame(SlotRegistry::forProduct('aifina')->toArray(), SlotRegistry::forProfile('aifina', 'v1')->toArray());
        self::assertSame(SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE, SlotRegistry::resolve('conf:warehouse'));
        self::assertSame(SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE, SlotRegistry::describe('conf:warehouse')['key']);
        self::assertSame(
            [
                'conf:warehouse' => SlotRegistry::SLOT_CONF_TRADE_WAREHOUSE,
                'conf:sellers' => SlotRegistry::SLOT_CONF_MARKETPLACE_SELLERS,
                'conf:holding_ifrs' => SlotRegistry::SLOT_CONF_HOLDING_VGO,
            ],
            SlotRegistry::aliases(),
        );
        self::assertTrue(SlotRegistry::isProductSlot('conf:warehouse'));
        self::assertTrue(SlotRegistry::isProductSlot('app:resto_core'));
        self::assertFalse(SlotRegistry::isProductSlot('reghub:plg_demo'));
    }

    public function test_define_and_profile_versions_reject_invalid_metadata(): void
    {
        try {
            SlotRegistry::profileVersions('unknown');
            self::fail('Expected InvalidArgumentException.');
        } catch (InvalidArgumentException) {
            $this->addToAssertionCount(1);
        }

        foreach ([
            fn () => SlotRegistry::define('Bad', 'v1', 'app:core', ['app:core']),
            fn () => SlotRegistry::define('custom', '', 'app:core', ['app:core']),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', ['app:core'], offerRevision: ' rev '),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', []),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', ['']),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', [' app:core ']),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', ['app:core', 'app:core']),
            fn () => SlotRegistry::define('custom', 'v1', 'app:missing', ['app:core']),
            fn () => SlotRegistry::define('custom', 'v1', 'app:core', ['app:core'], aliasMap: ['' => 'app:core']),
        ] as $bad) {
            try {
                $bad();
                self::fail('Expected InvalidArgumentException.');
            } catch (InvalidArgumentException) {
                $this->addToAssertionCount(1);
            }
        }
    }
}
