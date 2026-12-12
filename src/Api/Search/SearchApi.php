<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Search;

/** @api Read-only queries with bounded paging and current-clock visibility. */
interface SearchApi
{
    public function query(SearchRequest $query): SearchResponse;
}
