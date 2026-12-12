<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

/** @api */
final readonly class SyncResult
{
    public function __construct(
        public SyncOutcome $outcome,
        public int $pages = 0,
        public int $items = 0,
        public ?string $error = null,
        public Diagnostics $diagnostics = new Diagnostics(),
    ) {}
}
