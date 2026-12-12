<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SyncHarness;

final class ConcurrentSyncTest extends TestCase
{
    public function testSecondWriterCannotPublishAFeedNumberBeforeTheLockHolderCommits(): void
    {
        $h = new SyncHarness();
        $signals = sys_get_temp_dir() . '/tidkula-writers-' . bin2hex(random_bytes(8));
        (new Filesystem())->mkdir($signals);
        $a = $b = null;
        try {
            $first = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $descriptor = str_replace('publisher.example', 'publisher-two.example', (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
            $h->set('https://publisher-two.example/date/service', $descriptor, type: 'application/ld+json');
            $second = $h->sources->load('https://publisher-two.example/date/service', 'https://publisher-two.example/date');
            $db = $h->database->connection();
            $db->executeStatement('CREATE TRIGGER pause_counter BEFORE UPDATE OF last_change ON tidkula_feed_state BEGIN SELECT tidkula_pause(); END');
            $params = $db->getParams();
            self::assertArrayHasKey('path', $params);
            $path = $params['path'] ?? throw new LogicException('An on-disk database path is required for the worker.');
            $worker = dirname(__DIR__) . '/Support/sync_writer.php';
            $a = new Process([PHP_BINARY, $worker, $path, (string) $first, $signals . '/held', $signals . '/release', '-']);
            $a->start();
            $this->awaitFile($signals . '/held', $a);
            $b = new Process([PHP_BINARY, $worker, $path, (string) $second, '-', '-', $signals . '/second-fetched']);
            $b->start();
            $this->awaitFile($signals . '/second-fetched', $b);
            self::assertTrue($a->isRunning());
            self::assertTrue($b->isRunning());
            self::assertSame(0, $h->change(), 'No uncommitted reservation may be visible to a reader.');
            file_put_contents($signals . '/release', 'commit');
            self::assertSame(0, $a->wait(), $a->getErrorOutput());
            self::assertSame(0, $b->wait(), $b->getErrorOutput());
            self::assertSame('', $a->getErrorOutput());
            self::assertSame('', $b->getErrorOutput());
            self::assertSame(16, $h->change());
            $range = static fn(int $id): array => $db->fetchNumeric('SELECT MIN(p.export_change), MAX(p.export_change) FROM tidkula_publication p JOIN tidkula_source_item i ON i.publication_id = p.id WHERE i.source_id = ?', [$id]) ?: [];
            self::assertSame([1, 8], $range($first));
            self::assertSame([9, 16], $range($second));
        } finally {
            file_put_contents($signals . '/release', 'cleanup');
            $a?->stop(0);
            $b?->stop(0);
            $h->close();
            (new Filesystem())->remove($signals);
        }
    }

    private function awaitFile(string $file, Process $process): void
    {
        $deadline = hrtime(true) + 2_000_000_000;
        while (!is_file($file) && $process->isRunning() && hrtime(true) < $deadline) {
            usleep(5000);
        }
        self::assertFileExists($file, $process->getErrorOutput());
    }
}
