<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Export;

use DateTimeImmutable;
use DateTimeZone;
use LogicException;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class FeedSnapshotTest extends TestCase
{
    public function testCommittedWriterAfterReadSnapshotRemainsVisibleOnNextCursor(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $before = $h->change();
            $path = $h->database->connection()->getParams()['path'] ?? throw new LogicException('On-disk fixture required.');
            $writer = new Database($path);
            $clock = new class ($writer) implements ClockInterface {
                private int $calls = 0;
                public function __construct(private Database $writer) {}
                public function now(): DateTimeImmutable
                {
                    if (2 === ++$this->calls) {
                        // Same transaction/counter path used by actual sync, on an independent WAL connection.
                        $this->writer->immediate(static function ($db): void {
                            $last = (int) $db->fetchOne('SELECT last_change FROM tidkula_feed_state WHERE id=1');
                            $db->executeStatement('UPDATE tidkula_feed_state SET last_change=? WHERE id=1', [$last + 1]);
                            $db->executeStatement("UPDATE tidkula_source_item SET present=0 WHERE publication_id=1");
                            $db->executeStatement("UPDATE tidkula_publication SET export_state='deleted',hidden_reason='no-source',export_change=? WHERE id=1", [$last + 1]);
                        });
                    }
                    return new DateTimeImmutable('2026-12-06T12:00:00Z');
                }
                public function sleep(float|int $seconds): void {}
                public function withTimeZone(DateTimeZone|string $timezone): static
                {
                    return $this;
                }
            };
            $feed = ExportFactory::feed($h, clock: $clock);
            $epoch = $feed->describe()->feeds[0]->epoch;
            $page = $feed->read(FeedRequest::parse($epoch));
            self::assertCount(8, $page->items);
            foreach ($page->items as $item) {
                self::assertNotNull($item->data);
                self::assertLessThanOrEqual($before, $item->modified);
            }
            $after = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $before));
            self::assertCount(1, $after->items);
            self::assertNull($after->items[0]->data);
            self::assertSame($before + 1, $after->items[0]->modified);
            $writer->connection()->close();
        } finally {
            $h->close();
        }
    }
}
