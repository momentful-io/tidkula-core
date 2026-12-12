<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use Doctrine\DBAL\Exception\DriverException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\FixtureServer;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SourceSyncTest extends TestCase
{
    public function testTheIndependentCccExpiryBranchKeepsSevenActivePublications(): void
    {
        $this->loadAndSync();
        $before = $this->h->row('40c3');
        $this->h->clock->modify('2027-01-31T00:00:00Z');
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'ccc-expiry');
        $items = $search->query(SearchRequest::parse(''))->items;
        self::assertCount(7, $items);
        self::assertNotContains($before['publication_uri'], array_column($items, 'id'));
        $feed = ExportFactory::feed($this->h);
        $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
        $removed = array_values(array_filter($page->items, static fn($item): bool => null === $item->data));
        self::assertCount(1, $removed);
        self::assertSame($before['publication_uri'], $removed[0]->id);
        self::assertCount(7, array_filter($page->items, static fn($item): bool => null !== $item->data));
        self::assertSame('active', $this->h->row('40c3')['origin_status']);
        self::assertSame($before['origin_revision'], $this->h->row('40c3')['origin_revision']);
        self::assertSame($before['publication_json'], $this->h->row('40c3')['publication_json']);
    }

    private SyncHarness $h;

    protected function setUp(): void
    {
        $this->h = new SyncHarness();
    }

    protected function tearDown(): void
    {
        $this->h->close();
    }

    public function testCccOverRealLocalHttpPreservesOriginalsAndDerivedFields(): void
    {
        $server = new FixtureServer();
        try {
            $this->h->respond = static function (string $uri) use ($server): MockResponse {
                $parts = parse_url($uri);
                self::assertIsArray($parts);
                self::assertArrayHasKey('path', $parts);
                $path = $parts['path'] ?? throw new LogicException('Fixture URLs must contain a path.');
                $response = $server->get($path . (isset($parts['query']) ? '?' . $parts['query'] : ''));

                return new MockResponse($response['body'], ['http_code' => $response['status'], 'response_headers' => ['Content-Type: ' . $response['type']]]);
            };
            $id = $this->loadAndSync();
        } finally {
            $server->stop();
        }
        self::assertSame(8, $this->h->change());
        $snapshot = $this->h->snapshot();
        self::assertCount(8, $snapshot['publication']);
        self::assertCount(7, $snapshot['relation']);
        self::assertCount(8, $snapshot['source_item']);
        foreach (['ccc-events', '39c3', '40c3', 'easterhegg-2027', '39c3-programme', '39c3-opening', '39c3-infrastructure', '39c3-closing'] as $name) {
            $p = $this->h->publication($name);
            $row = $this->h->row($name);
            self::assertEquals($p, json_decode($row['publication_json'], false, 32, JSON_THROW_ON_ERROR));
            self::assertSame(1, $row['origin_revision']);
            self::assertSame('updated', $row['export_state']);
        }
        self::assertStringContainsString('eröffnungsveranstaltung', $this->h->row('39c3-opening')['search_text']);
        self::assertSame('2025-12-31', $this->h->row('39c3')['end_date']);
        self::assertNull($this->h->row('39c3-infrastructure')['time_kind']);
        self::assertSame('start', $this->h->row('39c3-closing')['time_kind']);
        self::assertNull($this->h->row('39c3-closing')['end_utc']);
        self::assertSame('+002025-12-27T09:30:00Z', $this->h->row('39c3-opening')['start_utc']);
        self::assertNull($this->h->source($id)['pending_generation']);
        self::assertSame([SyncHarness::DESCRIPTOR, SyncHarness::FEED, SyncHarness::FEED . '?afterChangeNumber=104', SyncHarness::FEED . '?afterChangeNumber=108'], $this->h->requests);
    }

    public function testPartialRunAndReconnectResumeWithoutPrematureExportOrLoss(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame(0, $this->h->change());
        self::assertCount(4, $this->h->snapshot()['publication']);
        self::assertNull($this->h->source($id)['active_generation']);
        self::assertSame(SyncHarness::FEED . '?afterChangeNumber=104', $this->h->source($id)['pending_next_uri']);
        $this->h->database->connection()->close();
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(8, $this->h->change());
        self::assertSame(SyncHarness::FEED . '?afterChangeNumber=104', $this->h->requests[2]);
    }

    public function testTwoIndependentFixturePublishersHaveSeparateProgressAndOriginalIdentities(): void
    {
        $first = new FixtureServer();
        $second = new FixtureServer();
        try {
            $this->h->respond = static function (string $uri) use ($first, $second): MockResponse {
                $parts = parse_url($uri);
                self::assertIsArray($parts);
                self::assertArrayHasKey('host', $parts);
                self::assertArrayHasKey('path', $parts);
                $isSecond = 'publisher-two.example' === ($parts['host'] ?? null);
                $path = $parts['path'] ?? throw new LogicException('Fixture URLs must contain a path.');
                $response = ($isSecond ? $second : $first)->get($path . (isset($parts['query']) ? '?' . $parts['query'] : ''));
                $body = $isSecond ? str_replace('publisher.example', 'publisher-two.example', $response['body']) : $response['body'];

                return new MockResponse($body, ['http_code' => $response['status'], 'response_headers' => ['Content-Type: ' . $response['type']]]);
            };
            $a = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $b = $this->h->sources->load('https://publisher-two.example/date/service', 'https://publisher-two.example/date');
            self::assertSame('ok', $this->h->sync()->run($a)->outcome->value);
            self::assertSame('ok', $this->h->sync()->run($b)->outcome->value);
        } finally {
            $first->stop();
            $second->stop();
        }
        self::assertCount(16, $this->h->snapshot()['publication']);
        self::assertCount(14, $this->h->snapshot()['relation']);
        self::assertSame(16, $this->h->change());
        self::assertNotSame($this->h->source($a)['active_generation'], $this->h->source($b)['active_generation']);
        self::assertStringContainsString('publisher-two.example', $this->h->source($b)['active_next_uri']);
    }

    public function testFailureBetweenPublicationAndCursorWritesRollsBackWholePage(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $before = $this->h->snapshot();
        $db = $this->h->database->connection();
        $db->executeStatement("CREATE TRIGGER stop_cursor BEFORE UPDATE OF pending_next_uri ON tidkula_source BEGIN SELECT RAISE(ABORT, 'simulated crash before commit'); END");
        try {
            $this->h->sync()->run($id);
            self::fail('The simulated failure did not interrupt the page.');
        } catch (DriverException) {
            $after = $this->h->snapshot();
            foreach (['publication', 'source_item', 'relation', 'feed_state'] as $table) {
                self::assertSame($before[$table], $after[$table]);
            }
            self::assertSame($before['source'][0]['pending_next_uri'], $after['source'][0]['pending_next_uri']);
            self::assertSame('internal-error', $after['source'][0]['last_error_code']);
            self::assertSame(1, $after['source'][0]['consecutive_failures']);
        }
        $db->executeStatement('DROP TRIGGER stop_cursor');
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(8, $this->h->change());
    }

    public function testIdenticalOriginalsAtLaterTransportNumbersDoNotChurnExports(): void
    {
        $id = $this->loadAndSync();
        $before = $this->h->snapshot(false);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$this->h->updated($this->h->publication('39c3-opening'), 109)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($before['publication'], $this->h->snapshot()['publication']);
        self::assertSame($before['feed_state'], $this->h->snapshot()['feed_state']);
        self::assertSame(109, $this->h->database->connection()->fetchOne('SELECT upstream_modified FROM tidkula_source_item WHERE publication_id = ?', [$this->h->row('39c3-opening')['id']]));
    }

    /** @return iterable<string, array{int, int}> */
    public static function returnedRevisions(): iterable
    {
        yield 'same revision' => [1, 1];
        yield 'lower revision' => [2, 1];
    }

    #[DataProvider('returnedRevisions')]
    public function testReturnedPublicationRestoresThePathAndExportsTheKnownOriginal(int $knownRevision, int $receivedRevision): void
    {
        $known = $this->h->publication('39c3');
        $known->revision = $knownRevision;
        if ($knownRevision > $receivedRevision) {
            $known->record->name->en = 'Known newer version';
        }
        $this->h->page(SyncHarness::FEED, [$this->h->updated($known, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $canonical = $this->h->row('39c3')['publication_json'];
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'returning-publication');
        $query = 'id=' . rawurlencode($known->id);
        self::assertCount(1, $search->query(SearchRequest::parse($query))->items);
        $feed = ExportFactory::feed($this->h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $initialChange = $this->h->change();

        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [(object) [
            'id' => $known->id, 'kind' => 'date-publication', 'modified' => 2, 'state' => 'deleted',
        ]]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $missing = $search->query(SearchRequest::parse($query))->items;
        self::assertSame([], $missing);
        self::assertSame(0, $this->h->snapshot()['source_item'][0]['present']);
        $deleted = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $initialChange));
        self::assertCount(1, $deleted->items);
        self::assertSame($known->id, $deleted->items[0]->id);
        self::assertNull($deleted->items[0]->data);
        $deletedChange = $this->h->change();

        $received = $this->h->publication('39c3');
        $received->revision = $receivedRevision;
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', [$this->h->updated($received, 3)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=3', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($knownRevision, $this->h->row('39c3')['origin_revision']);
        self::assertSame($canonical, $this->h->row('39c3')['publication_json']);
        $path = $this->h->snapshot()['source_item'][0];
        self::assertSame($id, $path['source_id']);
        self::assertSame($this->h->source($id)['active_generation'], $path['generation']);
        self::assertSame(1, $path['present']);
        self::assertSame(3, $path['upstream_modified']);
        $found = $search->query(SearchRequest::parse($query))->items;
        self::assertCount(1, $found);
        self::assertSame([$canonical], array_column($found, 'canonicalJson'));
        $returned = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $deletedChange));
        self::assertCount(1, $returned->items);
        self::assertSame($known->id, $returned->items[0]->id);
        $original = $returned->items[0]->data;
        self::assertNotNull($original);
        self::assertSame($knownRevision, $original->revision);
        self::assertSame($canonical, $original->canonicalJson);
        $wire = $this->h->validator->validate((new Responses())->feedResponse($returned), 'feedResponse');
        self::assertSame('updated', $wire->items[0]->state);
    }

    public function testEqualRevisionConflictRollsBackEarlierItemsAndCursor(): void
    {
        $id = $this->loadAndSync();
        $before = $this->h->snapshot(false);
        $first = $this->h->publication('39c3');
        $first->revision = 2;
        $first->record->name->en = 'Changed with a new revision';
        $conflict = $this->h->publication('40c3');
        $conflict->record->name->en = 'Changed without a new revision';
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$this->h->updated($first, 109), $this->h->updated($conflict, 110)]);
        $this->h->clock->sleep(3600);
        $result = $this->h->sync()->run($id);
        self::assertSame('revision-conflict', $result->error);
        self::assertSame($before, $this->h->snapshot(false));
        self::assertSame(SyncHarness::FEED . '?afterChangeNumber=108', $this->h->source($id)['active_next_uri']);
        self::assertSame(1, $this->h->source($id)['consecutive_failures']);
    }

    public function testWithdrawalClearsFormerContentAndStaleActiveCannotRestoreIt(): void
    {
        $id = $this->loadAndSync();
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=108', 'ccc-events/lifecycle/withdrawal-page.json');
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=109', 'ccc-events/lifecycle/withdrawal-tail.json');
        $this->h->clock->sleep(86400);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $withdrawn = $this->h->row('39c3-infrastructure');
        self::assertSame(2, $withdrawn['origin_revision']);
        self::assertSame('withdrawn', $withdrawn['origin_status']);
        self::assertSame('updated', $withdrawn['export_state']);
        self::assertSame(9, $this->h->change());
        foreach (['search_text', 'structure', 'time_kind', 'start_utc', 'end_utc', 'expires_at', 'hidden_reason'] as $field) {
            self::assertNull($withdrawn[$field], $field);
        }
        self::assertArrayNotHasKey('record', json_decode($withdrawn['publication_json'], true, 32, JSON_THROW_ON_ERROR));
        self::assertCount(6, $this->h->snapshot()['relation']);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', [$this->h->updated($this->h->publication('39c3-infrastructure'), 110)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=110', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($withdrawn, $this->h->row('39c3-infrastructure'));
        self::assertSame(9, $this->h->change());
    }

    public function testRebuildFailureKeepsOldMembershipAndTerminalReconcilesMissingPaths(): void
    {
        $id = $this->loadAndSync();
        $active = $this->h->source($id)['active_generation'];
        $before = $this->h->snapshot()['publication'];
        $this->h->sources->rebuild($id);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame($active, $this->h->source($id)['active_generation']);
        self::assertSame($before, $this->h->snapshot()['publication']);
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=104', '{}', 500);
        self::assertSame('error', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($before, $this->h->snapshot()['publication']);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=104', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertNotSame($active, $this->h->source($id)['active_generation']);
        self::assertCount(4, $this->h->snapshot()['source_item']);
        self::assertSame('deleted', $this->h->row('39c3-programme')['export_state']);
        self::assertSame(1, $this->h->row('39c3-programme')['origin_revision']);
        self::assertSame(12, $this->h->change());
    }

    private function loadAndSync(): int
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);

        return $id;
    }
}
