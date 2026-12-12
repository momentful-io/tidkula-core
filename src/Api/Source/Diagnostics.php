<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

/** @api */
final readonly class Diagnostics
{
    public function __construct(
        public ?string $detail = null,
        public ?string $debug = null,
    ) {}
}
