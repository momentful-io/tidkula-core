<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\Temporal;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\Rows;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchWindowAndProbeTest extends TestCase
{
    public function testEveryDenseTimePageMatchesTheOrderedScanInExtremeZones(): void
    {
        $h = $this->dense();
        try {
            $rows = $h->database->connection()->fetchAllAssociative('SELECT * FROM tidkula_publication ORDER BY sort_undated,sort_start,publication_uri');
            foreach (['Pacific/Kiritimati', 'Etc/GMT+12', 'Pacific/Apia'] as $zone) {
                foreach (['false', 'true'] as $undated) {
                    foreach ([['from' => '2026-12-27T00:00:00Z', 'until' => '2026-12-28T00:00:00Z'],
                        ['dateFrom' => '2026-12-27', 'dateUntil' => '2026-12-28']] as $window) {
                        $query = Query::parse(http_build_query($window + ['timezone' => $zone,
                            'includeUndated' => $undated, 'limit' => '41']));
                        $time = new Temporal($query);
                        $expected = array_column(array_values(array_filter($rows, static fn(array $row): bool => $time->matches(Rows::time($row)))), 'publication_uri');
                        $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', probeRows: 1);
                        $this->assertEveryPage($search, $query, $expected);
                    }
                }
            }
            // Old history contains 900 irrelevant instants. Even a one-ID probe bound cannot cause a global fallback.
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', probeRows: 1);
            $search->query(Query::parse('dateFrom=2026-12-27&dateUntil=2026-12-28'));
            self::assertLessThan(900, $search->examined());
            foreach ($search->statements() as $statement) {
                if (str_contains($statement['sql'], 'INDEXED BY tidkula_publication_order')) {
                    self::assertStringContainsString('p.sort_start >= :window_start', $statement['sql']);
                }
            }
            // A window before the current dense data has an empty running prefix and gets its first page from the seek.
            $page = $search->query(Query::parse('from=2026-12-24T00%3A00%3A00Z&until=2026-12-29T00%3A00%3A00Z'));
            self::assertCount(20, $page->items);
            self::assertStringContainsString('p.sort_start >= :window_start', $search->statements()[1]['sql']);
        } finally {
            $h->close();
        }
    }

    public function testPublisherIndexAndIntersectionPreserveEveryPageAndLanguageSemantics(): void
    {
        $h = $this->dense();
        try {
            $all = $h->database->connection()->fetchAllAssociative('SELECT publication_uri,publication_json FROM tidkula_publication ORDER BY sort_undated,sort_start,publication_uri');
            foreach (['publisher=' . rawurlencode(SyncHarness::PUBLISHER),
                'type=urn%3Atype%3Aeven&contentLanguage=de',
                'type=urn%3Atype%3Aodd&contentLanguage=de',
                'type=urn%3Atype%3Aodd&contentLanguage=de-at',
                'type=urn%3Atype%3Aeven&contentLanguage=de&includeUnknownLanguage=true',
                'type=urn%3Atype%3Aeven&contentLanguage=de-at',
                'type=urn%3Atype%3Aeven&contentLanguage=fr'] as $raw) {
                $query = Query::parse($raw . '&limit=43');
                $expected = [];
                foreach ($all as $row) {
                    $record = json_decode($row['publication_json'])->record;
                    if (isset($query->parameters['type'])) {
                        if (!in_array($query->parameters['type'], $record->contentTypes, true)) {
                            continue;
                        }
                        $language = $query->parameters['contentLanguage'];
                        $languages = $record->contentLanguages ?? [];
                        $match = (bool) array_filter($languages, static fn(string $value): bool
                            => $language === $value || (!str_contains($language, '-') && str_starts_with($value, $language . '-')));
                        $unknown = [] === $languages || in_array('und', $languages, true);
                        if (!$match && !('true' === $query->parameters['includeUnknownLanguage'] && $unknown)) {
                            continue;
                        }
                    }
                    $expected[] = $row['publication_uri'];
                }
                $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', probeRows: 4096);
                $this->assertEveryPage($search, $query, $expected);
                if (isset($query->parameters['publisher'])) {
                    self::assertCount(1, $search->statements());
                    self::assertStringContainsString('INDEXED BY tidkula_publication_publisher_order', $search->statements()[0]['sql']);
                } else {
                    self::assertStringContainsString("kind = 'type' AND value = :type", $search->statements()[0]['sql']);
                    self::assertStringNotContainsString('l.publication_id = t.publication_id', $search->statements()[0]['sql']);
                    self::assertLessThanOrEqual(10, count($search->statements()[0]['parameters']));
                }
            }
        } finally {
            $h->close();
        }
    }

    public function testAnExactIdStillUsesItsUniqueProbeWhenPublisherIsAlsoSupplied(): void
    {
        $h = $this->dense();
        try {
            $row = $h->database->connection()->fetchAssociative('SELECT publication_uri FROM tidkula_publication ORDER BY id DESC LIMIT 1');
            self::assertIsArray($row);
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', workBudget: 100);
            $result = $search->query(Query::parse(http_build_query(['id' => $row['publication_uri'], 'publisher' => SyncHarness::PUBLISHER])));
            self::assertSame([$row['publication_uri']], array_column($result->items, 'id'));
            self::assertSame(0, $search->examined());
            self::assertStringContainsString('WHERE publication_uri = :id', $search->statements()[0]['sql']);
        } finally {
            $h->close();
        }
    }

    public function testRunningRowsConsumeBudgetButDatesAfterTheBoundaryDoNot(): void
    {
        $h = $this->dense();
        try {
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', workBudget: 100, probeRows: 1);
            try {
                $search->query(Query::parse('dateFrom=2026-12-27&dateUntil=2026-12-28'));
                self::fail('A large running set bypassed the work budget.');
            } catch (WorkBudgetExceeded) {
                self::assertSame(101, $search->examined());
            }
            $db = $h->database->connection();
            $db->executeStatement("UPDATE tidkula_publication SET start_date='2030-01-02',end_date='2030-01-03',sort_start=1893542400 WHERE time_kind='date'");
            $db->executeStatement("UPDATE tidkula_publication SET start_utc='+002030-01-02T00:00:00Z',end_utc='+002030-01-03T00:00:00Z',sort_start=1893542400 WHERE time_kind='interval'");
            $page = $search->query(Query::parse('from=2030-01-01T00%3A00%3A00Z&until=2030-01-04T00%3A00%3A00Z'));
            self::assertCount(20, $page->items);
            self::assertSame(21, $search->examined());
            $db->executeStatement('DROP INDEX tidkula_publication_publisher_order');
            self::assertFalse((new DatabaseSetup($h->database))->isInstalled());
            $this->expectException(IndexUnavailable::class);
            $this->expectExceptionMessage(DatabaseSetup::SCHEMA_ERROR);
            $search->query(Query::parse(''));
        } finally {
            $h->close();
        }
    }

    /** @param list<string> $expected */
    private function assertEveryPage(Search $search, Query $query, array $expected): void
    {
        $offset = 0;
        do {
            $page = $search->query($query);
            self::assertSame(array_slice($expected, $offset, (int) $query->parameters['limit']), array_column($page->items, 'id'));
            $offset += count($page->items);
            self::assertSame($offset < count($expected), isset($page->next));
            if (isset($page->next)) {
                $query = Query::parse((string) parse_url($page->next, PHP_URL_QUERY));
            }
        } while (isset($page->next));
    }

    private function dense(): SyncHarness
    {
        $h = new SyncHarness();
        $base = new DateTimeImmutable('2026-12-25T00:00:00Z');
        $items = [];
        for ($i = 0; $i < 1800; ++$i) {
            $p = $h->publication('39c3-infrastructure');
            $p->id .= '-' . sprintf('%04d', $i);
            $p->record->contentTypes = [$i % 2 ? 'urn:type:odd' : 'urn:type:even'];
            if ($i % 4) {
                $p->record->contentLanguages = [match ($i % 4) {
                    1 => 'de-at',
                    2 => 'und',
                    default => 'en',
                }];
            }
            if ($i < 900) {
                $p->record->time = (object) ['kind' => 'instant', 'at' => '2010-01-01T00:00:00Z'];
            } elseif ($i % 2) {
                $start = $base->modify('+' . ($i % 3) . ' days');
                $p->record->time = (object) ['kind' => 'date', 'start' => $start->format('Y-m-d'), 'end' => $start->modify('+3 days')->format('Y-m-d')];
                if ($i % 5) {
                    $p->record->time->timezone = ['Pacific/Kiritimati', 'Etc/GMT+12', 'Pacific/Apia', 'Europe/Berlin'][$i % 4];
                }
            } else {
                $start = $base->modify('+' . ($i % 3) . ' days');
                $p->record->time = (object) ['kind' => 'interval', 'start' => $start->format('Y-m-d\TH:i:s\Z'), 'end' => $start->modify('+3 days')->format('Y-m-d\TH:i:s\Z')];
            }
            if (0 === $i % 89) {
                unset($p->record->time);
            }
            $items[] = $h->updated($p, $i + 1);
        }
        foreach (array_chunk($items, 100) as $page => $chunk) {
            $h->page(0 === $page ? SyncHarness::FEED : SyncHarness::FEED . '?afterChangeNumber=' . $page * 100, $chunk);
        }
        $h->page(SyncHarness::FEED . '?afterChangeNumber=1800', []);
        $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $h->sync()->run($id)->outcome->value);
        return $h;
    }
}
