<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\System\Retention;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class PayloadRetentionTest extends TestCase
{
    private SyncHarness $h;
    private int $source;
    private stdClass $original;
    protected function setUp(): void
    {
        $this->h = new SyncHarness();
        $this->source = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->original = $this->h->publication('39c3');
        $this->original->expires = '2026-12-07T12:00:00Z';
        $this->original->revision = 2;
        $this->h->page(SyncHarness::FEED, [$this->h->updated($this->original, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $this->h->sync()->run($this->source);
        $this->h->clock->modify('+1 day');
    }
    protected function tearDown(): void
    {
        $this->h->close();
    }
    public function testRetentionBoundaryPurgesEveryProjectionAndKeepsRevisionAndTransportMarkers(): void
    {
        $before = $this->h->row('39c3');
        $maintenance = ExportFactory::maintenance($this->h, new Retention(365));
        $result = $maintenance->run();
        self::assertSame(0, $result->purged);
        self::assertSame($before['publication_json'], $this->h->row('39c3')['publication_json']);
        $this->h->clock->modify('+365 days -1 second');
        self::assertSame(0, $maintenance->run()->purged);
        $this->h->clock->modify('+1 second');
        self::assertSame(1, $maintenance->run()->purged);
        $row = $this->h->row('39c3');
        foreach (['origin_revision','origin_hash','origin_status','origin_updated_at','expires_at'] as $key) {
            self::assertSame($before[$key], $row[$key]);
        }
        foreach (['publication_json','structure','search_text','time_kind','start_utc','end_utc','start_date','end_date','timezone','location_country_code','location_region','location_postal_code','location_locality','location_latitude','location_longitude'] as $key) {
            self::assertNull($row[$key], $key);
        }
        self::assertSame('deleted', $row['export_state']);
        self::assertSame(0, $row['publication_bytes']);
        self::assertSame(1, $row['sort_undated']);
        self::assertSame(0, $row['sort_start']);
        $db = $this->h->database->connection();
        foreach (['relation','search_membership'] as $table) {
            self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM tidkula_' . $table));
        }
        self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM tidkula_publication_fts WHERE tidkula_publication_fts MATCH 'cyc'"));
        (new DatabaseSetup($this->h->database))->checkSearchIndex(false);
        self::assertSame([], array_filter($this->h->requests, static fn(string $uri): bool => str_contains($uri, 'events.example')));
    }
    /** @return iterable<string,array{Retention}> */
    public static function keeps(): iterable
    {
        yield 'null disables' => [new Retention(null)];
        yield 'id' => [new Retention(0, ids: [SyncHarness::PUBLISHER . '/publications/39c3'])];
        yield 'publisher' => [new Retention(0, publishers: [SyncHarness::PUBLISHER])];
        yield 'explicit type' => [new Retention(0, types: ['https://schema.org/Event'])];
    }
    #[DataProvider('keeps')]
    public function testKeepListsProtectOnlyPrivatePayloadAndNeverWithdrawal(Retention $retention): void
    {
        $m = ExportFactory::maintenance($this->h, $retention);
        self::assertSame(0, $m->run()->purged);
        self::assertNotNull($this->h->row('39c3')['publication_json']);
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'test-search-secret');
        self::assertSame([], $search->query(SearchRequest::parse(''))->items);
        $withdrawn = (object) ['@context' => $this->original->{'@context'},'type' => 'Publication','id' => $this->original->id,'publisher' => $this->original->publisher,'revision' => 3,'updated' => '2026-12-08T12:00:00Z','status' => 'withdrawn'];
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($withdrawn, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($this->source)->outcome->value);
        self::assertSame('withdrawn', $this->h->row('39c3')['origin_status']);
        self::assertStringNotContainsString('Power Cycles', (string) $this->h->row('39c3')['publication_json']);
        self::assertSame(0, $m->run()->purged);
        $feed = ExportFactory::feed($this->h);
        $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
        self::assertSame('withdrawn', $page->items[0]->data?->status->value);
    }
    public function testProtectedPrefixCannotStarveLaterCleanupAndNeverDeletesPublicationIdentity(): void
    {
        // SQL skips protected originals, so repeated ordinary cron invocations reach eligible rows.
        $this->h->clock->modify('-1 day');
        $items = [];
        foreach (['a','b','c'] as $i => $suffix) {
            $p = clone $this->original;
            $p->id = SyncHarness::PUBLISHER . '/publications/' . $suffix;
            $items[] = $this->h->updated($p, $i + 2);
        }
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', $items);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=4', []);
        $this->h->database->connection()->executeStatement('UPDATE tidkula_source SET retry_after_at=NULL');
        $this->h->sync()->run($this->source);
        $this->h->clock->modify('+1 day');
        ExportFactory::repository($this->h)->prepare($this->h->clock->now(), 100);
        $count = (int) $this->h->database->connection()->fetchOne('SELECT count(*) FROM tidkula_publication');
        $m = ExportFactory::maintenance($this->h, new Retention(0, ids: [$this->original->id,SyncHarness::PUBLISHER . '/publications/a']), 1);
        $first = $m->run();
        self::assertSame(1, $first->examined);
        self::assertSame(1, $first->purged);
        self::assertTrue($first->more);
        self::assertNotNull($first->next);
        $second = $m->run();
        self::assertSame(1, $second->examined);
        self::assertSame(1, $second->purged);
        self::assertNotNull($this->h->row('39c3')['publication_json']);
        self::assertNotNull($this->h->row('a')['publication_json']);
        self::assertFalse($second->more);
        self::assertSame($count, (int) $this->h->database->connection()->fetchOne('SELECT count(*) FROM tidkula_publication'));
    }
    public function testPurgedPayloadRequiresCompleteMatchingOriginalAndRetainsStaleConflictProtection(): void
    {
        self::assertSame(1, ExportFactory::maintenance($this->h)->run()->purged);
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $this->h->clock->modify('-1 day +1 hour');
        self::assertNull($feed->read(FeedRequest::parse($epoch))->items[0]->data);
        $stale = clone $this->original;
        $stale->revision = 1;
        unset($stale->expires);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($stale, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->database->connection()->executeStatement('UPDATE tidkula_source SET retry_after_at=NULL');
        $this->h->sync()->run($this->source);
        self::assertNull($this->h->row('39c3')['publication_json']);
        self::assertInstanceOf(stdClass::class, $this->original->record);
        $conflict = clone $this->original;
        $conflict->record = clone $this->original->record;
        $conflict->record->name = 'conflict';
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', [$this->h->updated($conflict, 3)]);
        $this->h->database->connection()->executeStatement('UPDATE tidkula_source SET retry_after_at=NULL');
        self::assertSame('error', $this->h->sync()->run($this->source)->outcome->value);
        self::assertNull($this->h->row('39c3')['publication_json']);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', [$this->h->updated($this->original, 3)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=3', []);
        $this->h->database->connection()->executeStatement('UPDATE tidkula_source SET retry_after_at=NULL');
        self::assertSame('ok', $this->h->sync()->run($this->source)->outcome->value);
        self::assertNotNull($this->h->row('39c3')['publication_json']);
        $restored = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=0'))->items[0]->data;
        self::assertNotNull($restored);
        self::assertSame(2, $restored->revision);
    }
    public function testPastEventWithoutExpiresSurvivesAllCleanup(): void
    {
        $p = clone $this->original;
        unset($p->expires);
        $p->revision = 3;
        $p->updated = '2026-12-07T12:00:00Z';
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($p, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->sync()->run($this->source);
        $this->h->clock->modify('+10 years');
        self::assertSame(0, ExportFactory::maintenance($this->h)->run()->purged);
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'test-search-secret');
        self::assertCount(1, $search->query(SearchRequest::parse(''))->items);
    }
}
