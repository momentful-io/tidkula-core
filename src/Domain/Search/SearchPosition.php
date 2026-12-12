<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

/** @internal */
final readonly class SearchPosition
{
    public function __construct(
        public int $id,
        public int $sortUndated,
        public int $sortStart,
        public ?string $uri = null,
    ) {}
}
