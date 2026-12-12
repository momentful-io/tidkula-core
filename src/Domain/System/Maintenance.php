<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\System;

use DateTimeZone;
use InvalidArgumentException;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\System\CleanupPosition;
use Tidkula\Core\Api\System\MaintenanceResult;
use Tidkula\Core\Infrastructure\Persistence\MaintenanceRepository;

/** @internal One administrator-sized step; no scheduler or unbounded sweep. */
final readonly class Maintenance
{
    public function __construct(
        private MaintenanceRepository $repository,
        private ClockInterface $clock,
        private Retention $retention = new Retention(),
        private int $batch = 100,
    ) {
        if ($batch < 1) {
            throw new InvalidArgumentException('expiry.maintenance_batch must be positive.');
        }
    }
    public function run(?CleanupPosition $after = null): MaintenanceResult
    {
        return $this->repository->maintain($this->clock->now()->setTimezone(new DateTimeZone(
            'UTC',
        )), $this->batch, $this->retention, $after);
    }
}
