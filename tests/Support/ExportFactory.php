<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Domain\Export\Feed;
use Tidkula\Core\Domain\Export\FeedSettings;
use Tidkula\Core\Domain\System\Maintenance;
use Tidkula\Core\Domain\System\Retention;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\FeedRepository;
use Tidkula\Core\Infrastructure\Persistence\MaintenanceRepository;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

final class ExportFactory
{
    public static function repository(SyncHarness $h): MaintenanceRepository
    {
        return new MaintenanceRepository($h->database, $h->store, new SourceRepository($h->database, $h->store));
    }
    public static function feed(
        SyncHarness $h,
        int $batch = 100,
        int $page = 100,
        ?ClockInterface $clock = null,
        ?string $license = 'https://license.example/terms',
    ): Feed {
        return new Feed(
            new FeedRepository($h->database, new DatabaseSetup($h->database)),
            self::repository($h),
            $clock ?? $h->clock,
            new FeedSettings($license, $page),
            $batch,
        );
    }
    public static function maintenance(SyncHarness $h, Retention $retention = new Retention(), int $batch = 100): Maintenance
    {
        return new Maintenance(self::repository($h), $h->clock, $retention, $batch);
    }
}
