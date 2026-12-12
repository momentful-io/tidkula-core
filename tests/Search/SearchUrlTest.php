<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchUrlTest extends TestCase
{
    public function testFullUnicodeQueriesHaveValidLongContinuationsAndWriteNoSearchState(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            for ($i = 1; $i <= 2; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id .= '-unicode-' . $i;
                $p->record->summary = str_repeat('𝄞', 512);
                $items[] = $h->updated($p, $i);
            }
            $h->page(SyncHarness::FEED, $items);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame('ok', $h->sync()->run($id)->outcome->value);
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'long-url-test');
            $before = $h->snapshot();
            $h->database->connection()->executeStatement('PRAGMA query_only = ON');
            $first = $search->query(Query::parse(http_build_query(['q' => str_repeat('𝄞', 512), 'limit' => '1'])));
            self::assertNotNull($first->next);
            self::assertGreaterThan(2048, strlen($first->id));
            self::assertGreaterThan(2048, strlen($first->next));
            self::assertLessThanOrEqual(Query::MAX_URL_CHARACTERS, strlen($first->next));
            $h->validator->validate((new Responses())->searchResponse($first), 'searchResponse');
            $raw = parse_url($first->next, PHP_URL_QUERY);
            self::assertIsString($raw);
            $second = $search->query(Query::parse($raw));
            self::assertCount(1, $second->items);
            self::assertNotSame($first->items[0]->id, $second->items[0]->id);
            self::assertFalse(isset($second->next));
            $h->validator->validate((new Responses())->searchResponse($second), 'searchResponse');
            self::assertSame($before, $h->snapshot());
            $h->database->connection()->executeStatement('PRAGMA query_only = OFF');
        } finally {
            $h->close();
        }
    }

    public function testIndividuallyValidFiltersCanExceedTheComposedLimit(): void
    {
        $prefix = 'https://publisher.example/';
        $uri = $prefix . str_repeat('!', 2048 - strlen($prefix));
        $query = Query::parse(http_build_query(['q' => str_repeat('𝄞', 150), 'id' => $uri]));
        self::assertSame($uri, $query->parameters['id']);
        $this->expectException(InvalidQuery::class);
        $query->url('https://index.example/date/search');
    }

    public function testPossibleContinuationIsCheckedBeforeReadingCandidateRows(): void
    {
        $h = new SyncHarness();
        try {
            (new DatabaseSetup($h->database))->install('https://index.example/date');
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'url-preflight');
            $query = Query::parse('q=' . str_repeat('a', 512) . '&relationPredicate=' . rawurlencode('urn:test')
                . '&relationTarget=' . rawurlencode('urn:' . str_repeat('a', 2044))
                . '&type=' . rawurlencode('urn:' . str_repeat('a', 2044))
                . '&publisher=' . rawurlencode('https://publisher.example/' . str_repeat('a', 1040)));
            $endpoint = 'https://index.example/date/search';
            $base = strlen($query->url($endpoint));
            $extra = 7900 - $base;
            self::assertGreaterThan(0, $extra);
            $raw = http_build_query(
                $query->filters() + ['id' => 'https://publisher.example/' . str_repeat('a', $extra - 31)],
                '',
                '&',
                PHP_QUERY_RFC3986,
            );
            $query = Query::parse($raw);
            self::assertLessThan(8000, strlen($query->url($endpoint)));
            // A candidate SELECT would now fail with a database error, rather than InvalidQuery.
            $h->database->connection()->executeStatement('ALTER TABLE tidkula_publication RENAME COLUMN time_kind TO broken');
            $this->expectException(InvalidQuery::class);
            $search->query($query);
        } finally {
            $h->close();
        }
    }

    public function testWireSearchUrlAndIndividualUriBoundsStayDistinct(): void
    {
        $validator = new WireValidator();
        $prefix = 'https://index.example/search?cursor=';
        $url = $prefix . str_repeat('a', Query::MAX_URL_CHARACTERS - strlen($prefix));
        $page = (object) ['@context' => WireValidator::BASE . 'context/0.0.1', 'type' => 'SearchPage',
            'id' => $url, 'next' => $url, 'asOf' => '2026-12-06T12:00:00Z', 'timezone' => 'UTC', 'items' => []];
        self::assertInstanceOf(stdClass::class, $validator->validate((new CanonicalJson())->encode($page), 'searchResponse'));
        $page->next .= 'a';
        try {
            $validator->validate((new CanonicalJson())->encode($page), 'searchResponse');
            self::fail('An oversized composed search URL was accepted.');
        } catch (InvalidDocument $error) {
            self::assertSame('invalid-structure', $error->reason);
        }
        $this->expectException(InvalidQuery::class);
        Query::parse('id=' . rawurlencode('https://publisher.example/' . str_repeat('a', 2048)));
    }

    public function testCursorValueRetainsItsFiniteUtf8ByteBound(): void
    {
        self::assertSame(2048, strlen(Query::parse('cursor=' . rawurlencode(str_repeat('𝄞', 512)))->parameters['cursor']));
        $this->expectException(InvalidQuery::class);
        Query::parse('cursor=' . rawurlencode(str_repeat('𝄞', 512) . 'a'));
    }
}
