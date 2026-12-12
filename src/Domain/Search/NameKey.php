<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use Normalizer;
use Tidkula\Core\Api\Publication\Text;

/** @internal One deterministic key: default variant, und, then first language key. */
final class NameKey
{
    public static function text(Text $text, ?string $default = null): string
    {
        $variants = $text->variants;
        ksort($variants, SORT_STRING);
        $value = $text->value ?? $variants[$default ?? ''] ?? $variants['und'] ?? reset($variants);
        return self::fold(false === $value ? '' : $value);
    }
    public static function fold(string $text): string
    {
        $text = mb_convert_case($text, MB_CASE_FOLD, 'UTF-8');
        return (string) preg_replace('/\p{M}+/u', '', Normalizer::normalize($text, Normalizer::FORM_D) ?: $text);
    }
}
