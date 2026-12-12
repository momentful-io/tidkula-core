<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\System;

use Tidkula\Core\Api\System\CleanupPosition;
use Tidkula\Core\Api\System\MaintenanceResult;
use Tidkula\Core\Api\System\SystemApi;
use Tidkula\Core\Domain\ApiCall;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;

/** @internal Explicit setup and maintenance share one operational topic. */
final readonly class SystemService implements SystemApi
{
    public function __construct(private DatabaseSetup $setup, private Maintenance $maintenance) {}
    public function setup(string $publicBaseUri): bool
    {
        return ApiCall::run(fn(): bool => $this->setup->install($publicBaseUri));
    }
    public function checkSearchIndex(bool $rebuild = false): void
    {
        ApiCall::run(function () use ($rebuild): void {
            $this->setup->checkSearchIndex($rebuild);
        });
    }
    public function maintain(?CleanupPosition $after = null): MaintenanceResult
    {
        return ApiCall::run(function () use ($after): MaintenanceResult {
            $this->setup->requireInstalled();
            return $this->maintenance->run($after);
        });
    }
}
