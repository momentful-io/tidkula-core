<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Wire;

/** @internal RFC 8785, applied to decoded JSON (objects stay stdClass, arrays stay lists). */
final class CanonicalJson
{
    public const MAX_INTEGER = Wire::MAX_INTEGER;

    public function encode(mixed $value): string
    {
        if ($value instanceof stdClass) {
            $keys = array_map(strval(...), array_keys(get_object_vars($value)));
            usort($keys, static fn(string $a, string $b): int => strcmp(
                mb_convert_encoding($a, 'UTF-16BE', 'UTF-8'),
                mb_convert_encoding($b, 'UTF-16BE', 'UTF-8'),
            ));
            $pairs = [];
            foreach ($keys as $key) {
                $pairs[] = $this->encode($key) . ':' . $this->encode($value->{$key});
            }

            return '{' . implode(',', $pairs) . '}';
        }
        if (is_array($value) && array_is_list($value)) {
            return '[' . implode(',', array_map($this->encode(...), $value)) . ']';
        }
        if (is_float($value)) {
            return $this->number($value);
        }
        if (is_int($value) && ($value > self::MAX_INTEGER || $value < -self::MAX_INTEGER)) {
            throw new InvalidDocument('unsafe-number', 'JSON integer is outside the interoperable range.');
        }
        if (null === $value || is_bool($value) || is_int($value) || is_string($value)) {
            return json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_UNICODE
                | JSON_UNESCAPED_SLASHES | JSON_UNESCAPED_LINE_TERMINATORS);
        }

        throw new InvalidDocument('invalid-json', 'Canonicalization requires decoded JSON values.');
    }

    private function number(float $value): string
    {
        if (!is_finite($value)) {
            throw new InvalidDocument('unsafe-number', 'JSON numbers must be finite.');
        }
        if (0.0 === $value) {
            return '0';
        }

        // PHP's dtoa supplies shortest round-trip digits. JCS uses ECMAScript's
        // decimal/exponent placement, which differs from PHP's JSON formatter.
        $precision = ini_get('serialize_precision');
        ini_set('serialize_precision', '-1');
        try {
            $raw = json_encode(abs($value), JSON_THROW_ON_ERROR);
        } finally {
            ini_set('serialize_precision', (string) $precision);
        }
        $parts = explode('e', $raw);
        $mantissa = $parts[0];
        $point = strpos($mantissa, '.');
        $exponent = (int) ($parts[1] ?? '0') + (false === $point ? strlen($mantissa) : $point) - 1;
        $digits = str_replace('.', '', $mantissa);
        $leading = strlen($digits) - strlen(ltrim($digits, '0'));
        $exponent -= $leading;
        $digits = rtrim(substr($digits, $leading), '0');
        $sign = $value < 0 ? '-' : '';
        if ($exponent >= 21 || $exponent < -6) {
            return $sign . $digits[0] . (strlen($digits) > 1 ? '.' . substr($digits, 1) : '')
                . 'e' . ($exponent >= 0 ? '+' : '') . $exponent;
        }
        if ($exponent < 0) {
            return $sign . '0.' . str_repeat('0', -$exponent - 1) . $digits;
        }
        $position = $exponent + 1;

        return $sign . (strlen($digits) <= $position
            ? str_pad($digits, $position, '0')
            : substr($digits, 0, $position) . '.' . substr($digits, $position));
    }
}
