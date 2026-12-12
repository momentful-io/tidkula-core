<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SourceAvailabilityTest extends TestCase
{
    public function testAHigherRevisionExtendingOrRemovingExpiryStaysHiddenUntilCompleteRecovery(): void
    {
        foreach ([false, true] as $removeExpiry) {
            $h = new SyncHarness(new SourcePolicy(true, 1, 1));
            try {
                $p = $h->publication('40c3');
                $p->expires = '2026-12-06T12:00:02Z';
                $h->page(SyncHarness::FEED, [$h->updated($p, 1)]);
                $h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
                $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
                self::assertSame('ok', $h->sync()->run($id)->outcome->value);
                $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'expiry-policy');
                self::assertCount(1, $search->query(SearchRequest::parse(''))->items);
                $h->clock->modify('+1 hour');
                $h->set(SyncHarness::FEED . '?afterChangeNumber=1', '', 503);
                self::assertSame('error', $h->sync()->run($id)->outcome->value);
                $feed = ExportFactory::feed($h);
                $epoch = $feed->describe()->feeds[0]->epoch;
                $feed->read(FeedRequest::parse($epoch));
                $removedAt = $h->change();
                self::assertNotNull($h->source($id)['hidden_since']);
                $p->revision = 2;
                if ($removeExpiry) {
                    unset($p->expires);
                } else {
                    $p->expires = '2027-01-31T00:00:00Z';
                }
                $h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$h->updated($p, 2)]);
                $h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
                $h->clock->modify('+1 day');
                self::assertSame('partial', $h->sync(maxPages: 1)->run($id)->outcome->value);
                self::assertSame(2, $h->row('40c3')['origin_revision']);
                $hiddenSearch = $search->query(SearchRequest::parse(''));
                $hiddenFeed = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $removedAt));
                self::assertSame([], $hiddenSearch->items);
                self::assertSame([], $hiddenFeed->items);
                $h->clock->modify('+1 hour');
                self::assertSame('ok', $h->sync()->run($id)->outcome->value);
                self::assertCount(1, $search->query(SearchRequest::parse(''))->items);
                $restored = $feed->read(FeedRequest::parse($epoch, 'afterChangeNumber=' . $removedAt))->items;
                self::assertCount(1, $restored);
                self::assertSame(2, $restored[0]->data?->revision);
                self::assertGreaterThan($removedAt, $restored[0]->modified);
            } finally {
                $h->close();
            }
        }
    }

    public function testBothThresholdsAreRequiredAndPartialRecoveryCannotRestore(): void
    {
        $h = new SyncHarness(new SourcePolicy(true, 2, 20000));
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $h->set(SyncHarness::FEED . '?afterChangeNumber=108', 'bad', 200);
            $h->clock->modify('+1 day');
            $h->sync()->run($id);
            self::assertSame(1, $h->source($id)['consecutive_failures']);
            self::assertNull($h->source($id)['hidden_since']);
            $h->clock->modify('+1 day');
            $h->sync()->run($id);
            self::assertSame(2, $h->source($id)['consecutive_failures']);
            self::assertNotNull($h->source($id)['hidden_since']);
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test-search-secret');
            self::assertSame([], $search->query(SearchRequest::parse(''))->items);
            $before = $h->change();
            $feed = ExportFactory::feed($h);
            $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
            self::assertCount(8, $page->items);
            foreach ($page->items as $item) {
                self::assertNull($item->data);
            }self::assertSame($before + 8, $h->change());
            $h->clock->modify('-3 days');
            self::assertSame([], $search->query(SearchRequest::parse(''))->items);
            self::assertNotNull($h->source($id)['hidden_since']);
            // Descriptor refresh, then a valid nonterminal page, retain durable source hiding/failures.
            $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertNotNull($h->source($id)['hidden_since']);
            $h->clock->modify('+5 days');
            $p = $h->publication('39c3');
            $p->revision = 2;
            $p->updated = '2026-12-07T12:00:00Z';
            $h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$h->updated($p, 109)]);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
            self::assertSame('partial', $h->sync(maxPages: 1)->run($id)->outcome->value);
            self::assertSame(2, $h->source($id)['consecutive_failures']);
            self::assertNotNull($h->source($id)['hidden_since']);
            self::assertSame('ok', $h->sync()->run($id)->outcome->value);
            self::assertNull($h->source($id)['hidden_since']);
            self::assertSame(0, $h->source($id)['consecutive_failures']);
            self::assertCount(8, $search->query(SearchRequest::parse(''))->items);
            $restored = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch, 'afterChangeNumber=' . ($before + 8)));
            self::assertCount(8, $restored->items);
            foreach ($restored->items as $item) {
                self::assertNotNull($item->data);
            }
        } finally {
            $h->close();
        }
    }
    public function testAgeDeadlineActsWithoutAnotherNetworkAttemptAndNeverSuccessfulSourceHasMonitoringStart(): void
    {
        $h = new SyncHarness(new SourcePolicy(true, 1, 10000));
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->set(SyncHarness::FEED, 'bad');
            $h->sync()->run($id);
            self::assertNull($h->source($id)['last_success_at']);
            self::assertNull($h->source($id)['hidden_since']);
            self::assertNotNull($h->source($id)['policy_due_at']);
            $count = count($h->requests);
            $h->clock->modify('+10000 seconds');
            ExportFactory::maintenance($h)->run();
            self::assertNotNull($h->source($id)['hidden_since']);
            self::assertSame($count, count($h->requests));
            self::assertSame(1, $h->source($id)['consecutive_failures']);
        } finally {
            $h->close();
        }
    }
    public function testPolicyOffKeepsStaleDataAndExplicitDisableRestoresEligiblePayloads(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $h->clock->modify('+2 days');
            $h->set(SyncHarness::FEED . '?afterChangeNumber=108', '', 503);
            $h->sync()->run($id);
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test-search-secret');
            self::assertCount(8, $search->query(SearchRequest::parse(''))->items);
            $on = new SourceRepository($h->database, $h->store, new SourcePolicy(true, 1, 1));
            $s = $on->get($id);
            self::assertNotNull($s);
            $on->configurePolicy($s, $h->clock->now());
            self::assertNotNull($h->source($id)['hidden_since']);
            self::assertSame([], $search->query(SearchRequest::parse(''))->items);
            ExportFactory::maintenance($h)->run();
            $off = new SourceRepository($h->database, $h->store);
            $s = $off->get($id);
            self::assertNotNull($s);
            $off->configurePolicy($s, $h->clock->now());
            ExportFactory::maintenance($h)->run();
            self::assertNull($h->source($id)['hidden_since']);
            self::assertCount(8, $search->query(SearchRequest::parse(''))->items);
        } finally {
            $h->close();
        }
    }
    public function testWithdrawalsRemainUpdatedWhileUnreachable(): void
    {
        $h = new SyncHarness(new SourcePolicy(true, 1, 1));
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $p = $h->validator->validate((string) file_get_contents(dirname(__DIR__) . '/Fixtures/date-protocol/examples/ccc-events/lifecycle/infrastructure-withdrawn.json'));
            $h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$h->updated($p, 109)]);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
            $h->clock->modify('+1 day');
            $h->sync()->run($id);
            $h->set(SyncHarness::FEED . '?afterChangeNumber=109', 'bad');
            $h->clock->modify('+1 day');
            $h->sync()->run($id);
            $feed = ExportFactory::feed($h);
            $page = $feed->read(FeedRequest::parse($feed->describe()->feeds[0]->epoch));
            $withdrawn = array_values(array_filter($page->items, static fn($i): bool => null !== $i->data));
            self::assertCount(1, $withdrawn);
            self::assertSame('withdrawn', $withdrawn[0]->data?->status->value);
            self::assertNull($h->row('39c3-infrastructure')['hidden_reason']);
        } finally {
            $h->close();
        }
    }
    /** @return iterable<string,array{bool,?int,?int}> */
    public static function invalid(): iterable
    {
        yield 'missing both' => [true,null,null];
        yield 'missing age' => [true,2,null];
        yield 'missing failures' => [true,null,5];
        yield 'zero' => [true,0,1];
        yield 'negative even off' => [false,1,-1];
    }
    #[DataProvider('invalid')]
    public function testInvalidThresholdsFailClearly(bool $on, ?int $n, ?int $t): void
    {
        $this->expectException(InvalidArgumentException::class);
        new SourcePolicy($on, $n, $t);
    }
}
