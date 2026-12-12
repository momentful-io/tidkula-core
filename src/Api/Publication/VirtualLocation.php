<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class VirtualLocation
{
    public function __construct(
        public string $url,
        public ?Text $name = null,
        public string $type = 'VirtualLocation',
    ) {}
}
