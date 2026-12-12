<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

use Tidkula\Core\Api\Source\SourceInfo;

/** @api Read-only, live visibility, bounded counts and numbered pages for local discovery. */
interface BrowseApi
{
    public function page(BrowseRequest $request): BrowsePage;
    public function publishers(PageWindow $window = new PageWindow(), bool $descending = false): PublisherPage;
    public function publisher(string $id): ?SourceInfo;
}
