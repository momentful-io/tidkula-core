<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
final readonly class ReceivedFeedResponse
{
    /**
     * @param list<ReceivedFeedItem> $items
     */
    public function __construct(
        public string $license,
        public string $next,
        public array $items,
    ) {}
}
