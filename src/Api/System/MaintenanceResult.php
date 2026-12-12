<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\System;

/** @api Counts include every inspected path/payload; protected payloads are excluded before cleanup batches. */
final readonly class MaintenanceResult
{
    public function __construct(
        public int $reconciled,
        public int $examined,
        public int $purged,
        public bool $more,
        public ?CleanupPosition $next = null,
    ) {}
}
