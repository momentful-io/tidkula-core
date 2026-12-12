<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Location
{
    public function __construct(
        public ?Text $name = null,
        public ?Address $address = null,
        public ?Geo $geo = null,
    ) {}
}
