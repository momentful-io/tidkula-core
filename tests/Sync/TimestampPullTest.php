<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\FeedOrdering;
use Tidkula\Core\Domain\Protocol\FeedPosition;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class TimestampPullTest extends TestCase
{
    public function testEqualTimestampPagesPersistAndResumeTheCompleteIdWithoutLosingItems(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            foreach (['a', 'b?part=x%2By+literal', 'c', 'd'] as $name) {
                $publication = $h->publication('39c3');
                $publication->id = SyncHarness::PUBLISHER . '/publications/' . $name;
                $items[] = $h->updated($publication, 1796558395000000);
            }
            $middle = self::next($items[1]->modified, $items[1]->id);
            $tail = self::next($items[3]->modified, $items[3]->id);
            self::page($h, SyncHarness::FEED, $middle, array_slice($items, 0, 2));
            self::page($h, $middle, $tail, array_slice($items, 2));
            self::page($h, $tail, $tail, []);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Partial, $h->sync(maxPages: 1)->run($id)->outcome);
            self::assertSame($middle, $h->source($id)['pending_next_uri']);
            self::assertSame($items[1]->id, FeedPosition::fromUri($middle)->id);
            self::assertNull($h->source($id)['active_generation']);
            self::assertCount(2, $h->snapshot()['publication']);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($id)->outcome);
            self::assertSame($tail, $h->source($id)['active_next_uri']);
            self::assertCount(4, $h->snapshot()['publication']);
            self::assertSame([1796558395000000], array_unique(
                array_column($h->snapshot()['source_item'], 'upstream_modified'),
            ));
            self::assertSame(4, $h->change());
            self::assertSame(FeedOrdering::TimestampId, FeedPosition::fromUri($tail)->ordering);
            self::assertSame($items[3]->id, FeedPosition::fromUri($tail)->id);
        } finally {
            $h->close();
        }
    }

    public function testDescendingTiesRejectTheWholePageWithoutAdvancingProgress(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            foreach (['b', 'a'] as $name) {
                $publication = $h->publication('39c3');
                $publication->id = SyncHarness::PUBLISHER . '/publications/' . $name;
                $items[] = $h->updated($publication, 1796558395000000);
            }
            self::page($h, SyncHarness::FEED, self::next($items[1]->modified, $items[1]->id), $items);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $result = $h->sync()->run($id);
            self::assertSame(SyncOutcome::Error, $result->outcome);
            self::assertSame('invalid-page', $result->error);
            self::assertSame([], $h->snapshot()['publication']);
            self::assertSame(SyncHarness::FEED, $h->source($id)['pending_next_uri']);
        } finally {
            $h->close();
        }
    }

    /** @return iterable<array{string, string}> */
    public static function literalPlusPositions(): iterable
    {
        yield ['a+literal', 'raw'];
        yield ['a+literal', 'encoded'];
        yield ['a%2Bliteral', 'encoded'];
    }

    #[DataProvider('literalPlusPositions')]
    public function testFeedPositionsPreservePlusAndDecodePercentEscapesOnlyOnce(string $suffix, string $encoding): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->publication('39c3');
            $p->id = SyncHarness::PUBLISHER . '/publications/' . $suffix;
            $modified = 1796558395000000;
            $next = SyncHarness::FEED . '?afterTimestamp=' . $modified . '&afterId='
                . ('raw' === $encoding ? $p->id : rawurlencode($p->id));
            self::page($h, SyncHarness::FEED, $next, [$h->updated($p, $modified)]);
            self::page($h, $next, $next, []);
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame($p->id, FeedPosition::fromUri($next)->id);
            self::assertSame($next, $h->source($source)['active_next_uri']);
            self::assertContains($next, $h->requests);
            self::assertSame($p->id, $h->snapshot()['publication'][0]['publication_uri']);
        } finally {
            $h->close();
        }
    }

    public function testTimestampProgressPreservesRevisionConflictsExpiryAndAuthoritativeWithdrawals(): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->publication('39c3');
            $p->revision = 100;
            $p->expires = '2026-12-06T12:10:00Z';
            $first = self::next(1000, $p->id);
            self::page($h, SyncHarness::FEED, $first, [$h->updated($p, 1000)]);
            self::page($h, $first, $first, []);
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            $before = $h->snapshot(false);
            $conflict = clone $p;
            $conflict->record = clone $p->record;
            self::assertInstanceOf(stdClass::class, $conflict->record);
            $conflict->record->name = 'Conflicting same revision';
            $second = self::next(2000, $p->id);
            self::page($h, $first, $second, [$h->updated($conflict, 2000)]);
            $h->clock->modify('+61 seconds');
            self::assertSame('revision-conflict', $h->sync()->run($source)->error);
            self::assertSame($before, $h->snapshot(false));
            self::assertSame($first, $h->source($source)['active_next_uri']);

            $p->revision = 101;
            $p->record->name = 'Higher revision';
            self::page($h, $first, $second, [$h->updated($p, 2000)]);
            self::page($h, $second, $second, []);
            $h->clock->modify('+61 seconds');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame((new CanonicalJson())->encode($p), $h->row('39c3')['publication_json']);

            $h->clock->modify('2026-12-06T12:11:00Z');
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'timestamp-test');
            self::assertSame([], $search->query(SearchRequest::parse('id=' . rawurlencode($p->id)))->items);
            $feed = ExportFactory::feed($h);
            $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
            self::assertNull($page->items[0]->data);

            $withdrawal = clone $p;
            $withdrawal->revision = 102;
            $withdrawal->updated = '2026-12-06T12:11:00Z';
            $withdrawal->status = 'withdrawn';
            unset($withdrawal->record, $withdrawal->expires);
            $third = self::next(3000, $p->id);
            self::page($h, $second, $third, [$h->updated($withdrawal, 3000)]);
            self::page($h, $third, $third, []);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame((new CanonicalJson())->encode($withdrawal), $h->row('39c3')['publication_json']);
            $lastChange = $h->change();

            $fourth = self::next(4000, $p->id);
            self::page($h, $third, $fourth, [$h->updated($p, 4000)]);
            self::page($h, $fourth, $fourth, []);
            $h->clock->modify('+61 seconds');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame($fourth, $h->source($source)['active_next_uri']);
            self::assertSame((new CanonicalJson())->encode($withdrawal), $h->row('39c3')['publication_json']);
            self::assertSame($lastChange, $h->change());
        } finally {
            $h->close();
        }
    }

    /** @return iterable<array{int, bool}> */
    public static function feedUrlLengths(): iterable
    {
        yield [8000, true];
        yield [8001, false];
    }

    #[DataProvider('feedUrlLengths')]
    public function testComposedUrlCapacityIsEnforcedBeforeCommittingAPage(int $length, bool $valid): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->publication('39c3');
            $p->id = SyncHarness::PUBLISHER . '/publications/';
            $p->id .= str_repeat(':', 2048 - strlen($p->id));
            $query = '?' . http_build_query(
                ['afterTimestamp' => 9007199254740991, 'afterId' => $p->id],
                '',
                '&',
                PHP_QUERY_RFC3986,
            );
            $feed = SyncHarness::FEED . str_repeat('a', $length - strlen($query) - strlen(SyncHarness::FEED));
            self::assertLessThanOrEqual(2048, strlen($feed));
            $next = $feed . $query;
            self::assertSame($length, strlen($next));
            $service = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
            $service->feeds[0]->id = $service->feeds[0]->url = $feed;
            $h->set(SyncHarness::DESCRIPTOR, json_encode($service, JSON_THROW_ON_ERROR), type: 'application/ld+json');
            self::page($h, $feed, $next, [$h->updated($p, 9007199254740991)]);
            self::page($h, $next, $next, []);
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $result = $h->sync()->run($source);
            self::assertSame($valid ? SyncOutcome::Ok : SyncOutcome::Error, $result->outcome);
            self::assertCount($valid ? 1 : 0, $h->snapshot()['publication']);
            self::assertSame($valid ? $next : null, $h->source($source)['active_next_uri']);
            self::assertSame($valid ? 1 : 0, $h->change());
            if ($valid) {
                self::assertContains($next, $h->requests);
            } else {
                self::assertNotContains($next, $h->requests);
                self::assertSame($feed, $h->source($source)['pending_next_uri']);
            }
        } finally {
            $h->close();
        }
    }

    /** @return iterable<array{string}> */
    public static function invalidCursors(): iterable
    {
        yield ['afterTimestamp=1'];
        yield ['afterId=https%3A%2F%2Fpublisher.example%2Fid'];
        yield ['afterTimestamp=1&afterId='];
        yield ['afterTimestamp=1&afterId=12'];
        yield ['afterTimestamp=01&afterId=https%3A%2F%2Fpublisher.example%2Fid'];
        yield ['afterTimestamp=9007199254740992&afterId=https%3A%2F%2Fpublisher.example%2Fid'];
        yield ['afterChangeNumber=1&afterTimestamp=1&afterId=https%3A%2F%2Fpublisher.example%2Fid'];
        yield ['afterTimestamp=1&afterId=https%3A%2F%2Fpublisher.example%2Fid&%61fterId=https%3A%2F%2Fpublisher.example%2Fother'];
    }

    #[DataProvider('invalidCursors')]
    public function testAmbiguousOrMalformedPositionsAreRejected(string $query): void
    {
        $this->expectException(InvalidDocument::class);
        FeedPosition::fromUri(SyncHarness::FEED . '?' . $query);
    }

    private static function next(int $modified, string $id): string
    {
        return SyncHarness::FEED . '?' . http_build_query(
            ['afterTimestamp' => $modified, 'afterId' => $id],
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
    }

    /** @param list<object> $items */
    private static function page(SyncHarness $h, string $request, string $next, array $items): void
    {
        $h->set($request, json_encode(
            ['license' => 'https://license.example/terms', 'next' => $next, 'items' => $items],
            JSON_THROW_ON_ERROR,
        ));
    }
}
