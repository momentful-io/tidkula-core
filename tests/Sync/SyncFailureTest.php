<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use DateTimeImmutable;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SyncFailureTest extends TestCase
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

    public function testCredentialUrlRejectsTheWholePageWithoutAdvancingOrLeaking(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $before = $this->h->snapshot(false);
        $valid = $this->h->publication('40c3');
        $valid->revision = 2;
        $bad = $this->h->publication('39c3');
        $bad->revision = 2;
        $bad->record->url = 'https://private-marker:secret-marker@example.com/path';
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$this->h->updated($valid, 109), $this->h->updated($bad, 110)]);
        $this->h->clock->modify('+1 day');
        $result = $this->h->sync()->run($id);
        self::assertSame('invalid-uri', $result->error);
        self::assertSame($before, $this->h->snapshot(false));
        self::assertSame(SyncHarness::FEED . '?afterChangeNumber=108', $this->h->source($id)['active_next_uri']);
        self::assertStringNotContainsString('private-marker', json_encode($result, JSON_THROW_ON_ERROR));
        $feed = ExportFactory::feed($this->h);
        $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
        self::assertStringNotContainsString('private-marker', (new Responses())->feedResponse($page));
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'test-search-secret');
        foreach ($search->query(SearchRequest::parse(''))->items as $item) {
            self::assertStringNotContainsString('private-marker', $item->canonicalJson);
        }
    }

    public function testRunThatCommitsProgressThenFailsCountsOnceAndResumes(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=104', '{invalid');
        $result = $this->h->sync()->run($id);
        self::assertSame('error', $result->outcome->value);
        self::assertSame(1, $result->pages);
        self::assertCount(4, $this->h->snapshot()['publication']);
        $source = $this->h->source($id);
        self::assertSame(1, $source['consecutive_failures']);
        self::assertSame('invalid-json', $source['last_error_code']);
        self::assertNull($source['last_success_at']);
        self::assertSame(SyncHarness::FEED . '?afterChangeNumber=104', $source['pending_next_uri']);
        $before = $this->h->snapshot();
        $requests = $this->h->requests;
        self::assertSame('waiting', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($before, $this->h->snapshot());
        self::assertSame($requests, $this->h->requests);
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=104', 'ccc-events/feed/initial-2.json');
        $this->h->clock->sleep(60);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame(1, $this->h->source($id)['consecutive_failures']);
        self::assertNull($this->h->source($id)['last_success_at']);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(0, $this->h->source($id)['consecutive_failures']);
        self::assertNotNull($this->h->source($id)['last_success_at']);
    }

    /** @return iterable<string, array{int, list<string>, int, int}> */
    public static function retries(): iterable
    {
        yield 'normal' => [500, [], 60, 60];
        yield '429 above local maximum' => [429, ['Retry-After: 999999999'], 999999999, 999999999];
        yield '429 GMT date above local maximum' => [429, ['Retry-After: Tue, 08 Dec 2026 12:00:00 GMT'], 172800, 172800];
        yield '429 requested later' => [429, ['Retry-After: 600'], 600, 600];
        yield '503 random overload rule' => [503, [], 3600, 7200];
        yield '503 later request' => [503, ['Retry-After: 10800'], 10800, 10800];
        yield '503 GMT date' => [503, ['Retry-After: Sun, 06 Dec 2026 15:00:00 GMT'], 10800, 10800];
    }

    /** @param list<string> $headers */
    #[DataProvider('retries')]
    public function testRetryPolicyIsBoundedAndUsesServerDelay(int $status, array $headers, int $min, int $max): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, '{}', $status, headers: $headers);
        $timezone = date_default_timezone_get();
        date_default_timezone_set('Asia/Tokyo');
        try {
            self::assertSame('error', $this->h->sync()->run($id)->outcome->value);
        } finally {
            date_default_timezone_set($timezone);
        }
        $source = $this->h->source($id);
        $delay = (new DateTimeImmutable($source['retry_after_at']))->getTimestamp() - $this->h->clock->now()->getTimestamp();
        self::assertGreaterThanOrEqual($min, $delay);
        self::assertLessThanOrEqual($max, $delay);
        self::assertSame(1, $source['consecutive_failures']);
        self::assertNull($source['last_success_at']);
        $requests = count($this->h->requests);
        $this->h->clock->modify('+' . ($min - 1) . ' seconds');
        self::assertSame('waiting', $this->h->sync()->run($id)->outcome->value);
        self::assertCount($requests, $this->h->requests);
    }

    /** @return iterable<string, array{int, ?string, list<int>}> */
    public static function repeatedRateLimits(): iterable
    {
        yield 'publisher interval' => [3600, null, [3600, 7200, 14400, 28800, 57600, 86400, 86400]];
        yield 'same Retry-After' => [60, '3600', [3600, 7200, 14400]];
        yield 'Retry-After above maximum' => [60, '172800', [172800, 172800]];
    }

    /** @param list<int> $delays */
    #[DataProvider('repeatedRateLimits')]
    public function testRepeated429IncreasesThePublisherOrServerDelayUpToTheCap(int $pollInterval, ?string $retryAfter, array $delays): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->database->connection()->update('tidkula_source', ['poll_interval' => $pollInterval], ['id' => $id]);
        $headers = null === $retryAfter ? [] : ['Retry-After: ' . $retryAfter];
        $this->h->set(SyncHarness::FEED, '{}', 429, headers: $headers);
        foreach ($delays as $index => $delay) {
            $now = $this->h->clock->now()->getTimestamp();
            self::assertSame('error', $this->h->sync()->run($id)->outcome->value);
            $source = $this->h->source($id);
            self::assertSame($index + 1, $source['consecutive_failures']);
            self::assertSame($delay, (new DateTimeImmutable($source['retry_after_at']))->getTimestamp() - $now);
            $requests = count($this->h->requests);
            $this->h->clock->sleep($delay - 1);
            self::assertSame('waiting', $this->h->sync()->run($id)->outcome->value);
            self::assertCount($requests, $this->h->requests);
            $this->h->clock->sleep(1);
        }
    }

    public function testOlderWithdrawalCannotReplaceANewerActivePublication(): void
    {
        $known = $this->h->publication('39c3');
        $known->revision = 3;
        $this->h->page(SyncHarness::FEED, [$this->h->updated($known, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $canonical = $this->h->row('39c3')['publication_json'];
        $withdrawal = $this->h->publication('39c3');
        $withdrawal->revision = 2;
        $withdrawal->status = 'withdrawn';
        unset($withdrawal->record);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($withdrawal, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(3, $this->h->row('39c3')['origin_revision']);
        self::assertSame('active', $this->h->row('39c3')['origin_status']);
        self::assertSame($canonical, $this->h->row('39c3')['publication_json']);
        $search = SearchFactory::create($this->h->database, new DatabaseSetup($this->h->database), $this->h->clock, 'older-withdrawal');
        self::assertSame([$canonical], array_column($search->query(SearchRequest::parse('id=' . rawurlencode($known->id)))->items, 'canonicalJson'));
    }

    public function testDisabledAndUnsolicited304CannotClaimCompletedSuccess(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $db = $this->h->database->connection();
        $db->update('tidkula_source', ['consecutive_failures' => 2], ['id' => $id]);
        $this->h->set(SyncHarness::FEED, '', 304);
        self::assertSame('partial', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(2, $this->h->source($id)['consecutive_failures']);
        self::assertNull($this->h->source($id)['last_success_at']);
        self::assertSame(SyncHarness::FEED, $this->h->source($id)['pending_next_uri']);
        $db->update('tidkula_source', ['enabled' => 0, 'status' => 'disabled'], ['id' => $id]);
        $before = $this->h->snapshot();
        $requests = $this->h->requests;
        self::assertSame('disabled', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($before, $this->h->snapshot());
        self::assertSame($requests, $this->h->requests);
    }

    public function testExpiryAtEquivalentOffsetCutoffNeverBecomesExportableThroughDuplicateOrStaleInput(): void
    {
        $p = $this->h->publication('40c3');
        $p->revision = 2;
        $p->expires = '2027-01-31T01:00:00+01:00';
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $this->h->clock->modify('2027-01-31T00:00:00Z');
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame('+002027-01-31T00:00:00Z', $this->h->row('40c3')['expires_at']);
        self::assertSame('expired', $this->h->row('40c3')['hidden_reason']);
        self::assertSame('absent', $this->h->row('40c3')['export_state']);
        self::assertSame(0, $this->h->change());
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($p, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(0, $this->h->change());
        $stale = clone $p;
        $stale->revision = 1;
        unset($stale->expires);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', [$this->h->updated($stale, 3)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=3', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(2, $this->h->row('40c3')['origin_revision']);
        self::assertSame('expired', $this->h->row('40c3')['hidden_reason']);
        self::assertSame(0, $this->h->change());
        $p->revision = 3;
        unset($p->expires);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=3', [$this->h->updated($p, 4)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=4', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame('updated', $this->h->row('40c3')['export_state']);
        self::assertSame(3, $this->h->row('40c3')['origin_revision']);
        self::assertSame(1, $this->h->change());
    }

    public function testEquivalentIntegerSpellingsStillEnforceRevisionConflictProtection(): void
    {
        $p = $this->h->publication('39c3');
        $p->revision = 1.0;
        $page = (object) ['license' => 'https://license.example/terms', 'next' => SyncHarness::FEED . '?afterChangeNumber=1',
            'items' => [(object) ['id' => $p->id, 'kind' => 'date-publication', 'modified' => 1.0, 'state' => 'updated', 'data' => $p]]];
        $this->h->set(SyncHarness::FEED, json_encode($page, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(1, $this->h->row('39c3')['origin_revision']);
        $p->record->name->en = 'Conflict at the same numeric revision';
        $page->items[0]->modified = 2.0;
        $page->next = SyncHarness::FEED . '?afterChangeNumber=2';
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=1', json_encode($page, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
        $this->h->clock->sleep(3600);
        self::assertSame('revision-conflict', $this->h->sync()->run($id)->error);
        self::assertSame(1, $this->h->change());
    }

    public function testLargestWireCountersRemainExactAndSeparateFromTheLocalCounter(): void
    {
        $p = $this->h->publication('39c3');
        $p->revision = CanonicalJson::MAX_INTEGER;
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, CanonicalJson::MAX_INTEGER)]);
        $tail = SyncHarness::FEED . '?afterChangeNumber=' . CanonicalJson::MAX_INTEGER;
        $this->h->page($tail, []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(CanonicalJson::MAX_INTEGER, $this->h->row('39c3')['origin_revision']);
        self::assertSame(CanonicalJson::MAX_INTEGER, $this->h->snapshot()['source_item'][0]['upstream_modified']);
        self::assertSame($tail, $this->h->source($id)['active_next_uri']);
        self::assertSame(1, $this->h->change());
    }

    public function testFailureBackoffNeverPollsBeforeThePublisherInterval(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->database->connection()->update('tidkula_source', ['poll_interval' => 3600], ['id' => $id]);
        $this->h->set(SyncHarness::FEED, '{}', 500);
        self::assertSame('error', $this->h->sync()->run($id)->outcome->value);
        $retry = new DateTimeImmutable($this->h->source($id)['retry_after_at']);
        self::assertSame(3600, $retry->getTimestamp() - $this->h->clock->now()->getTimestamp());
        $this->h->clock->sleep(60);
        $requests = $this->h->requests;
        self::assertSame('waiting', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($requests, $this->h->requests);
    }
}
