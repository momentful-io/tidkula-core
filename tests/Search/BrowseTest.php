<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use DateTimeImmutable;
use PDO;
use PDOException;
use PDOStatement;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use RuntimeException;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\Browse;
use Tidkula\Core\Infrastructure\Persistence\BrowseRepository;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class BrowseTest extends TestCase
{
    private SyncHarness $h;
    private Browse $browse;
    protected function setUp(): void
    {
        $this->h = new SyncHarness();
        $items = [];
        foreach (['Österreich', 'alpha', 'Zulu', 'Running', 'Undated', 'Past'] as $index => $name) {
            $p = $this->h->publication('39c3-opening');
            $p->id = SyncHarness::PUBLISHER . '/publications/test-' . $index;
            $p->record->name = $name;
            $p->record->location = (object) ['name' => 'ÜBER Hall', 'address' => (object) ['addressLocality' => 'Berlin', 'addressRegion' => 'BE', 'postalCode' => '00102', 'addressCountry' => 'DE']];
            $p->record->time = (object) ['kind' => 'interval', 'start' => '2026-12-07T10:00:00Z', 'end' => '2026-12-07T11:00:00Z'];
            if ('alpha' === $name) {
                $p->record->eventStatus = 'https://schema.org/EventCancelled';
            }
            if ('Running' === $name) {
                $p->record->time->start = '2026-12-01T10:00:00Z';
            }
            if ('Undated' === $name) {
                unset($p->record->time);
            }
            if ('Past' === $name) {
                $p->record->time->start = '2026-01-01T10:00:00Z';
                $p->record->time->end = '2026-01-02T10:00:00Z';
            }
            $items[] = $this->h->updated($p, $index + 1);
        }
        $this->h->page(SyncHarness::FEED, $items);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=6', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $this->browse = $this->create();
    }
    protected function tearDown(): void
    {
        $this->h->close();
    }
    private function create(int $budget = 1000000): Browse
    {
        return new Browse(new BrowseRepository($this->h->database), new SearchRepository($this->h->database, new DatabaseSetup($this->h->database), $budget), $this->h->clock, new NullLogger());
    }
    /** @return list<string> */
    private function names(BrowseRequest $request): array
    {
        return array_map(static fn($item): string => $item->name->value ?? '', $this->browse->page($request)->items);
    }
    public function testCappedCountPagesBordersAndLightweightNameProjection(): void
    {
        $first = $this->browse->page(new BrowseRequest(window: new PageWindow(1, 2, 2)));
        self::assertSame(4, $first->count);
        self::assertSame(2, $first->lastPage);
        self::assertSame(['alpha', 'Österreich'], array_map(static fn($item) => $item->name->value, $first->items));
        self::assertNull($first->items[0]->publication);
        self::assertSame('https://schema.org/EventCancelled', $first->items[0]->eventStatus);
        self::assertNull($first->items[1]->eventStatus);
        self::assertSame(['Past', 'Running'], $this->names(new BrowseRequest(window: new PageWindow(2, 2, 2))));
        self::assertSame([], $this->names(new BrowseRequest(window: new PageWindow(10, 2, 10))));
        self::assertNotNull($this->browse->page(new BrowseRequest(includePublications: true, window: new PageWindow(1, 20, 50)))->items[0]->publication);
        $this->expectException(InvalidQuery::class);
        new PageWindow(3, 2, 2);
    }
    public function testUpperInclusiveDateWorksInUtcAndANonUtcZone(): void
    {
        foreach (['UTC', 'Europe/Berlin'] as $zone) {
            self::assertSame(5, $this->browse->page(new BrowseRequest(to: '9999-12-31', timezone: $zone))->count);
        }
    }

    public function testNameRowsExposeIndexedTimesWithoutDecodingOriginals(): void
    {
        $rows = $this->browse->page(new BrowseRequest())->items;
        $times = [];
        foreach ($rows as $item) {
            self::assertNull($item->publication);
            $times[$item->name->value ?? ''] = $item->time;
        }
        self::assertNotNull($times['alpha']);
        self::assertSame('2026-12-07T10:00:00Z', $times['alpha']->start);
        self::assertSame('2026-12-07T11:00:00Z', $times['alpha']->end);
        self::assertNull($times['Undated']);
    }

    public function testIndexedDirectoryTimesCoverDatesInstantsStartsAndPublisherZones(): void
    {
        $definitions = [
            ['kind' => 'date', 'start' => '2027-01-01', 'end' => '2027-01-02', 'timezone' => 'Pacific/Auckland'],
            ['kind' => 'instant', 'at' => '2026-12-08T10:00:00+01:00'],
            ['kind' => 'start', 'start' => '2026-12-08T10:00:00+01:00', 'timezone' => 'Europe/Berlin'],
        ];
        $items = [];
        foreach ($definitions as $index => $time) {
            $p = $this->h->publication('39c3-opening');
            $p->id = SyncHarness::PUBLISHER . '/publications/time-' . $index;
            $p->record->name = 'Kind ' . $index;
            $p->record->time = (object) $time;
            $items[] = $this->h->updated($p, $index + 7);
        }
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=6', $items);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=9', []);
        $this->h->clock->modify('+1 hour');
        self::assertSame('ok', $this->h->sync()->run(1)->outcome->value);
        $rows = $this->browse->page(new BrowseRequest(q: 'Kind '))->items;
        self::assertCount(3, $rows);
        foreach ($rows as $index => $item) {
            self::assertNull($item->publication);
            self::assertNotNull($item->time);
            self::assertSame($definitions[$index]['kind'], $item->time->kind->value);
            self::assertSame($definitions[$index]['timezone'] ?? null, $item->time->timezone);
        }
        self::assertNotNull($rows[0]->time);
        self::assertNotNull($rows[1]->time);
        self::assertNotNull($rows[2]->time);
        self::assertSame('2027-01-01', $rows[0]->time->start);
        self::assertSame('2027-01-02', $rows[0]->time->end);
        self::assertSame('2026-12-08T09:00:00Z', $rows[1]->time->at);
        self::assertNull($rows[1]->time->start);
        self::assertSame('2026-12-08T10:00:00+01:00', $rows[2]->time->start);
        self::assertNull($rows[2]->time->end);
    }

    public function testBothNameOrdersAndCurrentUndatedPastOrdering(): void
    {
        self::assertSame(['Zulu', 'Undated', 'Running', 'Past', 'Österreich', 'alpha'], $this->names(new BrowseRequest(order: BrowseOrder::NameDescending)));
        self::assertSame(['Running', 'alpha', 'Österreich', 'Zulu', 'Undated', 'Past'], $this->names(new BrowseRequest(order: BrowseOrder::Date)));
        self::assertSame(['Running', 'alpha', 'Österreich', 'Zulu', 'Undated'], $this->names(new BrowseRequest(order: BrowseOrder::Date, hidePast: true)));
    }
    public function testLiteralFoldedLocationAndTypeExclusions(): void
    {
        foreach (['über', 'BERLIN', 'be', '00102', 'de'] as $location) {
            self::assertSame(6, $this->browse->page(new BrowseRequest(location: $location))->count);
        }
        self::assertSame(0, $this->browse->page(new BrowseRequest(location: '%'))->count);
        self::assertSame(6, $this->browse->page(new BrowseRequest(type: 'https://schema.org/Event'))->count);
        self::assertSame(0, $this->browse->page(new BrowseRequest(type: 'https://schema.org/Event', excludedTypes: ['https://momentful.io/date/vocab#Session']))->count);
        self::assertSame(0, $this->browse->page(new BrowseRequest(structure: Structure::Collection))->count);
    }
    public function testOpenAndInclusiveDatesAndExclusiveEnd(): void
    {
        self::assertSame(4, $this->browse->page(new BrowseRequest(from: '2026-12-07', to: '2026-12-07'))->count);
        self::assertSame(0, $this->browse->page(new BrowseRequest(from: '2026-12-08'))->count);
        self::assertSame(2, $this->browse->page(new BrowseRequest(to: '2026-12-01'))->count);
        $this->expectException(InvalidQuery::class);
        new BrowseRequest(from: '2026-02-30');
    }
    public function testAllListsCountsAndPublisherLookupObserveLiveVisibilityWithoutWrites(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-12-06T12:00:00Z' WHERE id=1");
        $db->executeStatement("UPDATE tidkula_publication SET origin_status='withdrawn',structure=NULL,search_text=NULL,time_kind=NULL,start_utc=NULL,end_utc=NULL,start_date=NULL,end_date=NULL,location_country_code=NULL,location_region=NULL,location_postal_code=NULL,location_locality=NULL,location_latitude=NULL,location_longitude=NULL WHERE id=2");
        $before = $db->fetchOne('SELECT total_changes()');
        $db->executeStatement('PRAGMA query_only=ON');
        self::assertSame(4, $this->browse->page(new BrowseRequest())->count);
        self::assertCount(1, $this->browse->publishers()->items);
        self::assertNotNull($this->browse->publisher(SyncHarness::PUBLISHER));
        self::assertSame($before, $db->fetchOne('SELECT total_changes()'));
        $db->executeStatement('PRAGMA query_only=OFF');
        $db->executeStatement("UPDATE tidkula_source SET hidden_since='2026-12-06T12:00:00Z'");
        self::assertSame(0, $this->browse->page(new BrowseRequest())->count);
        self::assertSame(0, $this->browse->publishers()->count);
        self::assertNull($this->browse->publisher(SyncHarness::PUBLISHER));
    }
    public function testWorkExhaustionFailsWholeRequestAndReleasesSnapshot(): void
    {
        $browse = $this->create(100);
        $db = $this->h->database->connection();
        for ($i = 0; $i < 25; ++$i) {
            $db->executeStatement("INSERT INTO tidkula_publication(publication_uri,publisher_uri,origin_revision,origin_status,origin_hash,publication_json,sort_name) SELECT publication_uri||?,publisher_uri,origin_revision,origin_status,origin_hash,publication_json,sort_name FROM tidkula_publication WHERE id<=6", ['-' . $i]);
        }
        try {
            $browse->page(new BrowseRequest(q: 'zz'));
            self::fail('Expected bounded failure.');
        } catch (WorkBudgetExceeded $error) {
            self::assertSame(503, $error->status);
        }
        self::assertSame(0, $db->getTransactionNestingLevel());
    }
    /** @return iterable<array{string,string}> */
    public static function oldColumns(): iterable
    {
        yield ['publication','sort_name'];
        yield ['publication','location_text'];
        yield ['source','publisher_url'];
    }
    #[DataProvider('oldColumns')]
    public function testOldSchemaIsRejectedAtEveryNewBoundary(string $table, string $column): void
    {
        $this->h->database->connection()->executeStatement('ALTER TABLE tidkula_' . $table . ' RENAME COLUMN ' . $column . ' TO old_name');
        foreach ([fn() => $this->browse->page(new BrowseRequest()), fn() => $this->browse->publishers(), fn() => $this->browse->publisher(SyncHarness::PUBLISHER)] as $call) {
            try {
                $call();
                self::fail('Old schema accepted.');
            } catch (IndexUnavailable $error) {
                self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
            }
        }
    }
    public function testDescriptorWebsiteIsRetainedAndRemovedOnRefresh(): void
    {
        $json = json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/date-protocol/examples/ccc-events/publisher-service.json'));
        $json->url = 'https://website.example/';
        $this->h->set(SyncHarness::DESCRIPTOR, json_encode($json, JSON_THROW_ON_ERROR), type: 'application/ld+json');
        $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame($json->url, $this->browse->publisher(SyncHarness::PUBLISHER)?->url);
        unset($json->url);
        $this->h->set(SyncHarness::DESCRIPTOR, json_encode($json, JSON_THROW_ON_ERROR), type: 'application/ld+json');
        $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $publisher = $this->browse->publisher(SyncHarness::PUBLISHER);
        self::assertNull($publisher->url);
    }
    public function testDateOrderPaginatesAcrossEveryGroupAndKeepsNameTies(): void
    {
        $expected = ['Running','alpha','Österreich','Zulu','Undated','Past'];
        foreach ($expected as $index => $name) {
            $page = $this->browse->page(new BrowseRequest(window: new PageWindow($index + 1, 1, 6), order: BrowseOrder::Date));
            self::assertSame($name, $page->items[0]->name->value);
            self::assertSame(6, $page->lastPage);
        }
        $page = $this->browse->page(new BrowseRequest(window: new PageWindow(1, 2, 2), order: BrowseOrder::Date));
        self::assertSame(['Running','alpha'], array_map(static fn($item) => $item->name->value, $page->items));
    }
    public function testCivilDatesAndPastUseTheirZonesAndExclusiveEnds(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_publication SET time_kind='date',start_date='2026-12-07',end_date='2026-12-08',timezone='Pacific/Kiritimati',sort_start=?,start_utc=NULL,end_utc=NULL WHERE id=1", [(new DateTimeImmutable('2026-12-07T00:00:00+14:00'))->getTimestamp()]);
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(from: '2026-12-07', to: '2026-12-07', q: 'Österreich')));
        self::assertSame([], $this->names(new BrowseRequest(to: '2026-12-06', q: 'Österreich')));
        self::assertSame([], $this->names(new BrowseRequest(from: '2026-12-08', q: 'Österreich')));
        // Threshold equality is still retained; only older ends are past.
        $db->executeStatement("UPDATE tidkula_publication SET end_utc='+002026-12-05T12:00:00Z' WHERE id=4");
        self::assertSame(['Running'], $this->names(new BrowseRequest(q: 'Running', hidePast: true)));
        $this->h->clock->modify('+1 second');
        self::assertSame([], $this->names(new BrowseRequest(q: 'Running', hidePast: true)));
    }
    public function testPublisherPagesUseFoldedNamesAndNeverExposeDiagnostics(): void
    {
        $db = $this->h->database->connection();
        foreach (['Österreich','alpha'] as $index => $name) {
            $publisher = 'https://publisher' . $index . '.example/date';
            $db->executeStatement("INSERT INTO tidkula_source(descriptor_uri,publisher_uri,publisher_name,feed_id,feed_url,feed_epoch,poll_interval,active_generation,monitor_started_at,last_error_detail) SELECT ?,?,?,feed_id,feed_url,feed_epoch,poll_interval,active_generation,monitor_started_at,'private trace' FROM tidkula_source WHERE id=1", [$publisher . '/service',$publisher,json_encode($name)]);
            $id = (int) $db->lastInsertId();
            $db->executeStatement("INSERT INTO tidkula_source_item SELECT ?,generation,publication_id,upstream_modified,present FROM tidkula_source_item WHERE source_id=1", [$id]);
            $db->executeStatement('UPDATE tidkula_publication SET publisher_uri=? WHERE id=?', [$publisher,$index + 1]);
        }
        $page = $this->browse->publishers(new PageWindow(1, 1, 2));
        self::assertSame('alpha', $page->items[0]->name?->value);
        self::assertSame(2, $page->count);
        self::assertSame(2, $page->lastPage);
        self::assertSame('Österreich', $this->browse->publishers(new PageWindow(1, 1, 2), true)->items[0]->name?->value);
        self::assertNull($page->items[0]->error);
        self::assertCount(1, $this->browse->publishers(new PageWindow(3, 1, 3))->items);
    }
    public function testPublishersNeedAnUnexpiredPublicationAndUseConfiguredNames(): void
    {
        $browse = new Browse(new BrowseRepository($this->h->database, [['publisher' => SyncHarness::PUBLISHER, 'display_name' => 'Configured discovery name']]), new SearchRepository($this->h->database, new DatabaseSetup($this->h->database)), $this->h->clock, new NullLogger());
        self::assertSame('Configured discovery name', $browse->publishers()->items[0]->displayName?->value);
        self::assertSame('Configured discovery name', $browse->publisher(SyncHarness::PUBLISHER)?->displayName?->value);
        $this->h->database->connection()->executeStatement("UPDATE tidkula_publication SET expires_at='+002026-12-06T12:00:00Z'");
        self::assertSame(0, $browse->publishers()->count);
        self::assertNull($browse->publisher(SyncHarness::PUBLISHER));
    }

    public function testSourceWebsiteAlsoAppearsThroughTheIndependentSourceApi(): void
    {
        $source = SourceFactory::api($this->h)->list()[0];
        self::assertSame('https://events.example/', $source->url);
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_source SET enabled=0");
        self::assertSame(0, $this->browse->page(new BrowseRequest())->count);
        self::assertSame(0, $this->browse->publishers()->count);
        self::assertNull($this->browse->publisher(SyncHarness::PUBLISHER));
    }
    public function testNameAndLocationProjectionReplaceClearAndRestoreWithOriginalState(): void
    {
        $p = $this->h->publication('39c3-opening');
        $p->id = SyncHarness::PUBLISHER . '/publications/test-0';
        $p->revision = 2;
        $p->record->name = 'Änderung';
        unset($p->record->location);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=6', [$this->h->updated($p, 7)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=7', []);
        $this->h->clock->modify('+1 minute');
        $this->h->sync()->run(1);
        $db = $this->h->database->connection();
        $row = $db->fetchAssociative('SELECT sort_name,location_text FROM tidkula_publication WHERE id=1');
        self::assertIsArray($row);
        self::assertSame('anderung', $row['sort_name']);
        self::assertNull($row['location_text']);
        $db->executeStatement("UPDATE tidkula_publication SET export_state='deleted',hidden_reason='expired' WHERE id=1");
        $this->h->store->purgePayload(1);
        $row = $db->fetchAssociative('SELECT sort_name,location_text FROM tidkula_publication WHERE id=1');
        self::assertIsArray($row);
        self::assertNull($row['sort_name']);
        self::assertNull($row['location_text']);
        self::assertSame(5, $this->browse->page(new BrowseRequest())->count);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=7', [$this->h->updated($p, 8)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=8', []);
        $this->h->clock->modify('+1 minute');
        $this->h->sync()->run(1);
        self::assertSame('anderung', $db->fetchOne('SELECT sort_name FROM tidkula_publication WHERE id=1'));
        self::assertSame(6, $this->browse->page(new BrowseRequest())->count);
    }
    public function testFloatingDatePastBoundaryUsesTheRequestedZone(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_publication SET time_kind='date',start_date='2026-12-04',end_date='2026-12-05',timezone=NULL,start_utc=NULL,end_utc=NULL WHERE id=1");
        $this->h->clock->modify('2026-12-06T00:00:00Z');
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(q: 'Österreich', hidePast: true)));
        self::assertSame([], $this->names(new BrowseRequest(q: 'Österreich', hidePast: true, timezone: 'Europe/Berlin')));
    }
    public function testSetupRejectsBuildsWithoutJsonMetadataProjection(): void
    {
        $probe = new class ('sqlite::memory:') extends PDO {
            public function query(string $query, ?int $fetchMode = null, mixed ...$fetchModeArgs): PDOStatement|false
            {
                if (str_contains($query, 'json_extract')) {
                    throw new PDOException('No JSON functions in this fixture build.');
                }
                return parent::query($query, $fetchMode, ...$fetchModeArgs);
            }
        };
        $this->expectException(RuntimeException::class);
        $this->expectExceptionMessage('JSON functions');
        DatabaseSetup::requireFts($probe);
    }
    public function testRemovedAndObsoletePathsNeverContributeToPagesOrCounts(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement('UPDATE tidkula_source_item SET present=0 WHERE publication_id=1');
        self::assertSame(5, $this->browse->page(new BrowseRequest(q: 'Hall'))->count);
        self::assertSame([], $this->names(new BrowseRequest(q: 'Österreich')));
        $db->executeStatement("UPDATE tidkula_source_item SET present=1,generation='obsolete' WHERE publication_id=1");
        self::assertSame(5, $this->browse->page(new BrowseRequest(q: 'Hall'))->count);
        self::assertSame([], $this->names(new BrowseRequest(q: 'Österreich')));
    }

    public function testPublisherCombinesWithAnotherIndexedCandidateSet(): void
    {
        $db = $this->h->database->connection();
        $other = 'https://other.example/date';
        $db->executeStatement('INSERT INTO tidkula_source(id,descriptor_uri,publisher_uri,publisher_name,feed_id,feed_url,feed_epoch,poll_interval,active_generation,monitor_started_at) SELECT 2,?,?,publisher_name,feed_id,feed_url,feed_epoch,poll_interval,active_generation,monitor_started_at FROM tidkula_source WHERE id=1', [$other . '/service',$other]);
        $db->executeStatement('UPDATE tidkula_publication SET publisher_uri=? WHERE id=1', [$other]);
        $db->executeStatement('UPDATE tidkula_source_item SET source_id=2 WHERE publication_id=1');
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(publisher: $other, q: 'Hall')));
        self::assertSame(5, $this->browse->page(new BrowseRequest(publisher: SyncHarness::PUBLISHER, q: 'Hall'))->count);
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(publisher: $other)));
        self::assertSame(0, $this->browse->page(new BrowseRequest(publisher: 'https://absent.example/date'))->count);
    }

    public function testPartOfMatchesThePredicateAndTargetOnTheSamePair(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement('DELETE FROM tidkula_relation');
        foreach ([[1,'https://schema.org/isPartOf','urn:parent'],[2,'urn:other-predicate','urn:parent'],[3,'https://schema.org/isPartOf','urn:other-target']] as $row) {
            $db->executeStatement('INSERT INTO tidkula_relation VALUES (?,?,?)', $row);
        }
        // Text wins the probe, so both relation predicates must still be applied to that complete set.
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(partOf: 'urn:parent', q: 'Hall')));
        self::assertSame(['Zulu'], $this->names(new BrowseRequest(partOf: 'urn:other-target', q: 'Hall')));
        self::assertSame(['Österreich'], $this->names(new BrowseRequest(partOf: 'urn:parent')));
        self::assertSame(0, $this->browse->page(new BrowseRequest(partOf: 'urn:absent'))->count);
    }

    public function testLocationOnlyRevisionsUpdateFtsWithoutBroadeningDateTextSearch(): void
    {
        $db = $this->h->database->connection();
        $p = $this->h->validator->validate($db->fetchOne('SELECT publication_json FROM tidkula_publication WHERE id=1'));
        $p->record->summary = $this->h->publication('39c3-opening')->record->summary;
        $before = $db->fetchOne('SELECT search_text FROM tidkula_publication WHERE id=1');
        foreach (['PostalUniqueness','OtherPostalName'] as $index => $locality) {
            $p->revision = $index + 2;
            $p->record->location->address->addressLocality = $locality;
            $this->h->page(SyncHarness::FEED . '?afterChangeNumber=' . (6 + $index), [$this->h->updated($p, 7 + $index)]);
            $this->h->page(SyncHarness::FEED . '?afterChangeNumber=' . (7 + $index), []);
            $this->h->clock->modify('+1 minute');
            $this->h->sync()->run(1);
            self::assertSame($before, $db->fetchOne('SELECT search_text FROM tidkula_publication WHERE id=1'));
            self::assertSame(['Österreich'], $this->names(new BrowseRequest(location: $locality)));
            self::assertSame([], $this->names(new BrowseRequest(q: $locality)));
            $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'test');
            self::assertSame([], $search->query(SearchRequest::parse('q=' . $locality))->items);
        }
        self::assertSame([], $this->names(new BrowseRequest(location: 'PostalUniqueness')));
        $this->h->store->clearMemberships(1);
        (new DatabaseSetup($this->h->database))->checkSearchIndex(false);
    }

    public function testSeveralPastEntriesHaveReverseDateOrderExceptChronologicalReads(): void
    {
        $db = $this->h->database->connection();
        foreach ([3 => '2026-11-01',4 => '2026-10-01'] as $id => $date) {
            $start = new DateTimeImmutable($date . 'T10:00:00Z');
            $db->executeStatement('UPDATE tidkula_publication SET start_utc=?,end_utc=?,sort_start=? WHERE id=?', [
                WireValidator::storageTime($start),
                WireValidator::storageTime($start->modify('+1 hour')),$start->getTimestamp(),$id]);
        }
        self::assertSame(['alpha','Österreich','Undated','Zulu','Running','Past'], $this->names(new BrowseRequest(order: BrowseOrder::Date)));
        self::assertSame(['Past','Running','Zulu','alpha','Österreich','Undated'], $this->names(new BrowseRequest(order: BrowseOrder::Chronological)));
    }

    public function testMissingRetainedPayloadCannotBeCountedOrListed(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement("UPDATE tidkula_publication SET export_state='deleted',hidden_reason='expired',publication_json=NULL WHERE id=1");
        self::assertSame(5, $this->browse->page(new BrowseRequest())->count);
        self::assertSame([], $this->names(new BrowseRequest(q: 'Österreich')));
    }

    public function testAnOldSingleColumnFtsIndexRequiresExplicitRecreation(): void
    {
        $db = $this->h->database->connection();
        $db->executeStatement('DROP TABLE tidkula_publication_fts');
        $db->executeStatement("CREATE VIRTUAL TABLE tidkula_publication_fts USING fts5(search_text,content='tidkula_publication',content_rowid='id',tokenize='trigram case_sensitive 1',detail=none,columnsize=0)");
        $this->expectException(IndexUnavailable::class);
        $this->expectExceptionMessage(DatabaseSetup::SCHEMA_ERROR);
        $this->browse->page(new BrowseRequest());
    }
}
