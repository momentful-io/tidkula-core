<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api;

use DateTimeImmutable;
use Tidkula\Core\Api\Exception\InvalidDocument;

/** @api Shared fixed wire values and primitive URI/timestamp validation. */
final class Wire
{
    public const BASE = 'https://momentful.io/date/';
    public const MAX_INTEGER = 9007199254740991;
    public const MAX_FEED_URL = 8000;

    public static function origin(string $uri, int $maxLength = 2048): string
    {
        $parts = parse_url($uri);
        if (false === $parts || strlen($uri) > $maxLength || !filter_var($uri, FILTER_VALIDATE_URL)
            || 'https' !== ($parts['scheme'] ?? '') || !isset($parts['host'])
            || strtolower($parts['host']) !== $parts['host'] || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['fragment']) || 443 === ($parts['port'] ?? null)
            || preg_match('/[\x00-\x20\x7f\\\\]/', $uri)
            || preg_match('/%(?![0-9A-Fa-f]{2})/', $uri)) {
            throw new InvalidDocument('invalid-uri', 'Expected a canonical HTTPS URI without credentials or fragment.');
        }

        $host = $parts['host'];
        if (str_starts_with($host, '[')) {
            $packed = inet_pton(substr($host, 1, -1));
            if (false === $packed) {
                throw new InvalidDocument('invalid-uri', 'Invalid IPv6 authority.');
            }
            $host = '[' . inet_ntop($packed) . ']';
        }

        return 'https://' . $host . (isset($parts['port']) ? ':' . $parts['port'] : '');
    }

    public static function timestamp(string $value): DateTimeImmutable
    {
        $pattern = '/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-5][0-9]'
            . '(?:Z|[+-](?:[01][0-9]|2[0-3]):[0-5][0-9])\z/D';
        if (!preg_match($pattern, $value) || str_ends_with($value, '-00:00')) {
            throw new InvalidDocument('invalid-time', 'Expected a DATE timestamp with a known offset.');
        }
        $time = DateTimeImmutable::createFromFormat('!Y-m-d\TH:i:sP', $value);
        $errors = DateTimeImmutable::getLastErrors();
        if (false === $time || (false !== $errors && ($errors['warning_count'] || $errors['error_count']))) {
            throw new InvalidDocument('invalid-time', 'Invalid calendar date or clock time.');
        }

        return $time;
    }

}
