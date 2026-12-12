<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Address
{
    public function __construct(
        public ?string $streetAddress = null,
        public ?string $postalCode = null,
        public ?string $addressLocality = null,
        public ?string $addressRegion = null,
        public ?string $addressCountry = null,
    ) {}
}
