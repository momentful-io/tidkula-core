<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Media
{
    public function __construct(
        public MediaRole $role,
        public string $url,
        public string $mediaType,
        public ?int $width = null,
        public ?int $height = null,
        public ?Text $alt = null,
    ) {}
}
