<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\System;

/** @api Explicit schema administration and bounded local maintenance. */
interface SystemApi
{
    public function setup(string $publicBaseUri): bool;
    public function checkSearchIndex(bool $rebuild = false): void;
    public function maintain(?CleanupPosition $after = null): MaintenanceResult;
}
