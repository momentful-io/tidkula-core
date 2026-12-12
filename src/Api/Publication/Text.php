<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api An original untagged string or explicit language variants; never relabel a string. */
final readonly class Text
{
    /**
     * @param array<string, string> $variants
     */
    public function __construct(
        public ?string $value,
        public array $variants = [],
    ) {}
}
