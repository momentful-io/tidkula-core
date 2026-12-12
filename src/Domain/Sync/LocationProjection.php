<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
final readonly class LocationProjection
{
    public function __construct(
        public ?string $countryCode = null,
        public ?string $region = null,
        public ?string $postalCode = null,
        public ?string $locality = null,
        public ?float $latitude = null,
        public ?float $longitude = null,
    ) {}
}
