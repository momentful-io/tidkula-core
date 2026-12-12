<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Export;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\FeedGone;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class FeedExportTest extends TestCase
{
    private SyncHarness $h;
    protected function setUp(): void
    {
        $this->h = new SyncHarness();
    }
    protected function tearDown(): void
    {
        $this->h->close();
    }
    private function load(): int
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        return $id;
    }
    /** @param array<string,string> $consumer
     * @return array{array<string,string>,int,int} */
    private function consume(array $consumer = [], int $after = 0): array
    {
        $feed = ExportFactory::feed($this->h, page: 3);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $pages = 0;
        do {
            $raw = 'afterChangeNumber=' . $after;
            $page = $feed->read(FeedRequest::parse($epoch, $raw));
            $wire = $this->h->validator->validate((new Responses())->feedResponse($page), 'feedResponse');
            ++$pages;
            // Independent RPDE consumer: no Core transport parser or persistence code.
            foreach ($wire->items as $item) {
                self::assertGreaterThan($after, $item->modified);
                $after = $item->modified;
                if ('deleted' === $item->state) {
                    self::assertFalse(isset($item->data));
                    unset($consumer[$item->id]);
                } else {
                    $consumer[$item->id] = (new CanonicalJson())->encode($item->data);
                }
            }
            if ([] === $wire->items) {
                self::assertSame($feed->describe()->feeds[0]->url . '?' . $raw, $wire->next);
                break;
            }
            self::assertStringEndsWith('?afterChangeNumber=' . $after, $wire->next);
            self::assertLessThan(20, $pages);
        } while (true);
        ksort($consumer);
        return [$consumer,$after,$pages];
    }
    public function testIndependentConsumerConvergesAcrossDuplicatesWithdrawalAndRemoval(): void
    {
        $id = $this->load();
        [$state,$after,$pages] = $this->consume();
        self::assertCount(8, $state);
        self::assertSame(4, $pages);
        $before = $this->h->change();
        $this->h->clock->modify('+1 day');
        $this->h->sync()->run($id);
        self::assertSame($before, $this->h->change());
        $withdrawn = $this->h->validator->validate((string) file_get_contents(dirname(__DIR__) . '/Fixtures/date-protocol/examples/ccc-events/lifecycle/infrastructure-withdrawn.json'));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$this->h->updated($withdrawn, 109)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
        $this->h->clock->modify('+1 day');
        $this->h->sync()->run($id);
        [$state,$after] = $this->consume($state, $after);
        self::assertCount(8, $state);
        self::assertSame((new CanonicalJson())->encode($withdrawn), $state[$withdrawn->id]);
        $this->h->sources->remove($id);
        [$state] = $this->consume($state, $after);
        self::assertSame([], $state);
    }
    public function testReturnedPublicationReplacesItsDeletionBeforeSevenDaysAndAcrossRotation(): void
    {
        $this->h->close();
        $this->h = new SyncHarness(new SourcePolicy(true, 1, 1));
        $id = $this->load();
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        [$initial, $initialAfter] = $this->consume();
        $deletedId = SyncHarness::PUBLISHER . '/publications/39c3-closing';
        $this->h->clock->modify('+1 hour');
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [(object) [
            'id' => $deletedId, 'kind' => 'date-publication', 'modified' => 109, 'state' => 'deleted',
        ]]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        [$continuous, $afterDelete] = $this->consume($initial, $initialAfter);
        self::assertCount(7, $continuous);
        // Day 0: local source policy hides the remaining unchanged originals.
        $this->h->clock->modify('+1 hour');
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=109', '', 503);
        self::assertSame('error', $this->h->sync()->run($id)->outcome->value);
        [$continuous, $hiddenAfter] = $this->consume($continuous, $afterDelete);
        self::assertSame([], $continuous);
        // Day 1: a completed catch-up restores them at their same original revision.
        $this->h->clock->modify('+1 day');
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        [$continuous] = $this->consume($continuous, $hiddenAfter);
        [$delayed] = $this->consume($initial, $initialAfter);
        [$fresh] = $this->consume();
        self::assertCount(7, $continuous);
        self::assertSame($continuous, $delayed);
        self::assertSame($continuous, $fresh);
        foreach ($feed->read(FeedRequest::parse($epoch))->items as $item) {
            self::assertSame($item->id === $deletedId, null === $item->data);
            if (null !== $item->data) {
                self::assertSame(1, $item->data->revision);
            }
        }
        // Day 2: rotation keeps latest state only, including the unsuperseded tombstone.
        $this->h->clock->modify('+1 day');
        $feed->rotate();
        $replacement = $feed->describe()->feeds[0]->epoch;
        self::assertNotSame($epoch, $replacement);
        $items = $feed->read(FeedRequest::parse($replacement))->items;
        self::assertCount(8, $items);
        self::assertCount(8, array_unique(array_map(static fn($item): string => $item->id, $items)));
        foreach ($items as $item) {
            self::assertSame($item->id === $deletedId, null === $item->data);
        }
        [$rotated] = $this->consume();
        self::assertSame($continuous, $rotated);
    }

    public function testShortNonemptyPageIsNotTailAndEmptyTailPreservesExactRequest(): void
    {
        $this->load();
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $page = $feed->read(FeedRequest::parse($epoch));
        self::assertCount(8, $page->items);
        self::assertStringContainsString('afterChangeNumber=', $page->next);
        $raw = 'afterChangeNumber=%39%30%30%37%31%39%39%32%35%34%37%34%30%39%39%31';
        $tail = $feed->read(FeedRequest::parse($epoch, $raw));
        self::assertSame([], $tail->items);
        self::assertSame($feed->describe()->feeds[0]->url . '?' . $raw, $tail->next);
    }
    public function testExpiryBoundaryOffsetsOutageReadOnlySearchAndClockRollback(): void
    {
        $p = $this->h->publication('39c3');
        $p->expires = '2026-12-06T14:00:00+01:00';
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $this->h->sync()->run($id);
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        self::assertCount(1, $feed->read(FeedRequest::parse($epoch))->items);
        $prior = $this->h->change();
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=1', '', 503);
        $this->h->clock->modify('2026-12-06T13:00:00Z');
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'test-search-secret');
        $snapshot = $this->h->snapshot();
        self::assertSame([], $search->query(SearchRequest::parse('id=' . rawurlencode($p->id)))->items);
        self::assertSame($snapshot, $this->h->snapshot());
        $page = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $prior));
        self::assertCount(1, $page->items);
        self::assertNull($page->items[0]->data);
        self::assertGreaterThan($prior, $page->items[0]->modified);
        $deleted = $this->h->change();
        $this->h->clock->modify('-1 second');
        self::assertCount(1, $search->query(SearchRequest::parse(''))->items);
        $restored = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $deleted));
        self::assertCount(1, $restored->items);
        self::assertSame(1, $restored->items[0]->data?->revision);
        self::assertSame((new CanonicalJson())->encode($p), $restored->items[0]->data->canonicalJson);
    }
    public function testDueBacklogNeverReturnsPartialDataAndProgressIsBounded(): void
    {
        $this->load();
        $this->h->database->connection()->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-12-07T12:00:00Z'");
        $this->h->clock->modify('+1 day');
        $feed = ExportFactory::feed($this->h, batch: 2);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $prior = $this->h->change();
        $requests = count($this->h->requests);
        for ($i = 0;$i < 3;++$i) {
            try {
                $feed->read(FeedRequest::parse($epoch));
                self::fail('Backlog must fail closed.');
            } catch (CoreException $e) {
                self::assertSame(503, $e->status);
            }
            self::assertSame($prior + 2 * ($i + 1), $this->h->change());
        }
        $page = $feed->read(FeedRequest::parse($epoch));
        self::assertCount(8, $page->items);
        foreach ($page->items as $item) {
            self::assertNull($item->data);
        }self::assertSame($requests, count($this->h->requests));
    }
    public function testDeadlinePassingBetweenPreparationAndSelectionFailsClosed(): void
    {
        $this->load();
        $this->h->database->connection()->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-12-06T12:00:01Z'");
        $clock = new class implements ClockInterface {
            private int $calls = 0;
            public function now(): DateTimeImmutable
            {
                return new DateTimeImmutable(++$this->calls === 1 ? '2026-12-06T12:00:00Z' : '2026-12-06T12:00:01Z');
            }
            public function sleep(float|int $seconds): void {}
            public function withTimeZone(DateTimeZone|string $timezone): static
            {
                return $this;
            }
        };
        $feed = ExportFactory::feed($this->h, clock: $clock);
        $before = $this->h->change();
        try {
            $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
            self::fail('Expiry raced preparation.');
        } catch (CoreException $e) {
            self::assertSame(503, $e->status);
        }
        self::assertSame($before, $this->h->change());
    }
    public function testFailedReconciliationRollsBackCountersAndAllChanges(): void
    {
        $this->load();
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-12-07T12:00:00Z'");
        $this->h->clock->modify('+1 day');
        $before = $this->h->snapshot();
        $counter = $this->h->change();
        $db->executeStatement("CREATE TRIGGER fail_export BEFORE UPDATE OF export_state ON tidkula_publication WHEN NEW.id=2 BEGIN SELECT RAISE(ABORT,'fixture failure'); END");
        $feed = ExportFactory::feed($this->h);
        try {
            $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
            self::fail('Injected SQL failure.');
        } catch (IndexUnavailable $e) {
            self::assertInstanceOf(Exception::class, $e->getPrevious());
            self::assertStringContainsString('fixture failure', $e->getMessage());
        }
        self::assertSame($counter, $this->h->change());
        self::assertSame($before, $this->h->snapshot());
    }
    public function testFeedRotationPreservesOriginalsAndOldGenerationRequiresRescan(): void
    {
        $this->load();
        $feed = ExportFactory::feed($this->h);
        $old = $feed->describe()->feeds[0];
        $before = $this->h->snapshot(false);
        (new DatabaseSetup($this->h->database))->rotateFeed();
        $new = $feed->describe()->feeds[0];
        self::assertNotSame($old->id, $new->id);
        self::assertNotSame($old->url, $new->url);
        self::assertNotSame($old->epoch, $new->epoch);
        self::assertSame(0, $new->minCursor);
        unset($before['feed_state']);
        $after = $this->h->snapshot(false);
        unset($after['feed_state']);
        self::assertSame($before, $after);
        try {
            $feed->read(FeedRequest::parse($old->epoch));
            self::fail('Old generation.');
        } catch (FeedGone $e) {
            self::assertSame(410, $e->status);
            self::assertSame('https://index.example/date/service', $e->descriptor);
        }
        [$state] = $this->consume();
        self::assertCount(8, $state);
    }
    public function testInvalidCursorAndMissingTermsNeverMutateState(): void
    {
        $this->load();
        $before = $this->h->snapshot();
        foreach (['afterChangeNumber=-1','afterChangeNumber=01','afterChangeNumber=1&afterChangeNumber=2','afterChangeNumber[]=1','q=1','afterChangeNumber=9007199254740992','afterChangeNumber=%GG'] as $raw) {
            try {
                FeedRequest::parse('epoch', $raw);
                self::fail($raw);
            } catch (CoreException $e) {
                self::assertSame(400, $e->status);
            }
        }
        $feed = ExportFactory::feed($this->h, license: null);
        try {
            $feed->read(FeedRequest::parse($before['feed_state'][0]['epoch']));
            self::fail('No invented data license.');
        } catch (CoreException $e) {
            self::assertSame(503, $e->status);
            self::assertSame('temporarily unavailable', $e->publicDetail);
        }
        self::assertSame($before, $this->h->snapshot());
    }
    public function testByteLimitedPagesRetainEveryLargeOriginalAndAdvanceContinuation(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $items = [];
        for ($i = 1;$i <= 20;++$i) {
            $p = $this->h->publication('39c3');
            $p->id = SyncHarness::PUBLISHER . '/publications/large-' . $i;
            $p->extensions = (object) ['urn:test:padding' => str_repeat('x', 60000)];
            $items[] = $this->h->updated($p, $i);
        }
        $this->h->page(SyncHarness::FEED, array_slice($items, 0, 10));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=10', array_slice($items, 10));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=20', []);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $first = $feed->read(FeedRequest::parse($epoch));
        self::assertNotEmpty($first->items);
        self::assertLessThan(20, count($first->items));
        $second = $feed->read(FeedRequest::parse($epoch, (string) parse_url($first->next, PHP_URL_QUERY)));
        self::assertSame(20, count($first->items) + count($second->items));
        foreach ([$first, $second] as $page) {
            $wire = (new Responses())->feedResponse($page);
            self::assertLessThanOrEqual(1048576, strlen($wire));
            self::assertLessThanOrEqual(2097152, strlen($wire));
            self::assertSame($wire, (new CanonicalJson())->encode($this->h->validator->validate($wire, 'feedResponse')));
        }
        $ids = array_map(static fn($i): string => $i->id, [...$first->items,...$second->items]);
        self::assertCount(20, array_unique($ids));
    }

}
