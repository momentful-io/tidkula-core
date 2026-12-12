<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use InvalidArgumentException;
use stdClass;
use Tidkula\Core\Api\Publication\Text;

/** @internal Derived text only: never replace an original Publication's wire representation. */
final class TextRules
{
    public static function view(string|stdClass $value): Text
    {
        return is_string($value) ? new Text($value) : new Text(null, get_object_vars($value));
    }

    public static function configuredName(mixed $value): Text
    {
        $variants = is_string($value) ? ['und' => $value] : $value;
        if (!is_array($variants) || [] === $variants || count($variants) > 16) {
            throw new InvalidArgumentException('A service/display name needs a string or 1..16 language variants.');
        }
        foreach ($variants as $language => $name) {
            if (!is_string($name) || !mb_check_encoding($name, 'UTF-8')
                || mb_strlen($name, 'UTF-8') < 1 || mb_strlen($name, 'UTF-8') > 256
                || strlen((string) $language) > 128
                || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', (string) $language)) {
                throw new InvalidArgumentException(
                    'Name values use 1..256 Unicode characters and lowercase language tags.',
                );
            }
        }
        return is_string($value) ? new Text($value) : new Text(null, $variants);
    }

    /** @return array<string|int, string> */
    public static function languages(string|stdClass $text): array
    {
        if (is_string($text)) {
            return ['und' => $text];
        }
        $variants = [];
        foreach (get_object_vars($text) as $language => $value) {
            if (!is_string($value)) {
                throw new InvalidArgumentException('TextRules variants must be strings.');
            }
            $variants[$language] = $value;
        }

        return $variants;
    }
}
