<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchConcurrencyTest extends TestCase
{
    public function testSearchAndDetailSeeCommittedStateWhileAnActualSyncHoldsTheWriteLock(): void
    {
        $h = new SyncHarness();
        $directory = sys_get_temp_dir() . '/tidkula-search-reader-' . bin2hex(random_bytes(6));
        (new Filesystem())->mkdir($directory);
        $worker = null;
        try {
            $first = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame('ok', $h->sync()->run($first)->outcome->value);
            $descriptor = file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json');
            self::assertIsString($descriptor);
            $h->set('https://publisher-two.example/date/service', str_replace(
                'publisher.example',
                'publisher-two.example',
                $descriptor,
            ), type: 'application/ld+json');
            $second = $h->sources->load('https://publisher-two.example/date/service', 'https://publisher-two.example/date');
            $db = $h->database->connection();
            $db->executeStatement('CREATE TRIGGER pause_search_writer BEFORE UPDATE OF last_change'
                . ' ON tidkula_feed_state BEGIN SELECT tidkula_pause(); END');
            $path = $db->getParams()['path'] ?? throw new LogicException('This test requires an on-disk index.');
            $worker = new Process([PHP_BINARY, dirname(__DIR__) . '/Support/sync_writer.php', $path, (string) $second,
                $directory . '/held', $directory . '/release', '-']);
            $worker->start();
            $deadline = hrtime(true) + 2_000_000_000;
            while (!is_file($directory . '/held') && $worker->isRunning() && hrtime(true) < $deadline) {
                usleep(5000);
            }
            self::assertFileExists($directory . '/held', $worker->getErrorOutput());
            self::assertTrue($worker->isRunning());
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test-secret');
            $before = $h->snapshot();
            $db->executeStatement('PRAGMA query_only = ON');
            self::assertCount(8, $search->query(Query::parse(''))->items);
            self::assertCount(1, $search->query(Query::parse('id=' . rawurlencode(SyncHarness::PUBLISHER
                . '/publications/39c3')))->items);
            self::assertSame($before, $h->snapshot());
            self::assertTrue($worker->isRunning());
            $db->executeStatement('PRAGMA query_only = OFF');
            file_put_contents($directory . '/release', 'commit');
            self::assertSame(0, $worker->wait(), $worker->getErrorOutput());
            self::assertCount(16, $search->query(Query::parse(''))->items);
        } finally {
            file_put_contents($directory . '/release', 'cleanup');
            $worker?->stop(0);
            $h->close();
            (new Filesystem())->remove($directory);
        }
    }
}
