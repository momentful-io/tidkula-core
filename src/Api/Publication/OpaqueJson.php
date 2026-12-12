<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api Bounded opaque extension/selector JSON; interpreted only by its declared profile. */
final readonly class OpaqueJson
{
    public function __construct(
        public string $canonicalJson,
    ) {}
}
