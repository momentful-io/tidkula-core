<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

use Tidkula\Core\Api\Publication\Publication;

/** @api A local transport removal has no data; original withdrawals are updated items. */
final readonly class FeedItem
{
    public function __construct(public string $id, public int $modified, public ?Publication $data) {}
}
