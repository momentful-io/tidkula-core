<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Relation
{
    public function __construct(
        public string $predicate,
        public string $target,
    ) {}
}
