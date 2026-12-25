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

    public const string CONTRACT_VERSION = 'slot-profile.v1';

    public const string DEFAULT_PROFILE_VERSION = 'v1';

    public const string DYNAMIC_EXTENSION_PATTERN = '/\Areghub:plg_[a-z0-9_]{1,46}\z/';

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
     * Built-in versioned profile catalog keyed by product code and profile version.
     *
     * @var array<string, array<string, array{
     *     core_slot: string,
     *     keys: list<string>|null,
     *     aliases: array<string, string>,
     *     supports_dynamic_extensions: bool,
     *     offer_revision: ?string
     * }>>
     */
    private const array PROFILES = [
        'aifina' => [
            'v1' => [
                'core_slot' => self::SLOT_APP_ACCOUNTING,
                'keys' => null,
                'aliases' => self::ALIAS_MAP,
                'supports_dynamic_extensions' => true,
                'offer_revision' => null,
            ],
        ],
        'airesto' => [
            'v1' => [
                'core_slot' => self::SLOT_APP_RESTO_CORE,
                'keys' => self::RESTO_KEYS,
                'aliases' => [],
                'supports_dynamic_extensions' => false,
                'offer_revision' => null,
            ],
        ],
    ];

    /**
     * @param  list<string>  $keys
     * @param  array<string, string>  $aliasMap
     */
    private function __construct(
        public string $productCode,
        public string $profileVersion,
        public string $coreSlot,
        public array $keys,
        private array $aliasMap,
        public bool $supportsDynamicExtensions,
        public ?string $offerRevision = null,
    ) {}

    /**
     * Resolve the default immutable slot profile for a known product code.
     */
    public static function forProduct(string $productCode): self
    {
        return self::forProfile($productCode, self::DEFAULT_PROFILE_VERSION);
    }

    /**
     * Resolve an immutable slot profile by explicit product code and version.
     */
    public static function forProfile(string $productCode, string $version = self::DEFAULT_PROFILE_VERSION): self
    {
        if (! isset(self::PROFILES[$productCode])) {
            throw new InvalidArgumentException("Unknown slot product [$productCode].");
        }
        $definition = self::PROFILES[$productCode][$version] ?? null;
        if ($definition === null) {
            throw new InvalidArgumentException("Unknown slot profile version [$version] for product [$productCode].");
        }

        return self::define(
            productCode: $productCode,
            profileVersion: $version,
            coreSlot: $definition['core_slot'],
            keys: $definition['keys'] ?? self::canonicalKeys(),
            aliasMap: $definition['aliases'],
            supportsDynamicExtensions: $definition['supports_dynamic_extensions'],
            offerRevision: $definition['offer_revision'],
        );
    }

    /**
     * Return registered profile versions for a known product code.
     *
     * @return list<string>
     */
    public static function profileVersions(string $productCode): array
    {
        if (! isset(self::PROFILES[$productCode])) {
            throw new InvalidArgumentException("Unknown slot product [$productCode].");
        }

        return array_keys(self::PROFILES[$productCode]);
    }

    /**
     * Build an immutable, validated slot profile definition.
     *
     * @param  list<string>  $keys
     * @param  array<string, string>  $aliasMap
     */
    public static function define(
        string $productCode,
        string $profileVersion,
        string $coreSlot,
        array $keys,
        array $aliasMap = [],
        bool $supportsDynamicExtensions = false,
        ?string $offerRevision = null,
    ): self {
        $normalizedProduct = trim($productCode);
        if ($normalizedProduct === '' || $normalizedProduct !== $productCode || preg_match('/\A[a-z][a-z0-9_-]{1,31}\z/', $normalizedProduct) !== 1) {
            throw new InvalidArgumentException("Invalid slot profile product [$productCode].");
        }
        $normalizedVersion = trim($profileVersion);
        if ($normalizedVersion === '' || $normalizedVersion !== $profileVersion || preg_match('/\A[a-zA-Z0-9][a-zA-Z0-9._-]{0,31}\z/', $normalizedVersion) !== 1) {
            throw new InvalidArgumentException("Invalid slot profile version [$profileVersion].");
        }
        if ($offerRevision !== null && (trim($offerRevision) === '' || trim($offerRevision) !== $offerRevision)) {
            throw new InvalidArgumentException("Invalid slot profile offer revision [$offerRevision].");
        }
        if ($keys === []) {
            throw new InvalidArgumentException("Slot profile [{$normalizedProduct}@{$normalizedVersion}] requires at least one canonical slot.");
        }

        $normalizedKeys = [];
        $keySet = [];
        foreach ($keys as $key) {
            $trimmedKey = trim($key);
            if ($trimmedKey === '') {
                throw new InvalidArgumentException("Slot profile [{$normalizedProduct}@{$normalizedVersion}] contains an empty canonical slot key.");
            }
            if ($trimmedKey !== $key) {
                throw new InvalidArgumentException("Canonical slot key [$key] must not contain surrounding whitespace.");
            }
            if (isset($keySet[$trimmedKey])) {
                throw new InvalidArgumentException("Duplicate canonical slot key [$trimmedKey] in profile [{$normalizedProduct}@{$normalizedVersion}].");
            }
            $keySet[$trimmedKey] = true;
            $normalizedKeys[] = $trimmedKey;
        }

        $trimmedCore = trim($coreSlot);
        if ($trimmedCore === '' || $trimmedCore !== $coreSlot || ! isset($keySet[$trimmedCore])) {
            throw new InvalidArgumentException("Core slot [$coreSlot] is not declared in profile [{$normalizedProduct}@{$normalizedVersion}].");
        }

        $normalizedAliases = [];
        foreach ($aliasMap as $alias => $target) {
            $trimmedAlias = trim($alias);
            $trimmedTarget = trim($target);
            if ($trimmedAlias === '' || $trimmedTarget === '') {
                throw new InvalidArgumentException("Slot alias mapping in profile [{$normalizedProduct}@{$normalizedVersion}] must use non-empty strings.");
            }
            if (! isset($keySet[$trimmedTarget])) {
                throw new InvalidArgumentException("Alias [$alias] targets unknown canonical slot [$target] in profile [{$normalizedProduct}@{$normalizedVersion}].");
            }
            if (isset($keySet[$trimmedAlias]) && $trimmedTarget !== $trimmedAlias) {
                throw new InvalidArgumentException("Alias [$trimmedAlias] conflicts with canonical slot [$trimmedAlias] in profile [{$normalizedProduct}@{$normalizedVersion}].");
            }
            if (isset($normalizedAliases[$trimmedAlias]) && $normalizedAliases[$trimmedAlias] !== $trimmedTarget) {
                throw new InvalidArgumentException("Conflicting alias [$trimmedAlias] in profile [{$normalizedProduct}@{$normalizedVersion}]: already mapped to [{$normalizedAliases[$trimmedAlias]}], cannot remap to [$trimmedTarget].");
            }
            if (! isset($keySet[$trimmedAlias])) {
                $normalizedAliases[$trimmedAlias] = $trimmedTarget;
            }
        }
        ksort($normalizedAliases, SORT_STRING);

        return new self(
            productCode: $normalizedProduct,
            profileVersion: $normalizedVersion,
            coreSlot: $trimmedCore,
            keys: $normalizedKeys,
            aliasMap: $normalizedAliases,
            supportsDynamicExtensions: $supportsDynamicExtensions,
            offerRevision: $offerRevision,
        );
    }

    /**
     * Return a new immutable profile with an additional alias, rejecting conflicting targets.
     */
    public function withAlias(string $alias, string $target): self
    {
        return $this->withAliases([$alias => $target]);
    }

    /**
     * Return a new immutable profile with merged aliases, rejecting conflicting targets.
     *
     * @param  array<string, string>  $aliasMap
     */
    public function withAliases(array $aliasMap): self
    {
        $merged = $this->aliasMap;
        $keySet = array_fill_keys($this->keys, true);
        foreach ($aliasMap as $alias => $target) {
            $trimmedAlias = trim($alias);
            $trimmedTarget = trim($target);
            if ($trimmedAlias === '' || $trimmedTarget === '') {
                throw new InvalidArgumentException("Slot alias mapping in profile [{$this->profileId()}] must use non-empty strings.");
            }
            if (! isset($keySet[$trimmedTarget])) {
                throw new InvalidArgumentException("Alias [$alias] targets unknown canonical slot [$target] in profile [{$this->profileId()}].");
            }
            if (isset($keySet[$trimmedAlias]) && $trimmedTarget !== $trimmedAlias) {
                throw new InvalidArgumentException("Alias [$trimmedAlias] conflicts with canonical slot [$trimmedAlias] in profile [{$this->profileId()}].");
            }
            if (isset($merged[$trimmedAlias]) && $merged[$trimmedAlias] !== $trimmedTarget) {
                throw new InvalidArgumentException("Conflicting alias [$trimmedAlias] in profile [{$this->profileId()}]: already mapped to [{$merged[$trimmedAlias]}], cannot remap to [$trimmedTarget].");
            }
            if (! isset($keySet[$trimmedAlias])) {
                $merged[$trimmedAlias] = $trimmedTarget;
            }
        }

        return self::define(
            productCode: $this->productCode,
            profileVersion: $this->profileVersion,
            coreSlot: $this->coreSlot,
            keys: $this->keys,
            aliasMap: $merged,
            supportsDynamicExtensions: $this->supportsDynamicExtensions,
            offerRevision: $this->offerRevision,
        );
    }

    public function profileId(): string
    {
        return "{$this->productCode}@{$this->profileVersion}";
    }

    /**
     * Return alias => canonical key mappings scoped to this profile version.
     *
     * @return array<string, string>
     */
    public function profileAliases(): array
    {
        return $this->aliasMap;
    }

    public function allowsDynamicExtension(string $slotKey): bool
    {
        return $this->supportsDynamicExtensions && preg_match(self::DYNAMIC_EXTENSION_PATTERN, trim($slotKey)) === 1;
    }

    /**
     * Export an immutable snapshot representation of this slot profile version.
     *
     * @return array{
     *     contract_version: string,
     *     product_code: string,
     *     profile_version: string,
     *     offer_revision: ?string,
     *     core_slot: string,
     *     keys: list<string>,
     *     aliases: array<string, string>,
     *     supports_dynamic_extensions: bool
     * }
     */
    public function toArray(): array
    {
        return [
            'contract_version' => self::CONTRACT_VERSION,
            'product_code' => $this->productCode,
            'profile_version' => $this->profileVersion,
            'offer_revision' => $this->offerRevision,
            'core_slot' => $this->coreSlot,
            'keys' => $this->keys,
            'aliases' => $this->aliasMap,
            'supports_dynamic_extensions' => $this->supportsDynamicExtensions,
        ];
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
            if ($canonical === null && preg_match(self::DYNAMIC_EXTENSION_PATTERN, $trimmed) === 1) {
                if (! $this->supportsDynamicExtensions) {
                    throw new InvalidArgumentException("Dynamic extension slot [$slotKey] is not supported by profile [{$this->profileId()}].");
                }
                if (! $allowDynamicExtensions) {
                    throw new InvalidArgumentException("Dynamic extension slot [$slotKey] is disabled for profile [{$this->profileId()}].");
                }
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
