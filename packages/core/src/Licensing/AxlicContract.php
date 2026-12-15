<?php

declare(strict_types=1);

namespace Tariffler\Core\Licensing;

use DateTimeImmutable;
use DomainException;
use stdClass;
use Tariffler\Core\Access\SignedSnapshotExporter;
use Tariffler\Core\Catalog\SlotRegistry;
use Tariffler\Core\Catalog\Tariff1c;

/** Shared issue/verify checks for the closed ERP SDK v1.1 wire contract. */
final class AxlicContract
{
    private const string ULID = '[0-7][0-9A-HJKMNP-TV-Z]{25}';

    private const string SLOT = '[a-z][a-z0-9_]*:[a-z0-9_:-]+';

    private const string PERIOD = '[0-9]{4}-(0[1-9]|1[0-2])';

    private const int SAFE = 9_007_199_254_740_991;

    /** @return array{int,int} */
    public static function validate(string $keyId, stdClass $payload): array
    {
        self::pattern($keyId, '[a-z0-9][a-z0-9_-]{2,63}');
        $p = self::fields($payload, 'schema envelopeId envelopeSeq accountId issuedAt planeAInstance planeBRegcontent planeCTariffler', 'productCode edition');
        $legacy = $p['schema'] === Axlic::LEGACY;
        if (! $legacy && $p['schema'] !== Axlic::SCHEMA) {
            throw new DomainException('INVALID_SCHEMA');
        }
        if (! $legacy || array_key_exists('productCode', $p)) {
            if (! is_string($p['productCode'] ?? null) || ! preg_match('/^[a-z][a-z0-9_-]{1,31}$/D', $p['productCode'])) {
                throw new DomainException('INVALID_PRODUCT_CODE', 403);
            }
        }
        if (isset($p['edition'])) {
            self::pattern($p['edition'], '[a-z0-9][a-z0-9_-]{0,63}');
        }
        self::pattern($p['accountId'], 'ten_'.self::ULID);
        self::pattern($p['envelopeId'], ($legacy ? '(?:[a-z]{2,4}_)?' : '[a-z]{2,4}_').self::ULID);
        $seq = self::integer($p['envelopeSeq'], self::SAFE, 1);
        $issued = self::timestamp($p['issuedAt']);
        self::instance($p['planeAInstance'], $issued, $p['edition'] ?? null);
        self::regcontent($p['planeBRegcontent']);
        $epoch = self::commercial($p['planeCTariffler'], $p['edition'] ?? null);

        return [$epoch, $seq];
    }

    private static function instance(mixed $value, int $issued, mixed $edition): void
    {
        $a = self::fields($value,
            'contour instanceId leaseMode expiresAt graceDays warnBeforeDays monotonicClockAnchorEpochSec hwBinding',
            'paidThroughPeriod hubIdentityPubKey onlineLeaseUntil activationHoldUntil rebindLineageParent');
        if (! in_array($a['contour'], ['standalone_solo', 'smb_team', 'corp_holding', 'onprem_enterprise', 'partner_b2b2c', 'venue_fleet', 'kiosk_pos'], true)
            || ! in_array($a['leaseMode'], ['perpetual', 'annual_subscription', 'monthly_cloud_slice', 'partner_wholesale_pool'], true)) {
            throw new DomainException('INVALID_INSTANCE');
        }
        self::pattern($a['instanceId'], 'inst_'.self::ULID);
        self::integer($a['graceDays'], 30, 14);
        self::integer($a['warnBeforeDays'], 30, 7);
        self::integer($a['monotonicClockAnchorEpochSec']);
        foreach (['onlineLeaseUntil', 'activationHoldUntil', 'expiresAt'] as $date) {
            if (isset($a[$date])) {
                self::timestamp($a[$date]);
            }
        }
        if ($edition === 'trial_30d' && ($a['expiresAt'] === null || self::timestamp($a['expiresAt']) - $issued !== 30 * 86400)) {
            throw new DomainException('INVALID_TRIAL_TERM');
        }
        if ($edition === 'demo_forever' && ($a['expiresAt'] !== null || $a['contour'] !== 'standalone_solo')) {
            throw new DomainException('DEMO_SANDBOX_ONLY');
        }
        if (isset($a['rebindLineageParent'])) {
            self::pattern($a['rebindLineageParent'], 'inst_'.self::ULID);
        }
        if (isset($a['paidThroughPeriod'])) {
            self::pattern($a['paidThroughPeriod'], self::PERIOD);
        }
        self::publicKey($a['hubIdentityPubKey'] ?? null);
        if ($a['hwBinding'] === null && ! in_array($a['contour'], ['standalone_solo', 'onprem_enterprise'], true)) {
            return;
        }
        $hw = self::fields($a['hwBinding'], 'installSaltHex thresholdK totalN traitDigests');
        self::pattern($hw['installSaltHex'], '[a-f0-9]{32}');
        $traits = ['os_machine_id', 'smbios_uuid', 'cpu_topology', 'boot_volume_uuid', 'primary_nic_pcie'];
        $digests = self::strings($hw['traitDigests'], '('.implode('|', $traits).'):sha256:[a-f0-9]{64}');
        if ($hw['thresholdK'] !== 3 || $hw['totalN'] !== 5 || count($digests) !== 5
            || array_diff($traits, array_map(static fn (string $d): string => explode(':', $d)[0], $digests)) !== []) {
            throw new DomainException('INVALID_HW_QUORUM');
        }
    }

    private static function regcontent(mixed $value): void
    {
        $b = self::fields($value, 'channels updatesUntil lawWatchDeltasEnabled tksSubmissionOrgsQuota stalePackReadWriteAllowed',
            'deliveryChannel tksSubmissionProvider');
        self::strings($b['channels'], '[a-z0-9][a-z0-9_+-]{1,63}');
        self::timestamp($b['updatesUntil']);
        self::integer($b['tksSubmissionOrgsQuota'], 100000);
        if (count($b) !== 6 || ! is_bool($b['lawWatchDeltasEnabled']) || $b['stalePackReadWriteAllowed'] !== true) {
            throw new DomainException('INVALID_REGCONTENT');
        }
        self::pattern($b['deliveryChannel'] ?? $b['tksSubmissionProvider'] ?? null, '[a-z0-9][a-z0-9_-]{1,63}');
    }

    private static function commercial(mixed $value, mixed $edition): int
    {
        $c = self::fields($value, 'assignmentRevisionId tarifflerPolicyEpoch fundingMode activeSlots airgapLocalAiEd25519Pub quotas',
            'slotPaidThrough scopeKey scopeAttrs');
        self::pattern($c['assignmentRevisionId'], '(?:trf_rev_|[a-z]{2,4}_)'.self::ULID);
        self::publicKey($c['airgapLocalAiEd25519Pub']);
        $slots = self::strings($c['activeSlots'], self::SLOT);
        if ($slots === [] || ! in_array($c['fundingMode'], SignedSnapshotExporter::FUNDING_MODES, true)) {
            throw new DomainException('INVALID_COMMERCIAL_TERMS');
        }
        if (in_array(SlotRegistry::SLOT_CONF_RESTO, $slots, true) && ! in_array(SlotRegistry::SLOT_APP_ACCOUNTING, $slots, true)) {
            throw new DomainException('ACCOUNTING_BRIDGE_REQUIRED');
        }
        foreach (self::map($c['slotPaidThrough'] ?? new stdClass) as $slot => $period) {
            self::pattern($slot, self::SLOT);
            self::pattern($period, self::PERIOD);
        }
        if (isset($c['scopeKey'])) {
            self::pattern($c['scopeKey'], '[a-z0-9][a-zA-Z0-9_.:-]{0,127}');
        }
        $attrs = self::map($c['scopeAttrs'] ?? new stdClass);
        foreach ($attrs as $attr) {
            if (count($attrs) > 32 || ! is_string($attr) || mb_strlen($attr) > 256) {
                throw new DomainException('INVALID_SCOPE_ATTRS');
            }
        }
        $q = self::fields($c['quotas'], 'maxStorageBytes monthlyAiCreditsMinor',
            'maxActiveOrgs maxConcurrentSeats maxActiveVenues extraQuotas productLimits');
        if (in_array($edition, ['base', 'demo_forever'], true)
            && (($q['maxConcurrentSeats'] ?? null) !== 1 || ($q['maxActiveOrgs'] ?? null) !== 1 || in_array('addon:seat_single', $slots, true))) {
            throw new DomainException('SINGLE_SEAT_ONLY');
        }
        if (is_string($edition) && isset(Tariff1c::EDITIONS[$edition]) && in_array(SlotRegistry::SLOT_APP_ACCOUNTING, $slots, true)) {
            $single = in_array('addon:seat_single', $slots, true);
            $seats = $q['maxConcurrentSeats'] ?? null;
            if (($single ? $seats !== 2 : ! in_array($seats, Tariff1c::SEAT_PACKS, true))
                || ($q['maxActiveOrgs'] ?? null) !== Tariff1c::EDITIONS[$edition]['orgs']
                || in_array('conf:enterprise', $slots, true) !== in_array($edition, ['enterprise', 'trial_30d'], true)) {
                throw new DomainException('INVALID_EDITION_TERMS');
            }
        }
        foreach (['maxActiveOrgs', 'maxConcurrentSeats', 'maxActiveVenues'] as $name) {
            if (isset($q[$name])) {
                // The SDK schema narrows its Option<u32> wire values to 0..100000.
                self::integer($q[$name], 100000);
            }
        }
        self::decimal($q['maxStorageBytes']);
        self::decimal($q['monthlyAiCreditsMinor']);
        $extensions = array_intersect_key($q, array_flip(['extraQuotas', 'productLimits']));
        if (count($extensions) > 1) {
            throw new DomainException('AMBIGUOUS_QUOTAS');
        }
        foreach ($extensions as $map) {
            foreach (self::map($map) as $name => $limit) {
                self::pattern($name, '[a-z][A-Za-z0-9_]{1,63}');
                if (is_int($limit)) {
                    self::integer($limit);
                } elseif ($limit !== null) {
                    self::decimal($limit);
                }
            }
        }

        return self::integer($c['tarifflerPolicyEpoch']);
    }

    private static function decimal(mixed $value): void
    {
        if (! is_string($value) || ! preg_match('/^(0|[1-9][0-9]{0,18})$/D', $value)
            || (strlen($value) === 19 && strcmp($value, '9223372036854775807') > 0)) {
            throw new DomainException('INVALID_DECIMAL_LIMIT');
        }
    }

    private static function integer(mixed $value, int $max = self::SAFE, int $min = 0): int
    {
        if (! is_int($value) || $value < $min || $value > $max) {
            throw new DomainException('INVALID_INTEGER');
        }

        return $value;
    }

    private static function timestamp(mixed $value): int
    {
        $value = self::pattern($value, '[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}(?:\.[0-9]{1,6})?(?:Z|[+-][0-9]{2}:[0-9]{2})');
        $date = new DateTimeImmutable($value);
        if (DateTimeImmutable::getLastErrors() !== false) {
            throw new DomainException('INVALID_TIMESTAMP');
        }

        return $date->getTimestamp();
    }

    private static function publicKey(mixed $value): void
    {
        if ($value !== null && (! is_string($value) || strlen((string) base64_decode($value, true)) !== 32
            || base64_encode((string) base64_decode($value, true)) !== $value)) {
            throw new DomainException('INVALID_PUBLIC_KEY');
        }
    }

    private static function pattern(mixed $value, string $pattern): string
    {
        if (! is_string($value) || ! preg_match('~^'.$pattern.'$~D', $value)) {
            throw new DomainException('INVALID_AXLIC_FIELD');
        }

        return $value;
    }

    /** @return list<string> */
    private static function strings(mixed $value, string $pattern): array
    {
        if (! is_array($value) || ! array_is_list($value)) {
            throw new DomainException('INVALID_LIST');
        }
        $result = [];
        foreach ($value as $item) {
            $result[] = self::pattern($item, $pattern);
        }
        if (count(array_unique($result)) !== count($result)) {
            throw new DomainException('DUPLICATE_ITEM');
        }

        return $result;
    }

    /** @return array<array-key,mixed> */
    private static function map(mixed $value): array
    {
        if ($value instanceof stdClass) {
            return get_object_vars($value);
        }
        if (! is_array($value) || array_is_list($value)) {
            throw new DomainException('INVALID_OBJECT');
        }

        return $value;
    }

    /** @return array<array-key,mixed> */
    private static function fields(mixed $value, string $required, string $optional = ''): array
    {
        $map = self::map($value);
        $keys = array_keys($map);
        if (array_diff(explode(' ', $required), $keys) !== [] || array_diff($keys, explode(' ', trim($required.' '.$optional))) !== []) {
            throw new DomainException('INVALID_AXLIC_FIELDS');
        }

        return $map;
    }
}
