<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

/** @api Count is capped, never an index-wide total. Empty results have lastPage=1. */
final readonly class BrowsePage
{
    /** @param list<BrowseItem> $items */
    public function __construct(public array $items, public int $page, public int $lastPage, public int $count) {}
}
