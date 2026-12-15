<?php

declare(strict_types=1);

namespace Tariffler\Core\Catalog;

use InvalidArgumentException;

/**
 * Product-specific slot identifiers. The legacy static API and seeder metadata
 * remain scoped to accounting.
 */
final readonly class SlotRegistry
{
    public const string SLOT_APP_ACCOUNTING = 'app:accounting';

    public const string SLOT_CONF_TRADE_WAREHOUSE = 'conf:trade_warehouse';

    public const string SLOT_CONF_MARKETPLACE_SELLERS = 'conf:marketplace_sellers';

    public const string SLOT_CONF_PAYROLL_ZUP = 'conf:payroll_zup';

    public const string SLOT_CONF_CONSTRUCTION = 'conf:construction';

    public const string SLOT_CONF_HOLDING_VGO = 'conf:holding_vgo';

    public const string SLOT_CONF_RESTO = 'conf:resto';

    public const string SLOT_ADDON_AI_AUTOPILOT = 'addon:ai_autopilot';

    public const string SLOT_ADDON_LOCAL_AI_AIRGAP = 'addon:local_ai_airgap';

    /**
     * Canonical slot catalog keyed by canonical slot identifier.
     *
     * @var array<string, array{
     *     key: string,
     *     category: 'core'|'configuration'|'addon',
     *     title: string,
     *     aliases: list<string>,
     *     requires: list<string>,
     *     degradation_mode: string,
     *     feature_kind: 'boolean'|'metered'
     * }>
     */
    private const array SLOTS = [
        self::SLOT_APP_ACCOUNTING => [
            'key' => self::SLOT_APP_ACCOUNTING,
            'category' => 'core',
            'title' => 'Core Accounting',
            'aliases' => [],
            'requires' => [],
            'degradation_mode' => 'read_only_deterministic',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_TRADE_WAREHOUSE => [
            'key' => self::SLOT_CONF_TRADE_WAREHOUSE,
            'category' => 'configuration',
            'title' => 'Trade and Warehouse',
            'aliases' => ['conf:warehouse'],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'read_only_historical',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_MARKETPLACE_SELLERS => [
            'key' => self::SLOT_CONF_MARKETPLACE_SELLERS,
            'category' => 'configuration',
            'title' => 'Marketplace Sellers',
            'aliases' => ['conf:sellers'],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'read_only_historical',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_PAYROLL_ZUP => [
            'key' => self::SLOT_CONF_PAYROLL_ZUP,
            'category' => 'configuration',
            'title' => 'Payroll and HR',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'fallback_lite_payroll',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_CONSTRUCTION => [
            'key' => self::SLOT_CONF_CONSTRUCTION,
            'category' => 'configuration',
            'title' => 'Construction Contracting',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'read_only_historical',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_HOLDING_VGO => [
            'key' => self::SLOT_CONF_HOLDING_VGO,
            'category' => 'configuration',
            'title' => 'Holding Consolidation',
            'aliases' => ['conf:holding_ifrs'],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'read_only_closed_periods',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_CONF_RESTO => [
            'key' => self::SLOT_CONF_RESTO,
            'category' => 'configuration',
            'title' => 'Foodservice Operations',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'isolated_read_only',
            'feature_kind' => 'boolean',
        ],
        self::SLOT_ADDON_AI_AUTOPILOT => [
            'key' => self::SLOT_ADDON_AI_AUTOPILOT,
            'category' => 'addon',
            'title' => 'Cloud AI Autopilot',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'deterministic_fallback',
            'feature_kind' => 'metered',
        ],
        self::SLOT_ADDON_LOCAL_AI_AIRGAP => [
            'key' => self::SLOT_ADDON_LOCAL_AI_AIRGAP,
            'category' => 'addon',
            'title' => 'Local Air-Gap AI',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'deterministic_fallback',
            'feature_kind' => 'boolean',
        ],
        'conf:enterprise' => [
            'key' => 'conf:enterprise',
            'category' => 'configuration',
            'title' => 'Enterprise',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'read_only_historical',
            'feature_kind' => 'boolean',
        ],
        'addon:seat_single' => [
            'key' => 'addon:seat_single',
            'category' => 'addon',
            'title' => 'Single additional seat',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'deterministic_fallback',
            'feature_kind' => 'boolean',
        ],
        'addon:ai_subscription' => [
            'key' => 'addon:ai_subscription',
            'category' => 'addon',
            'title' => 'AI subscription',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'deterministic_fallback',
            'feature_kind' => 'boolean',
        ],
        'addon:ai_metered' => [
            'key' => 'addon:ai_metered',
            'category' => 'addon',
            'title' => 'Metered AI',
            'aliases' => [],
            'requires' => [self::SLOT_APP_ACCOUNTING],
            'degradation_mode' => 'deterministic_fallback',
            'feature_kind' => 'metered',
        ],
    ];

    /**
     * Compatibility alias map pointing to canonical slot identifiers.
     *
     * @var array<string, string>
     */
    private const array ALIAS_MAP = [
        'conf:warehouse' => self::SLOT_CONF_TRADE_WAREHOUSE,
        'conf:sellers' => self::SLOT_CONF_MARKETPLACE_SELLERS,
        'conf:holding_ifrs' => self::SLOT_CONF_HOLDING_VGO,
    ];

    public const string SLOT_APP_RESTO_CORE = 'app:resto_core';

    private const array RESTO_KEYS = [
        self::SLOT_APP_RESTO_CORE,
        'mod:resto_orders',
        'mod:resto_kds',
        'mod:resto_analytics',
        'mod:resto_studio',
        'mod:resto_loyalty',
        'mod:resto_ai',
    ];

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $aliasMap
     */
    private function __construct(
        public string $coreSlot,
        public array $keys,
        private array $aliasMap,
    ) {}

    public static function forProduct(string $productCode): self
    {
        return match ($productCode) {
            'aifina' => new self(self::SLOT_APP_ACCOUNTING, self::canonicalKeys(), self::ALIAS_MAP),
            'airesto' => new self(self::SLOT_APP_RESTO_CORE, self::RESTO_KEYS, []),
            default => throw new InvalidArgumentException("Unknown slot product [$productCode]."),
        };
    }

    public function lookup(string $slotKey): ?string
    {
        $key = trim($slotKey);

        return in_array($key, $this->keys, true) ? $key : ($this->aliasMap[$key] ?? null);
    }

    public static function isProductSlot(string $key): bool
    {
        return self::has($key) || in_array(trim($key), self::RESTO_KEYS, true);
    }

    /**
     * Return all canonical slot definitions indexed by canonical key.
     *
     * @return array<string, array{
     *     key: string,
     *     category: 'core'|'configuration'|'addon',
     *     title: string,
     *     aliases: list<string>,
     *     requires: list<string>,
     *     degradation_mode: string,
     *     feature_kind: 'boolean'|'metered'
     * }>
     */
    public static function all(): array
    {
        return self::SLOTS;
    }

    /**
     * Return all canonical slot identifiers in deterministic order.
     *
     * @return list<string>
     */
    public static function canonicalKeys(): array
    {
        return array_keys(self::SLOTS);
    }

    /**
     * Return compatibility alias => canonical key mappings.
     *
     * @return array<string, string>
     */
    public static function aliases(): array
    {
        return self::ALIAS_MAP;
    }

    /**
     * Check whether a canonical key or compatibility alias is registered.
     */
    public static function has(string $slotKey): bool
    {
        $normalized = trim($slotKey);

        return isset(self::SLOTS[$normalized]) || isset(self::ALIAS_MAP[$normalized]);
    }

    /**
     * Resolve a slot identifier or compatibility alias to its canonical key.
     */
    public static function resolve(string $slotKey): string
    {
        $normalized = trim($slotKey);
        if (isset(self::SLOTS[$normalized])) {
            return $normalized;
        }
        if (isset(self::ALIAS_MAP[$normalized])) {
            return self::ALIAS_MAP[$normalized];
        }

        throw new InvalidArgumentException("Unknown slot identifier [$slotKey].");
    }

    /**
     * Return metadata for a canonical slot key or compatibility alias.
     *
     * @return array{
     *     key: string,
     *     category: 'core'|'configuration'|'addon',
     *     title: string,
     *     aliases: list<string>,
     *     requires: list<string>,
     *     degradation_mode: string,
     *     feature_kind: 'boolean'|'metered'
     * }
     */
    public static function describe(string $slotKey): array
    {
        return self::SLOTS[self::resolve($slotKey)];
    }

    /**
     * Resolve aliases, validate registration (or well-formed extension slot `reghub:plg_*`),
     * deduplicate, and sort deterministically.
     *
     * @param  list<string>  $slotKeys
     * @return list<string>
     */
    public static function normalizeActiveSlots(array $slotKeys, bool $allowDynamicExtensions = true): array
    {
        return self::forProduct('aifina')->normalize($slotKeys, $allowDynamicExtensions);
    }

    /**
     * @param  list<string>  $slotKeys
     * @return list<string>
     */
    public function normalize(array $slotKeys, bool $allowDynamicExtensions = true): array
    {
        $resolved = [];
        foreach ($slotKeys as $slotKey) {
            $trimmed = trim($slotKey);
            if ($trimmed === '') {
                throw new InvalidArgumentException('Slot identifier must be a non-empty string.');
            }
            $canonical = $this->lookup($trimmed);
            if ($canonical === null && $allowDynamicExtensions && preg_match('/\Areghub:plg_[a-z0-9_]{1,46}\z/', $trimmed) === 1) {
                $canonical = $trimmed;
            }
            if ($canonical === null) {
                throw new InvalidArgumentException("Unregistered slot identifier [$slotKey].");
            }
            $resolved[$canonical] = true;
        }

        $list = array_keys($resolved);
        usort($list, static fn (string $a, string $b): int => strcmp(
            mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
        ));

        return $list;
    }
}
