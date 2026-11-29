<?php

declare(strict_types=1);

namespace Tariffler\Core\Data;

use InvalidArgumentException;
use stdClass;

/** @internal Digest format v1: RFC 8785 and SHA-256. */
final class CanonicalJson
{
    public static function digest(mixed $value): string
    {
        return hash('sha256', self::encode($value));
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
        return match (true) {
            $value instanceof Ref => self::object([
                'namespace' => $value->namespace,
                'type' => $value->type,
                'external_id' => $value->externalId,
            ]),
            $value instanceof stdClass => self::object(get_object_vars($value)),
            is_array($value) => array_is_list($value)
                ? '['.implode(',', array_map(self::encode(...), $value)).']'
                : self::object($value),
            is_int($value) => self::integer($value),
            is_float($value) => self::number($value),
            is_string($value), is_bool($value), $value === null => json_encode(
                $value,
                JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_LINE_TERMINATORS,
            ),
            default => throw new InvalidArgumentException('Value is not representable as canonical JSON.'),
        };
    }

    /** @param array<array-key, mixed> $members */
    private static function object(array $members): string
    {
        uksort($members, static fn (int|string $left, int|string $right): int => strcmp(
            mb_convert_encoding((string) $left, 'UTF-16BE', 'UTF-8'),
            mb_convert_encoding((string) $right, 'UTF-16BE', 'UTF-8'),
        ));

        $encoded = [];
        foreach ($members as $key => $value) {
            $encoded[] = self::encode((string) $key).':'.self::encode($value);
        }

        return '{'.implode(',', $encoded).'}';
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

        $precision = ini_set('serialize_precision', '-1');
        try {
            $shortest = json_encode($value, JSON_THROW_ON_ERROR);
        } finally {
            if ($precision !== false) {
                ini_set('serialize_precision', $precision);
            }
        }

        if (! str_contains($shortest, 'e')) {
            return $shortest;
        }

        [$coefficient, $exponent] = explode('e', $shortest, 2);
        $exponent = (int) $exponent;
        $coefficient = str_ends_with($coefficient, '.0') ? substr($coefficient, 0, -2) : $coefficient;
        if ($exponent < -6 || $exponent >= 21) {
            return $coefficient.'e'.($exponent >= 0 ? '+' : '').$exponent;
        }

        $sign = $value < 0 ? '-' : '';
        $digits = str_replace('.', '', ltrim($coefficient, '-'));
        $point = $exponent + 1;

        if ($point <= 0) {
            return $sign.'0.'.str_repeat('0', -$point).$digits;
        }

        if ($point >= strlen($digits)) {
            return $sign.str_pad($digits, $point, '0');
        }

        return $sign.substr($digits, 0, $point).'.'.substr($digits, $point);
    }
}
