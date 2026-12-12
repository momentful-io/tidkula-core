<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

/** @internal */
final readonly class FeedIdentity
{
    public function __construct(
        public string $id,
        public string $url,
        public string $epoch,
        public int $lastChange = 0,
    ) {}
}
