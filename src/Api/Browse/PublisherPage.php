<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

use Tidkula\Core\Api\Source\SourceInfo;

/** @api */
final readonly class PublisherPage
{
    /** @param list<SourceInfo> $items */
    public function __construct(public array $items, public int $page, public int $lastPage, public int $count) {}
}
