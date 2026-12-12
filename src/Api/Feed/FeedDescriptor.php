<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

/** @api */
final readonly class FeedDescriptor
{
    public function __construct(
        public string $id,
        public string $url,
        public string $epoch,
        public string $profile,
        public int $minCursor,
        public int $pollInterval,
    ) {}
}
