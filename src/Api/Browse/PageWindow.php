<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

use Tidkula\Core\Api\Exception\InvalidQuery;

/** @api A capped numbered window; count and offset never exceed capacity. */
final readonly class PageWindow
{
    public int $capacity;
    public int $offset;
    public function __construct(public int $page = 1, public int $perPage = 250, public int $maxPages = 100)
    {
        if ($perPage < 1 || $maxPages < 1 || $perPage > intdiv(PHP_INT_MAX - 1, $maxPages)
            || $page < 1 || $page > $maxPages) {
            throw new InvalidQuery('Invalid page.');
        }
        $this->capacity = $perPage * $maxPages;
        $this->offset = ($page - 1) * $perPage;
    }
}
