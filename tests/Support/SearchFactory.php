<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Domain\CoreService;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Search\Browse;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\SearchCursor;
use Tidkula\Core\Infrastructure\Persistence\BrowseRepository;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;

/** Test dependency assembly; every query executes the production service/repository. */
final class SearchFactory
{
    public static function create(
        Database $database,
        DatabaseSetup $setup,
        ClockInterface $clock,
        string $cursorSecret,
        int $cursorLifetimeSeconds = 900,
        int $workBudget = 1000000,
        CanonicalJson $canonical = new CanonicalJson(),
        LoggerInterface $logger = new NullLogger(),
        int $probeRows = 4096,
    ): Search {
        return new Search(
            new SearchRepository($database, $setup, $workBudget, $probeRows),
            $clock,
            new SearchCursor($cursorSecret, $cursorLifetimeSeconds),
            new Originals($canonical),
            new Responses($canonical),
            $logger,
        );
    }
    public static function core(SyncHarness $h, Search $search): Core
    {
        return new CoreService(
            SourceFactory::api($h),
            $search,
            ExportFactory::feed($h),
            SourceFactory::system($h),
            new Browse(new BrowseRepository($h->database), new SearchRepository($h->database, new DatabaseSetup($h->database)), $h->clock, new NullLogger()),
        );
    }
}
