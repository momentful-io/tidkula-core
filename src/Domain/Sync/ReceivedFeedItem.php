<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use Tidkula\Core\Api\Publication\Publication;

/** @internal */
final readonly class ReceivedFeedItem
{
    public function __construct(
        public string $id,
        public int $modified,
        public TransportState $state,
        public ?Publication $data = null,
    ) {}
}
