<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\System\SystemApi;
use Tidkula\Core\Domain\Sync\SourceService;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Domain\System\SystemService;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

final class SourceFactory
{
    /** @param list<array<string,mixed>> $configuration */
    public static function api(
        SyncHarness $h,
        ?SourceSync $sync = null,
        bool $errorDetail = true,
        bool $debug = false,
        array $configuration = [],
    ): SourceApi {
        return new SourceService($h->sources, $sync ?? $h->sync(), new SourceRepository($h->database, $h->store), $errorDetail, $debug, $configuration);
    }
    public static function system(SyncHarness $h): SystemApi
    {
        return new SystemService(new DatabaseSetup($h->database), ExportFactory::maintenance($h));
    }
}
