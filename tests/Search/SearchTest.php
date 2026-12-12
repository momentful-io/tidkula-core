<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Publication\Publication;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Api\Search\SearchResponse;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\Temporal;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchTest extends TestCase
{
    private SyncHarness $h;
    private Search $search;

    protected function setUp(): void
    {
        $this->h = new SyncHarness();
        $this->search = SearchFactory::create(
            $this->h->database,
            new DatabaseSetup($this->h->database),
            $this->h->clock,
            'search-test-secret',
            cursorLifetimeSeconds: 60,
        );
    }

    protected function tearDown(): void
    {
        $this->h->close();
    }

    public function testCccLookupOriginalsAndQueriesAreReadOnly(): void
    {
        $this->ccc();
        $before = $this->h->snapshot();
        $requests = $this->h->requests;
        $this->h->database->connection()->executeStatement('PRAGMA query_only = ON');
        $result = $this->search->query(Query::parse(''));
        self::assertCount(8, $result->items);
        foreach ($result->items as $p) {
            $stored = array_values(array_filter($before['publication'], static fn(array $r): bool
                => $p->id === $r['publication_uri']))[0];
            self::assertSame($stored['publication_json'], $p->canonicalJson);
        }
        $page = $this->page(['id' => SyncHarness::PUBLISHER . '/publications/39c3-programme']);
        self::assertCount(1, $page->items);
        self::assertCount(0, $this->page(['id' => 'https://outside.example/missing'])->items);
        self::assertCount(0, $this->page(['id' => $page->items[0]->id, 'q' => 'no match'])->items);
        self::assertCount(1, SourceFactory::api($this->h)->list());
        self::assertSame($before, $this->h->snapshot());
        self::assertSame($requests, $this->h->requests);
        $this->h->validator->validate(
            (new Responses())->searchResponse($result),
            'searchResponse',
            responseAt: $this->h->clock->now(),
        );
        $this->h->database->connection()->executeStatement('PRAGMA query_only = OFF');
    }

    public function testTwoLevelCccBrowsePaginatesEachLevelWithoutInventingRelations(): void
    {
        $this->ccc();
        $calendar = SyncHarness::PUBLISHER . '/publications/ccc-events';
        $filters = ['type' => 'https://schema.org/Event', 'relationPredicate' => 'https://schema.org/isPartOf',
            'relationTarget' => $calendar, 'limit' => '1'];
        $events = $this->allPages($filters);
        self::assertCount(3, $events);
        $schedules = [];
        foreach ($events as $event) {
            array_push($schedules, ...$this->allPages(['type' => WireValidator::BASE . 'vocab#Schedule',
                'structure' => 'collection', 'relationPredicate' => 'https://schema.org/isPartOf',
                'relationTarget' => $event->id, 'limit' => '1']));
        }
        self::assertSame([SyncHarness::PUBLISHER . '/publications/39c3-programme'], array_column($schedules, 'id'));
        self::assertCount(0, $this->page(['type' => WireValidator::BASE . 'vocab#Schedule',
            'relationPredicate' => 'https://schema.org/isPartOf', 'relationTarget' => $calendar])->items);
        self::assertCount(0, $this->page(['type' => WireValidator::BASE . 'vocab#Programme'])->items);
        self::assertCount(8, $this->allPages(['limit' => '1']));
    }

    public function testStructureFiltersReturnEntriesAndCollectionsThroughTheTypedApi(): void
    {
        $this->ccc();
        $entries = $this->page(['structure' => 'entry']);
        self::assertCount(6, $entries->items);
        foreach ($entries->items as $publication) {
            self::assertSame(Structure::Entry, $publication->record?->structure);
        }
        $collections = $this->page(['structure' => 'collection']);
        self::assertCount(2, $collections->items);
        foreach ($collections->items as $publication) {
            self::assertSame(Structure::Collection, $publication->record?->structure);
        }
    }

    public function testOrderingUsesConcreteStartsAndPlacesUndatedLastWithIdAsTieBreaker(): void
    {
        $this->ccc();
        self::assertSame(array_map(
            static fn(string $name): string => SyncHarness::PUBLISHER . '/publications/' . $name,
            ['39c3', '39c3-programme', '39c3-opening', '39c3-closing', '40c3', 'easterhegg-2027',
                '39c3-infrastructure', 'ccc-events'],
        ), array_column($this->page([])->items, 'id'));
    }

    public function testInstantAtIsOrderedBetweenOtherConcreteStartsWithoutTextSearch(): void
    {
        $early = $this->publication('early');
        $early->record->time = (object) ['kind' => 'start', 'start' => '2026-12-28T10:00:00Z'];
        $instant = $this->publication('instant');
        $instant->record->time = (object) ['kind' => 'instant', 'at' => '2026-12-28T11:00:00Z'];
        $late = $this->publication('late');
        $late->record->time = (object) ['kind' => 'interval', 'start' => '2026-12-28T12:00:00Z', 'end' => '2026-12-28T13:00:00Z'];
        $this->ingest([$late, $instant, $early]);
        self::assertSame([$early->id, $instant->id, $late->id], array_column($this->page([])->items, 'id'));
    }

    public function testPublisherIdentityIsTheOriginalAuthorityAcrossTwoIndependentlyIngestedSources(): void
    {
        $this->ccc();
        $publisher = 'https://other.example/date';
        $descriptor = $publisher . '/service';
        $feed = str_replace(SyncHarness::PUBLISHER, $publisher, SyncHarness::FEED);
        $service = file_get_contents(dirname(__DIR__) . '/Fixtures/date-protocol/examples/ccc-events/publisher-service.json');
        self::assertIsString($service);
        $this->h->set($descriptor, str_replace(SyncHarness::PUBLISHER, $publisher, $service), type: 'application/ld+json');
        $p = $this->publication('foreign');
        $p->publisher = $publisher;
        $p->id = $publisher . '/publications/foreign';
        $this->h->page($feed, [$this->h->updated($p, 1)]);
        $this->h->page($feed . '?afterChangeNumber=1', []);
        $id = $this->h->sources->load($descriptor, $publisher);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertCount(9, $this->page([])->items);
        self::assertSame([$p->id], array_column($this->page(['publisher' => $publisher])->items, 'id'));
        self::assertCount(0, $this->page(['publisher' => $publisher,
            'id' => SyncHarness::PUBLISHER . '/publications/39c3'])->items);
        self::assertCount(8, $this->page(['publisher' => SyncHarness::PUBLISHER])->items);
    }

    public function testProgrammeLevelPaginationDoesNotSkipDirectMatches(): void
    {
        $items = [];
        foreach (['programme-a', 'programme-b'] as $name) {
            $p = $this->publication($name);
            $p->record->structure = 'collection';
            $p->record->contentTypes = [WireValidator::BASE . 'vocab#Schedule'];
            $p->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf',
                'target' => SyncHarness::PUBLISHER . '/publications/39c3']];
            $items[] = $p;
        }
        $this->ingest($items);
        self::assertCount(2, $this->allPages(['type' => WireValidator::BASE . 'vocab#Schedule',
            'relationPredicate' => 'https://schema.org/isPartOf',
            'relationTarget' => SyncHarness::PUBLISHER . '/publications/39c3', 'limit' => '1']));
    }

    public function testSearchPagesRespectTheFullByteBudgetWithoutSkippingLargeOriginals(): void
    {
        $items = [];
        for ($i = 0; $i < 40; ++$i) {
            $p = $this->publication('large-' . str_pad((string) $i, 2, '0', STR_PAD_LEFT));
            $p->record->summary = (object) array_fill_keys(['en', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'da',
                'sv', 'fi', 'pl', 'cs', 'sk', 'hu', 'ro', 'el'], str_repeat('x', 2000));
            $items[] = $this->h->updated($p, $i + 1);
        }
        $this->h->page(SyncHarness::FEED, array_slice($items, 0, 20));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=20', array_slice($items, 20));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=40', []);
        $this->ccc();
        $first = $this->page(['limit' => '100']);
        self::assertLessThan(40, count($first->items));
        self::assertLessThanOrEqual(1048576, strlen((new Responses())->searchResponse($first)));
        self::assertCount(40, $this->allPages(['limit' => '100']));
    }

    public function testExceedingAnAdministratorBudgetFailsWithoutPartialResultsOrWrites(): void
    {
        $items = [];
        for ($i = 0; $i < 101; ++$i) {
            $items[] = $this->h->updated($this->publication('budget-' . $i), $i + 1);
        }
        $this->h->page(SyncHarness::FEED, array_slice($items, 0, 100));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=100', array_slice($items, 100));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=101', []);
        $this->ccc();
        $limited = SearchFactory::create(
            $this->h->database,
            new DatabaseSetup($this->h->database),
            $this->h->clock,
            'budget-test',
            workBudget: 100,
        );
        $before = $this->h->snapshot();
        try {
            $limited->query(Query::parse('q=zz'));
            self::fail('A truncated candidate scan must not look complete.');
        } catch (WorkBudgetExceeded $error) {
            self::assertStringContainsString('work budget exceeded', $error->getMessage());
            self::assertSame($before, $this->h->snapshot());
        }
    }

    public function testRelationPairMustMatchOneRowAndMissingExternalTargetsStayQueryable(): void
    {
        $p = $this->publication('pairs');
        $p->record->relations = [(object) ['predicate' => 'urn:predicate:one', 'target' => 'urn:target:one'],
            (object) ['predicate' => 'urn:predicate:two', 'target' => 'https://absent.example/id#external']];
        $this->ingest([$p]);
        $requests = $this->h->requests;
        self::assertCount(0, $this->page(['relationPredicate' => 'urn:predicate:one',
            'relationTarget' => 'https://absent.example/id#external'])->items);
        self::assertCount(1, $this->page(['relationPredicate' => 'urn:predicate:two',
            'relationTarget' => 'https://absent.example/id#external'])->items);
        self::assertSame($requests, $this->h->requests);
    }

    public function testExpiryUsesCurrentNormalizedCutoffAndCanRecoverAfterClockRollbackWithoutWrites(): void
    {
        $p = $this->publication('deadline');
        $p->expires = '2026-12-07T13:00:00+01:00';
        $this->ingest([$p]);
        $this->h->clock->modify('2026-12-07T12:00:00Z');
        $this->h->database->immediate(fn() => $this->h->store->reconcile(
            $this->h->sources->publicationIds($this->h->sources->all()[0]->id),
            $this->h->clock->now(),
        ));
        $before = $this->h->snapshot();
        $this->h->database->connection()->executeStatement('PRAGMA query_only = ON');
        $this->h->clock->modify('2026-12-07T11:59:59Z');
        self::assertCount(1, $this->page(['id' => $p->id])->items);
        $this->h->clock->modify('+1 second');
        self::assertCount(0, $this->page(['id' => $p->id])->items);
        $this->h->clock->modify('-1 second');
        self::assertCount(1, $this->page(['id' => $p->id])->items);
        self::assertSame($before, $this->h->snapshot());
        $this->h->database->connection()->executeStatement('PRAGMA query_only = OFF');
    }

    /** @return iterable<string, array{string}> */
    public static function hiddenStates(): iterable
    {
        foreach (["UPDATE tidkula_source SET enabled = 0", "UPDATE tidkula_source SET hidden_since = '+002026-12-06T00:00:00Z'",
            'UPDATE tidkula_source_item SET present = 0',
            "UPDATE tidkula_publication SET publication_json = NULL, export_state = 'deleted'",
            "UPDATE tidkula_source SET active_generation = 'another-generation'"] as $sql) {
            yield $sql => [$sql];
        }
    }

    #[DataProvider('hiddenStates')]
    public function testEveryLookupRetainsThePathAndPayloadEligibilityGuards(string $sql): void
    {
        $p = $this->publication('hidden');
        $this->ingest([$p]);
        $this->h->database->connection()->executeStatement($sql);
        self::assertCount(0, $this->page(['id' => $p->id])->items);
        self::assertCount(0, $this->page(['publisher' => $p->publisher])->items);
    }

    public function testWithdrawalAndStaleActiveNeverAppearInSearch(): void
    {
        $p = $this->publication('withdrawn');
        $withdrawn = clone $p;
        $withdrawn->revision = 2;
        $withdrawn->status = 'withdrawn';
        unset($withdrawn->record);
        $this->ingest([$withdrawn]);
        self::assertCount(0, $this->page(['id' => $p->id])->items);
        $source = $this->h->sources->all()[0];
        self::assertNotNull($source->activeNextUri);
        $this->h->page($source->activeNextUri, [$this->h->updated($p, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->modify('+1 hour');
        self::assertSame('ok', $this->h->sync()->run($source->id)->outcome->value);
        self::assertCount(0, $this->page(['id' => $p->id])->items);
    }

    public function testLanguageFiltersUseContentLanguagesAndAllOtherFiltersCombineWithAnd(): void
    {
        $known = $this->publication('known');
        $known->record->contentLanguages = ['de-at'];
        $known->record->name = (object) ['fr' => 'Un titre'];
        $unknown = $this->publication('unknown');
        $unknown->record->name = (object) ['de' => 'Metadaten sind keine Inhaltssprache'];
        $undetermined = $this->publication('undetermined');
        $undetermined->record->contentLanguages = ['und'];
        unset($known->record->defaultLanguage, $unknown->record->defaultLanguage);
        $this->ingest([$known, $unknown, $undetermined]);
        self::assertSame([$known->id], array_column($this->page(['contentLanguage' => 'de'])->items, 'id'));
        self::assertCount(1, $this->page(['contentLanguage' => 'de-at'])->items);
        self::assertCount(0, $this->page(['contentLanguage' => 'de-de'])->items);
        self::assertCount(3, $this->page(['contentLanguage' => 'de', 'includeUnknownLanguage' => 'true'])->items);
        self::assertSame([$undetermined->id], array_column($this->page(['contentLanguage' => 'und'])->items, 'id'));
        self::assertCount(0, $this->page(['contentLanguage' => 'de', 'structure' => 'collection'])->items);
        self::assertCount(0, $this->page(['contentLanguage' => 'de', 'publisher' => 'https://another.example/date'])->items);
        self::assertCount(0, $this->page(['contentLanguage' => 'de', 'type' => 'urn:unknown:type'])->items);
    }

    public function testLiteralUnicodeSearchDoesNotTurnWildcardsOrSqlIntoQueries(): void
    {
        $p = $this->publication('literal');
        $p->record->name = "Straße 50%_\\ ' OR 1=1 --";
        unset($p->record->defaultLanguage);
        $this->ingest([$p]);
        foreach (['STRASSE', '50%_\\', "' OR 1=1 --"] as $q) {
            self::assertCount(1, $this->page(['q' => $q])->items);
        }
        self::assertCount(0, $this->page(['q' => 'absent%'])->items);
    }

    public function testSearchCoversSuppliedTextVariantsKeywordsAndPhysicalVirtualNames(): void
    {
        $p = $this->publication('text-fields');
        $p->record->name = (object) ['en' => 'English title', 'de' => 'Deutscher Titel'];
        $p->record->summary = 'Zusammenfassung';
        $p->record->keywords = ['Schlüsselwort'];
        $p->record->location = (object) ['name' => 'Nordsaal'];
        $p->record->eventAttendanceMode = 'https://schema.org/MixedEventAttendanceMode';
        $p->record->virtualLocation = (object) ['type' => 'VirtualLocation',
            'url' => 'https://virtual.example/info#join', 'name' => (object) ['de' => 'ZürichCloud']];
        $this->ingest([$p]);
        $requests = $this->h->requests;
        foreach (['english', 'DEUTSCHER', 'zusammenfassung', 'SCHLÜSSELWORT', 'nordsaal', 'ZÜRICHcloud'] as $q) {
            self::assertSame([$p->id], array_column($this->page(['q' => $q])->items, 'id'));
        }
        self::assertSame($requests, $this->h->requests);
    }

    /** @return iterable<string, array{object, string, string, bool}> */
    public static function windows(): iterable
    {
        foreach (['instant', 'start', 'interval'] as $kind) {
            $time = 'instant' === $kind ? (object) ['kind' => $kind, 'at' => '2026-12-28T10:00:00Z']
                : (object) ['kind' => $kind, 'start' => '2026-12-28T10:00:00Z'];
            if ('interval' === $kind) {
                $time->end = '2026-12-28T11:00:00Z';
            }
            yield $kind . ' inclusive' => [$time, '2026-12-28T10:00:00Z', '2026-12-28T10:01:00Z', true];
            yield $kind . ' exclusive' => [$time, '2026-12-28T09:00:00Z', '2026-12-28T10:00:00Z', false];
            yield $kind . ' after start' => [$time, '2026-12-28T10:30:00Z', '2026-12-28T11:00:00Z', 'interval' === $kind];
        }
        $date = (object) ['kind' => 'date', 'start' => '2026-03-29', 'end' => '2026-03-30', 'timezone' => 'Europe/Berlin'];
        yield '23-hour day' => [$date, '2026-03-28T23:00:00Z', '2026-03-29T22:00:00Z', true];
        yield 'exclusive DST end' => [$date, '2026-03-29T22:00:00Z', '2026-03-29T23:00:00Z', false];
        yield 'skipped Apia day' => [(object) ['kind' => 'date', 'start' => '2011-12-30', 'end' => '2011-12-31',
            'timezone' => 'Pacific/Apia'], '2011-12-29T00:00:00Z', '2012-01-01T00:00:00Z', false];
        yield 'midnight overlap uses first midnight' => [(object) ['kind' => 'date', 'start' => '2020-11-01',
            'end' => '2020-11-02', 'timezone' => 'America/Havana'], '2020-11-01T04:30:00Z', '2020-11-01T04:45:00Z', true];
    }

    #[DataProvider('windows')]
    public function testFourConcreteKindsBoundariesDstAndSkippedDays(
        object $time,
        string $from,
        string $until,
        bool $matches,
    ): void {
        $p = $this->publication('time');
        $p->record->time = $time;
        $this->ingest([$p]);
        self::assertCount($matches ? 1 : 0, $this->page(['from' => $from, 'until' => $until])->items);
    }

    public function testDateWindowsUseCivilDatesAndUnknownZonesUseTheRequestConvention(): void
    {
        $p = $this->publication('date');
        $p->record->time = (object) ['kind' => 'date', 'start' => '2026-12-28', 'end' => '2026-12-29'];
        $this->ingest([$p, $this->publication('undated')]);
        self::assertCount(1, $this->page(['dateFrom' => '2026-12-28', 'dateUntil' => '2026-12-29'])->items);
        self::assertCount(0, $this->page(['dateFrom' => '2026-12-29', 'dateUntil' => '2026-12-30'])->items);
        self::assertCount(2, $this->page(['dateFrom' => '2026-12-28', 'dateUntil' => '2026-12-29',
            'includeUndated' => 'true'])->items);
        self::assertCount(1, $this->page(['from' => '2026-12-27T23:30:00Z', 'until' => '2026-12-27T23:45:00Z',
            'timezone' => 'Europe/Berlin'])->items);
        self::assertCount(0, $this->page(['from' => '2026-12-27T23:30:00Z', 'until' => '2026-12-27T23:45:00Z'])->items);
        self::assertSame('2019-09-08T04:00:00+00:00', Temporal::boundary(
            '2019-09-08',
            new DateTimeZone('America/Santiago'),
        )->format(DATE_ATOM));
        self::assertSame('+002026-12-27T23:00:00Z', WireValidator::storageTime(
            Temporal::boundary('2026-12-28', new DateTimeZone('CET')),
        ));
    }

    public function testCursorsBindEveryFilterRejectTamperingAndExpire(): void
    {
        $this->ccc();
        $first = $this->page(['limit' => '1']);
        self::assertObjectHasProperty('next', json_decode((new Responses())->searchResponse($first)));
        self::assertNotNull($first->next);
        $raw = parse_url($first->next, PHP_URL_QUERY);
        self::assertIsString($raw);
        foreach ([$raw . '&id=' . rawurlencode(SyncHarness::PUBLISHER . '/publications/39c3'),
            str_replace('timezone=UTC', 'timezone=Europe%2FBerlin', $raw), $raw . 'x'] as $bad) {
            try {
                $this->search->query(Query::parse($bad));
                self::fail('Mismatched/tampered cursor accepted.');
            } catch (InvalidQuery $error) {
                self::assertSame(400, $error->status);
            }
        }
        $this->h->clock->modify('+60 seconds');
        try {
            $this->search->query(Query::parse($raw));
            self::fail('Expired cursor accepted.');
        } catch (InvalidQuery $error) {
            self::assertSame(410, $error->status);
            self::assertSame('search-cursor-expired', $error->problem);
        }
    }

    public function testSkippedCivilQueryDayDoesNotMatchTimestampIntervalsCrossingItsBoundary(): void
    {
        $p = $this->publication('skipped-query');
        $p->record->time = (object) ['kind' => 'interval', 'start' => '2011-12-30T09:00:00Z',
            'end' => '2011-12-30T11:00:00Z'];
        $this->ingest([$p]);
        self::assertCount(0, $this->page(['dateFrom' => '2011-12-30', 'dateUntil' => '2011-12-31',
            'timezone' => 'Pacific/Apia'])->items);
        self::assertCount(1, $this->page(['dateFrom' => '2011-12-29', 'dateUntil' => '2011-12-31',
            'timezone' => 'Pacific/Apia'])->items);
    }

    /** @param array<string, string> $filters */
    private function page(array $filters): SearchResponse
    {
        return $this->search->query(Query::parse(http_build_query($filters, '', '&', PHP_QUERY_RFC3986)));
    }

    /**
     * @param array<string, string> $filters
     * @return list<Publication>
     */
    private function allPages(array $filters): array
    {
        $page = $this->page($filters);
        $items = $page->items;
        $seen = [];
        while (isset($page->next)) {
            self::assertArrayNotHasKey($page->next, $seen, 'Continuation loop.');
            $seen[$page->next] = true;
            $raw = parse_url($page->next, PHP_URL_QUERY);
            self::assertIsString($raw);
            $page = $this->search->query(Query::parse($raw));
            array_push($items, ...$page->items);
        }
        self::assertSame(count($items), count(array_unique(array_column($items, 'id'))));

        return $items;
    }

    private function ccc(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
    }

    private function publication(string $name): stdClass
    {
        $p = $this->h->publication('39c3-infrastructure');
        $p->id = SyncHarness::PUBLISHER . '/publications/search-' . $name;
        unset($p->record->time);

        return $p;
    }

    /** @param list<stdClass> $publications */
    private function ingest(array $publications): void
    {
        $items = [];
        foreach ($publications as $index => $p) {
            $items[] = $this->h->updated($p, $index + 1);
        }
        $this->h->page(SyncHarness::FEED, $items);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=' . count($items), []);
        $this->ccc();
    }
}
