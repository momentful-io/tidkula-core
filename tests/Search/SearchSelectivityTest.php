<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\Temporal;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\Rows;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchSelectivityTest extends TestCase
{
    public function testDominantPublisherWithRareFiltersUsesProbesOnEveryPage(): void
    {
        $h = $this->skew();
        try {
            foreach (['q=quantumneedle', 'type=urn%3Atype%3Arare', 'contentLanguage=eo',
                'relationPredicate=urn%3Agroup&relationTarget=urn%3Asmall'] as $filter) {
                $search = $this->search($h);
                $this->walk($h, $search, Query::parse('publisher=' . rawurlencode(SyncHarness::PUBLISHER) . '&' . $filter . '&limit=2'), 'probe');
            }
        } finally {
            $h->close();
        }
    }

    public function testPublisherWithoutSelectiveFiltersKeepsItsOrderedIndexIncludingWindowsAndUndated(): void
    {
        $h = $this->skew();
        try {
            foreach (['', '&from=2026-01-03T00%3A00%3A00Z&until=2026-01-06T00%3A00%3A00Z',
                '&dateFrom=2026-01-03&dateUntil=2026-01-06&timezone=Pacific%2FKiritimati&includeUndated=true'] as $window) {
                $search = $this->search($h);
                $this->walk($h, $search, Query::parse('publisher=' . rawurlencode(SyncHarness::PUBLISHER) . '&limit=7' . $window), 'publisher');
            }
        } finally {
            $h->close();
        }
    }

    public function testRareLanguagePrecedesIntersectionAndUnknownAndResidualResultsStayIdentical(): void
    {
        $h = $this->skew();
        try {
            foreach (['fr', 'eo'] as $language) {
                $this->walk($h, $this->search($h), Query::parse('type=urn%3Aevent&contentLanguage=' . $language . '&limit=2'), 'language');
                $this->walk($h, $this->search($h), Query::parse('type=urn%3Aevent&contentLanguage=' . $language . '&includeUnknownLanguage=true&limit=5'), 'unknown');
            }
            $this->walk($h, $this->search($h), Query::parse('type=urn%3Aevent&contentLanguage=zz&limit=2'), 'intersection');
            $this->walk($h, $this->search($h), Query::parse('type=urn%3Aevent&contentLanguage=zz&relationPredicate=urn%3Agroup&relationTarget=urn%3Asmall&limit=2'), 'relation-first');
        } finally {
            $h->close();
        }
    }

    private function search(SyncHarness $h): Search
    {
        return SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', probeRows: 12);
    }

    private function walk(SyncHarness $h, Search $search, Query $query, string $path): void
    {
        $expected = $this->reference($h, $query);
        $offset = 0;
        do {
            $page = $search->query($query);
            self::assertSame(array_slice($expected, $offset, (int) $query->parameters['limit']), array_column($page->items, 'id'));
            $offset += count($page->items);
            self::assertSame($offset < count($expected), isset($page->next));
            $sql = array_column($search->statements(), 'sql');
            $counts = array_values(array_filter($sql, static fn(string $s): bool => str_contains($s, 'probe_candidates')));
            if ('publisher' === $path) {
                self::assertSame([], $counts);
                self::assertTrue((bool) array_filter($sql, static fn(string $s): bool
                    => str_contains($s, 'publication_publisher_order') || str_contains($s, 'UNION ALL')));
            } elseif ('unknown' !== $path) {
                self::assertSame(0, $search->examined());
                if ('language' === $path) {
                    self::assertCount(2, $counts);
                    self::assertStringContainsString('value = :language', $counts[1]);
                    self::assertStringNotContainsString('l.publication_id = t.publication_id', implode(' ', $sql));
                } elseif ('relation-first' === $path) {
                    self::assertCount(3, $counts);
                    self::assertStringContainsString('tidkula_relation', $counts[2]);
                    self::assertStringNotContainsString('l.publication_id = t.publication_id', implode(' ', $sql));
                } elseif ('intersection' === $path) {
                    self::assertCount(3, $counts);
                    self::assertStringContainsString('l.publication_id = t.publication_id', $counts[2]);
                }
                if ([] !== $page->items) {
                    $last = array_pop($sql);
                    self::assertIsString($last);
                    self::assertStringContainsString('p NOT INDEXED', $last);
                }
            }
            self::assertFalse($h->database->connection()->isTransactionActive());
            if (isset($page->next)) {
                $query = Query::parse((string) parse_url($page->next, PHP_URL_QUERY));
            }
        } while (isset($page->next));
    }

    /** @return list<string> */
    private function reference(SyncHarness $h, Query $query): array
    {
        $p = $query->parameters;
        $time = new Temporal($query);
        $expected = [];
        foreach ($h->database->connection()->iterateAssociative('SELECT * FROM tidkula_publication ORDER BY sort_undated,sort_start,publication_uri') as $row) {
            $record = json_decode($row['publication_json'])->record;
            if ((isset($p['publisher']) && $p['publisher'] !== $row['publisher_uri'])
                || (isset($p['q']) && !str_contains($row['search_text'], mb_convert_case($p['q'], MB_CASE_FOLD, 'UTF-8')))
                || (isset($p['type']) && !in_array($p['type'], $record->contentTypes, true))) {
                continue;
            }
            if (isset($p['relationTarget']) && !(bool) array_filter($record->relations ?? [], static fn(stdClass $r): bool
                => $r->predicate === $p['relationPredicate'] && $r->target === $p['relationTarget'])) {
                continue;
            }
            if (isset($p['contentLanguage'])) {
                $languages = $record->contentLanguages ?? [];
                $known = in_array($p['contentLanguage'], $languages, true);
                $unknown = [] === $languages || in_array('und', $languages, true);
                if (!$known && !('true' === $p['includeUnknownLanguage'] && $unknown)) {
                    continue;
                }
            }
            if (!$time->matches(Rows::time($row))) {
                continue;
            }
            $expected[] = $row['publication_uri'];
        }
        return $expected;
    }

    private function skew(): SyncHarness
    {
        $h = new SyncHarness();
        $byPublisher = [[], []];
        $base = new DateTimeImmutable('2026-01-01T00:00:00Z');
        for ($i = 0; $i < 240; ++$i) {
            $p = $h->publication('39c3-infrastructure');
            $p->id .= '-' . sprintf('%04d', $i);
            $p->publisher = $i < 144 ? SyncHarness::PUBLISHER : SyncHarness::PUBLISHER . '/other';
            $p->record->name = 'Skewed item ' . $i;
            $p->record->summary = $i % 31 === 0 ? 'quantumneedle' : 'ordinary content';
            $p->record->contentTypes = [$i % 31 === 0 ? 'urn:type:rare' : ($i >= 200 && $i !== 205 ? 'urn:other' : 'urn:event')];
            unset($p->record->relations);
            if ($i % 35 === 1) {
                $p->record->relations = [(object) ['predicate' => 'urn:group', 'target' => 'urn:small']];
            }
            if ($i % 31 === 0) {
                $p->record->contentLanguages = ['eo'];
            } elseif ($i >= 200) {
                $p->record->contentLanguages = ['zz'];
            } elseif ($i % 29 === 3) {
                $p->record->contentLanguages = ['fr'];
            } elseif ($i % 4) {
                $p->record->contentLanguages = [$i % 2 ? 'en' : 'und'];
            }
            $start = $base->modify('+' . $i . ' hours');
            if ($i % 3 === 0) {
                $p->record->time = (object) ['kind' => 'interval', 'start' => $start->format('Y-m-d\TH:i:s\Z'), 'end' => $start->modify('+1 day')->format('Y-m-d\TH:i:s\Z')];
            } elseif ($i % 3 === 1) {
                $p->record->time = (object) ['kind' => 'date', 'start' => $start->format('Y-m-d'), 'end' => $start->modify('+2 days')->format('Y-m-d'), 'timezone' => 'Pacific/Kiritimati'];
            }
            $which = (int) ($i >= 144);
            $byPublisher[$which][] = $h->updated($p, count($byPublisher[$which]) + 1);
        }
        foreach ($byPublisher as $which => $items) {
            $publisher = SyncHarness::PUBLISHER . ($which ? '/other' : '');
            $descriptor = $publisher . '/service';
            $feed = str_replace(SyncHarness::PUBLISHER, $publisher, SyncHarness::FEED);
            if ($which) {
                $h->set($descriptor, str_replace(
                    SyncHarness::PUBLISHER,
                    $publisher,
                    (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'),
                ), type: 'application/ld+json');
            }
            foreach (array_chunk($items, 100) as $page => $chunk) {
                $h->page(0 === $page ? $feed : $feed . '?afterChangeNumber=' . $page * 100, $chunk);
            }
            $h->page($feed . '?afterChangeNumber=' . count($items), []);
            $id = $h->sources->load($descriptor, $publisher);
            $outcome = $h->sync()->run($id);
            self::assertSame('ok', $outcome->outcome->value, json_encode($outcome, JSON_THROW_ON_ERROR));
        }
        return $h;
    }
}
