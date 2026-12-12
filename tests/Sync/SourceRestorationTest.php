<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SourceRestorationTest extends TestCase
{
    public function testLargeRecoveryUsesABoundedFirstStepAndResumesWithoutPartialFeedData(): void
    {
        $h = new SyncHarness(new SourcePolicy(true, 1, 1));
        try {
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $items = [];
            for ($number = 1;$number <= 200;++$number) {
                $publication = $h->publication('39c3');
                $publication->id = SyncHarness::PUBLISHER . '/publications/record-' . $number;
                $items[] = $h->updated($publication, $number);
            }
            $h->page(SyncHarness::FEED, array_slice($items, 0, 100));
            $h->page(SyncHarness::FEED . '?afterChangeNumber=100', array_slice($items, 100));
            $h->page(SyncHarness::FEED . '?afterChangeNumber=200', []);
            self::assertSame('ok', $h->sync()->run($source)->outcome->value);
            $h->set(SyncHarness::FEED . '?afterChangeNumber=200', 'bad');
            $h->clock->modify('+1 day');
            self::assertSame('error', $h->sync()->run($source)->outcome->value);
            $feed = ExportFactory::feed($h);
            $epoch = $feed->describe()->feeds[0]->epoch;
            for ($step = 0;$step < 4;++$step) {
                try {
                    $feed->read(FeedRequest::parse($epoch));
                    break;
                } catch (CoreException $error) {
                    self::assertSame(503, $error->status);
                }
            }
            $before = $h->change();
            self::assertSame(400, $before);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=200', []);
            $h->clock->modify('+1 day');
            self::assertSame('ok', $h->sync()->run($source)->outcome->value);
            self::assertNull($h->source($source)['hidden_since']);
            self::assertSame(100, $h->source($source)['visibility_after_id']);
            self::assertSame($before + 100, $h->change());
            $small = ExportFactory::feed($h, batch: 25);
            for ($step = 0;$step < 4;++$step) {
                try {
                    $small->read(FeedRequest::parse($epoch));
                    self::fail('An incomplete frontier must fail closed.');
                } catch (CoreException $error) {
                    self::assertSame(503, $error->status);
                }
                self::assertSame($before + 100 + 25 * ($step + 1), $h->change());
            }
            $page = $small->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $before));
            self::assertCount(100, $page->items);
            foreach ($page->items as $item) {
                self::assertNotNull($item->data);
            }
            self::assertNull($h->source($source)['visibility_after_id']);
        } finally {
            $h->close();
        }
    }
    public function testHiddenRebuildVisitsMissingOldPathsBeforeRetiringThemInBoundedBatches(): void
    {
        $h = new SyncHarness(new SourcePolicy(true, 1, 1), visibilityBatch: 1);
        try {
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($source);
            $h->set(SyncHarness::FEED . '?afterChangeNumber=108', 'bad');
            $h->clock->modify('+1 day');
            $h->sync()->run($source);
            $feed = ExportFactory::feed($h);
            $epoch = $feed->describe()->feeds[0]->epoch;
            $feed->read(FeedRequest::parse($epoch));
            $h->sources->rebuild($source);
            $publication = $h->publication('39c3');
            $publication->revision = 2;
            $publication->updated = '2026-12-07T12:00:00Z';
            $h->page(SyncHarness::FEED, [$h->updated($publication, 109)]);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
            self::assertSame('partial', $h->sync(maxPages: 1)->run($source)->outcome->value);
            $before = $h->change();
            self::assertSame('ok', $h->sync()->run($source)->outcome->value);
            self::assertLessThanOrEqual(1, $h->change() - $before);
            $connection = $h->database->connection();
            self::assertGreaterThanOrEqual(8, (int) $connection->fetchOne('SELECT count(*) FROM tidkula_source_item'));
            $maintenance = ExportFactory::maintenance($h, batch: 2);
            $position = null;
            for ($step = 0;$step < 10;++$step) {
                $paths = (int) $connection->fetchOne('SELECT count(*) FROM tidkula_source_item');
                $result = $maintenance->run($position);
                self::assertLessThanOrEqual(2, $result->reconciled + $result->examined);
                self::assertLessThanOrEqual(2, $paths - (int) $connection->fetchOne('SELECT count(*) FROM tidkula_source_item'));
                $position = $result->next;
                if (!$result->more) {
                    break;
                }
            }
            self::assertNull($h->source($source)['visibility_after_id']);
            self::assertSame(1, (int) $connection->fetchOne('SELECT count(*) FROM tidkula_source_item'));
            self::assertSame(8, (int) $connection->fetchOne('SELECT count(*) FROM tidkula_publication'));
            $page = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $before));
            self::assertCount(1, $page->items);
            self::assertSame(2, $page->items[0]->data?->revision);
        } finally {
            $h->close();
        }
    }
}
