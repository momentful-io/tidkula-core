<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

/** @api Public discovery and local transport export. */
interface FeedApi
{
    public function describe(): ServiceDescriptor;
    public function read(FeedRequest $request): FeedResponse;
    public function rotate(): void;
}
