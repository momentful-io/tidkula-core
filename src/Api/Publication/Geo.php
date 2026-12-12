<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Geo
{
    public function __construct(
        public float $latitude,
        public float $longitude,
    ) {}
}
