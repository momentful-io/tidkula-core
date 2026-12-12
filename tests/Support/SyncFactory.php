<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Random\Randomizer;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Sync\Projection;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** Test dependency assembly only, with the same production workflows and repositories. */
final class SyncFactory
{
    public static function sources(
        Database $db,
        BoundedHttpClient $http,
        WireValidator $validator,
        PublicationRepository $store,
        ClockInterface $clock,
    ): Sources {
        return new Sources(new SourceRepository($db, $store), $http, new Documents($validator), $clock);
    }

    public static function sync(
        Database $db,
        Sources $sources,
        PublicationRepository $store,
        WireValidator $validator,
        BoundedHttpClient $http,
        ClockInterface $clock,
        int $maxPages = 100,
        float $maxSeconds = 60,
        int $retryDelaySeconds = 60,
        int $maxRetryDelaySeconds = 86400,
        ?Randomizer $random = null,
        bool $errorDetail = true,
        bool $debug = false,
    ): SourceSync {
        return new SourceSync(
            new SourceRepository($db, $store),
            $sources,
            new Projection(),
            new Documents($validator),
            $http,
            $clock,
            $maxPages,
            $maxSeconds,
            $retryDelaySeconds,
            $maxRetryDelaySeconds,
            $random,
            $errorDetail,
            $debug,
        );
    }
}
