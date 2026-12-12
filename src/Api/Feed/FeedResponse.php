<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

/** @api */
final readonly class FeedResponse
{
    /** @param list<FeedItem> $items */
    public function __construct(public string $license, public string $next, public array $items) {}
}
