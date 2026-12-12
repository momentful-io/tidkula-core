<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Search;

use Tidkula\Core\Api\Publication\Publication;

/** @api */
final readonly class SearchResponse
{
    /**
     * @param list<Publication> $items
     */
    public function __construct(
        public string $id,
        public string $asOf,
        public string $timezone,
        public array $items,
        public ?string $next = null,
        public ?string $nextCursor = null,
    ) {}
}
