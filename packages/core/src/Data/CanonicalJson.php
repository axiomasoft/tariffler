<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;
use LogicException;
use stdClass;

/** @internal Digest format v1: RFC 8785 and SHA-256. */
final class CanonicalJson
{
    private const int JSON_FLAGS = JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS;

    private const string MEMBER_COLONS = '~"(?:[^"\\\\]++|\\\\.)*+"(*SKIP)(*F)|:~';

    public static function hasDuplicateKeys(string $json, stdClass $decoded): bool
    {
        // Each member contributes one colon outside strings. Decoding can only
        // decrease this count if an object key was overwritten (including escaped aliases).
        $before = preg_match_all(self::MEMBER_COLONS, $json);
        $after = preg_match_all(self::MEMBER_COLONS, self::encode($decoded));

        return $before === false || $before !== $after;
    }

    public static function digest(mixed $value): string
    {
        return hash('sha256', self::encode($value));
    }

    public static function commandDigest(mixed $value): string
    {
        return self::digest(self::commandValue($value));
    }

    /** @param array<string, mixed> $body */
    public static function encodeCommandResult(array $body): string
    {
        return self::encodeStoredObject((object) array_map(self::commandValue(...), $body));
    }

    private static function commandValue(mixed $value): mixed
    {
        return match (true) {
            is_string($value) => Ref::normalizeId($value),
            is_int($value) && self::number((float) $value) !== (string) $value => (string) $value,
            is_array($value) => array_map(self::commandValue(...), $value),
            $value instanceof stdClass => (object) array_map(self::commandValue(...), get_object_vars($value)),
            default => $value,
        };
    }

    public static function decodeStoredObject(string $json): stdClass
    {
        $value = json_decode($json, flags: JSON_THROW_ON_ERROR);
        if (! $value instanceof stdClass) {
            throw new InvalidArgumentException('Stored canonical JSON must be an object.');
        }

        // Skip strings and compare the original number tokens before using the decoded values.
        $pattern = <<<'REGEX'
            ~"(?:[^"\\]++|\\.)*+"(*SKIP)(*F)|-?[0-9]+(?:\.[0-9]+)?(?:[eE][+-]?[0-9]+)?~
            REGEX;
        if (preg_match_all($pattern, $json, $matches) === false) {
            throw new InvalidArgumentException('Could not check stored JSON numbers for precision.');
        }

        foreach ($matches[0] as $number) {
            $decoded = json_decode($number, flags: JSON_THROW_ON_ERROR);
            if ((is_float($decoded) && ! is_finite($decoded))
                || self::decimalParts($number) !== self::decimalParts(self::encode($decoded))) {
                throw new InvalidArgumentException('This stored number loses precision in canonical JSON. Use a decimal string.');
            }
        }

        return $value;
    }

    public static function encode(mixed $value): string
    {
        return self::encodeValue($value, preserveFloatType: false);
    }

    public static function encodeStoredObject(stdClass $value): string
    {
        return self::encodeValue($value, preserveFloatType: true);
    }

    private static function encodeValue(mixed $value, bool $preserveFloatType): string
    {
        return match (true) {
            $value instanceof Ref => self::object([
                'namespace' => $value->namespace,
                'type' => $value->type,
                'external_id' => $value->externalId,
            ], $preserveFloatType),
            $value instanceof stdClass => self::object(get_object_vars($value), $preserveFloatType),
            is_array($value) => array_is_list($value)
                ? '['.implode(',', array_map(static fn (mixed $item): string => self::encodeValue($item, $preserveFloatType), $value)).']'
                : self::object($value, $preserveFloatType),
            is_int($value) => self::integer($value),
            is_float($value) => self::encodeFloat($value, $preserveFloatType),
            is_string($value), is_bool($value), $value === null => json_encode($value, self::JSON_FLAGS),
            default => throw new InvalidArgumentException('Value is not representable as canonical JSON.'),
        };
    }

    /** @param array<array-key, mixed> $members */
    private static function object(array $members, bool $preserveFloatType): string
    {
        if (count($members) > 1) {
            if (preg_match('/[\x80-\xFF]/', implode('', array_map('strval', array_keys($members)))) !== 1) {
                ksort($members, SORT_STRING);
            } else {
                uksort($members, static fn (int|string $left, int|string $right): int => strcmp(
                    mb_convert_encoding((string) $left, 'UTF-16BE', 'UTF-8'),
                    mb_convert_encoding((string) $right, 'UTF-16BE', 'UTF-8'),
                ));
            }
        }

        $encoded = [];
        foreach ($members as $key => $value) {
            $encoded[] = json_encode((string) $key, self::JSON_FLAGS).':'.self::encodeValue($value, $preserveFloatType);
        }

        return '{'.implode(',', $encoded).'}';
    }

    private static function encodeFloat(float $value, bool $preserveFloatType): string
    {
        $encoded = self::number($value);

        // JSONB keeps the decimal scale so PHP can still distinguish 1.0 from 1 on decode.
        return $preserveFloatType && strpbrk($encoded, '.e') === false ? $encoded.'.0' : $encoded;
    }

    private static function integer(int $value): string
    {
        // JCS uses binary64 numbers. The canonical spelling must also preserve the PHP integer stored in jsonb.
        $encoded = self::number((float) $value);
        if ($encoded !== (string) $value) {
            throw new InvalidArgumentException('This integer loses precision in canonical JSON. Use a decimal string.');
        }

        return $encoded;
    }

    /** @return array{string, int} Signed significant digits and their base-ten exponent. */
    private static function decimalParts(string $number): array
    {
        [$coefficient, $exponent] = explode('e', strtolower($number), 2) + [1 => '0'];
        [$whole, $fraction] = explode('.', ltrim($coefficient, '-'), 2) + [1 => ''];
        $digits = ltrim($whole.$fraction, '0');
        if ($digits === '') {
            return ['0', 0];
        }

        $significant = rtrim($digits, '0');

        return [
            ($coefficient[0] === '-' ? '-' : '').$significant,
            (int) $exponent - strlen($fraction) + strlen($digits) - strlen($significant),
        ];
    }

    private static function number(float $value): string
    {
        if (! is_finite($value)) {
            throw new InvalidArgumentException('Canonical JSON numbers must be finite.');
        }

        if ($value == 0.0) {
            return '0';
        }

        $precision = function_exists('ini_set') ? ini_set('serialize_precision', '-1') : false;
        if ($precision === false) {
            $shortest = self::shortestWithLockedPrecision($value);
        } else {
            try {
                $shortest = json_encode($value, JSON_THROW_ON_ERROR);
            } finally {
                ini_set('serialize_precision', $precision);
            }
        }

        [$digits, $scale] = self::decimalParts($shortest);
        $sign = $value < 0 ? '-' : '';
        $digits = ltrim($digits, '-');
        $point = strlen($digits) + $scale;
        $exponent = $point - 1;
        if ($exponent < -6 || $exponent >= 21) {
            $coefficient = strlen($digits) === 1 ? $digits : $digits[0].'.'.substr($digits, 1);

            return $sign.$coefficient.'e'.($exponent >= 0 ? '+' : '').$exponent;
        }

        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }

        if ($point >= strlen($digits)) {
            return $sign.str_pad($digits, $point, '0');
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }

    private static function shortestWithLockedPrecision(float $value): string
    {
        $sign = $value < 0 ? '-' : '';
        $magnitude = abs($value);

        // Explicit scientific precision is locale-independent and needs at most 17 significant digits for binary64.
        for ($places = 0; $places < 17; $places++) {
            $candidate = sprintf('%.*e', $places, $magnitude);
            $rounded = (float) $candidate;
            if ($rounded === $magnitude) {
                return $sign.$candidate;
            }

            // At a power of two the wider upper rounding interval can contain the next decimal candidate.
            if ($rounded < $magnitude) {
                [$coefficient, $exponent] = explode('e', $candidate, 2);
                $nextDigits = str_increment($coefficient[0].str_replace('.', '', substr($coefficient, 1)));
                $next = $nextDigits.'e'.((int) $exponent - $places);
                if ((float) $next === $magnitude) {
                    return $sign.$next;
                }
            }
        }

        throw new LogicException('Could not round-trip a finite binary64 number.');
    }
}
