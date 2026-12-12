<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use Doctrine\DBAL\Configuration;
use Doctrine\DBAL\DriverManager;
use Doctrine\DBAL\Exception;
use JsonException;
use PDO;
use PHPUnit\Framework\TestCase;
use ReflectionProperty;
use RuntimeException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository as PublicationStore;
use Tidkula\Core\Tests\Support\AfterProbeMiddleware;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchSnapshotTest extends TestCase
{
    public function testConcurrentSyncAtProbeBoundCannotDropAnExistingMatchAndTakesNoWriterLock(): void
    {
        $h = $this->seed(4);
        $writer = null;
        try {
            $reader = $h->database->connection();
            $params = $reader->getParams();
            $path = $params['path'] ?? throw new RuntimeException('Expected an isolated on-disk fixture.');
            $writer = new Database($path, busyTimeoutMs: 100);
            $store = new PublicationStore($writer);
            $items = [];
            for ($i = 1; $i <= 2; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id .= '-' . $i;
                $p->revision = 2;
                $p->record->contentTypes = ['urn:type:match'];
                $items[] = $h->updated($p, 4 + $i);
            }
            $http = new BoundedHttpClient(new MockHttpClient(static function (string $method, string $url) use ($items): MockResponse {
                $page = str_ends_with($url, '=6') ? [] : $items;
                $next = [] === $page ? $url : SyncHarness::FEED . '?afterChangeNumber=6';
                return new MockResponse(
                    json_encode(['license' => 'https://license.example/terms', 'next' => $next, 'items' => $page], JSON_THROW_ON_ERROR),
                    ['response_headers' => ['Content-Type: application/json']],
                );
            }));
            $sources = SyncFactory::sources($writer, $http, $h->validator, $store, $h->clock);
            $sync = SyncFactory::sync($writer, $sources, $store, $h->validator, $http, $h->clock);
            $sourceId = $h->sources->all()[0]->id;
            $h->clock->modify('+61 seconds');
            $fired = false;
            $config = new Configuration();
            $config->setMiddlewares([new AfterProbeMiddleware(function () use ($sync, $sourceId, &$fired): void {
                if (!$fired) {
                    $fired = true;
                    // A BEGIN IMMEDIATE reader would block this actual SourceSync commit.
                    self::assertSame('ok', $sync->run($sourceId)->outcome->value);
                }
            })]);
            $reader->close();
            $reader = DriverManager::getConnection($params, $config);
            $reader->executeStatement('PRAGMA foreign_keys=ON');
            (new ReflectionProperty($h->database, 'connection'))->setValue($h->database, $reader);
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', probeRows: 2);
            $page = $search->query(Query::parse('type=urn%3Atype%3Amatch&limit=100'));
            self::assertTrue($fired);
            self::assertSame([SyncHarness::PUBLISHER . '/publications/39c3-infrastructure-3',
                SyncHarness::PUBLISHER . '/publications/39c3-infrastructure-4'], array_column($page->items, 'id'));
            $this->assertEnded($h);
            self::assertCount(4, $search->query(Query::parse('type=urn%3Atype%3Amatch'))->items);
            $this->assertEnded($h);
        } finally {
            $writer?->connection()->close();
            $h->close();
        }
    }

    public function testReadTransactionEndsAfterSuccessCursorErrorsBudgetAndSqlFailures(): void
    {
        $h = $this->seed(105);
        try {
            $db = $h->database->connection();
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test');
            $db->executeStatement('PRAGMA query_only=ON');
            $first = $search->query(Query::parse('limit=1'));
            self::assertNotNull($first->next);
            $this->assertEnded($h);
            foreach (['cursor=invalid', (string) parse_url($first->next, PHP_URL_QUERY) . '&q=changed'] as $raw) {
                try {
                    $search->query(Query::parse($raw));
                    self::fail('Invalid cursor accepted.');
                } catch (InvalidQuery $e) {
                    self::assertSame(400, $e->status);
                }
                $this->assertEnded($h);
            }
            $h->clock->modify('+901 seconds');
            try {
                $search->query(Query::parse((string) parse_url($first->next, PHP_URL_QUERY)));
                self::fail('Expired cursor accepted.');
            } catch (InvalidQuery $e) {
                self::assertSame(410, $e->status);
            }
            $this->assertEnded($h);
            try {
                (SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test', workBudget: 100))
                    ->query(Query::parse('q=zz'));
                self::fail('Budget accepted.');
            } catch (WorkBudgetExceeded) {
                $this->assertEnded($h);
            }
            $db->executeStatement('PRAGMA query_only=OFF');
            $db->executeStatement('ALTER TABLE tidkula_publication RENAME COLUMN search_text TO private_broken');
            try {
                $search->query(Query::parse(''));
                self::fail('Broken SQL accepted.');
            } catch (IndexUnavailable $error) {
                self::assertInstanceOf(Exception::class, $error->getPrevious());
                $this->assertEnded($h);
            }
            $db->executeStatement('ALTER TABLE tidkula_publication RENAME COLUMN private_broken TO search_text');
            $db->executeStatement("UPDATE tidkula_publication SET publication_json='{' WHERE id=1");
            try {
                $search->query(Query::parse(''));
                self::fail('Broken original accepted.');
            } catch (IndexUnavailable $error) {
                self::assertInstanceOf(JsonException::class, $error->getPrevious());
                $this->assertEnded($h);
            }
            $db->executeStatement('DROP INDEX tidkula_publication_publisher_order');
            try {
                $search->query(Query::parse(''));
                self::fail('Old schema accepted.');
            } catch (IndexUnavailable) {
                $this->assertEnded($h);
            }
        } finally {
            $h->close();
        }
    }

    public function testAnchorAndUrlPreflightErrorsAlsoReleaseTheirSnapshot(): void
    {
        $h = $this->seed(4);
        try {
            $db = $h->database->connection();
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test');
            $first = $search->query(Query::parse('limit=1'));
            self::assertNotNull($first->next);
            $id = $db->fetchOne('SELECT id FROM tidkula_publication WHERE publication_uri=?', [$first->items[0]->id]);
            $db->executeStatement('DELETE FROM tidkula_source_item WHERE publication_id=?', [$id]);
            $db->executeStatement('DELETE FROM tidkula_publication WHERE id=?', [$id]);
            try {
                $search->query(Query::parse((string) parse_url($first->next, PHP_URL_QUERY)));
                self::fail('Gone anchor accepted.');
            } catch (InvalidQuery $e) {
                self::assertSame(410, $e->status);
            }
            $this->assertEnded($h);
            $db->executeStatement('UPDATE tidkula_feed_state SET feed_url=?', ['https://index.example/' . str_repeat('a', 1750) . '/feeds/local']);
            try {
                $search->query(Query::parse('q=' . rawurlencode(str_repeat('𝄞', 512))));
                self::fail('Oversized page URL accepted.');
            } catch (InvalidQuery $e) {
                self::assertSame(400, $e->status);
            }
            $this->assertEnded($h);
        } finally {
            $h->close();
        }
    }

    public function testNestedCallerTransactionIsPreserved(): void
    {
        $h = $this->seed(4);
        try {
            $db = $h->database->connection();
            $db->beginTransaction();
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'test');
            self::assertCount(4, $search->query(Query::parse(''))->items);
            $this->assertCallerScope($h);
            try {
                $search->query(Query::parse('cursor=invalid'));
            } catch (InvalidQuery) {
                $this->assertCallerScope($h);
            }
            $db->rollBack();
            $this->assertEnded($h);
        } finally {
            $h->close();
        }
    }

    private function assertCallerScope(SyncHarness $h): void
    {
        self::assertSame(1, $h->database->connection()->getTransactionNestingLevel());
    }

    private function assertEnded(SyncHarness $h): void
    {
        $connection = $h->database->connection();
        self::assertFalse($connection->isTransactionActive());
        self::assertSame(0, $connection->getTransactionNestingLevel());
        $pdo = $connection->getNativeConnection();
        self::assertInstanceOf(PDO::class, $pdo);
        self::assertFalse($pdo->inTransaction());
    }

    private function seed(int $count): SyncHarness
    {
        $h = new SyncHarness();
        $items = [];
        for ($i = 1; $i <= $count; ++$i) {
            $p = $h->publication('39c3-infrastructure');
            $p->id .= '-' . $i;
            $p->record->contentTypes = [$i > 2 ? 'urn:type:match' : 'urn:type:other'];
            $items[] = $h->updated($p, $i);
        }
        foreach (array_chunk($items, 100) as $page => $chunk) {
            $h->page(0 === $page ? SyncHarness::FEED : SyncHarness::FEED . '?afterChangeNumber=' . $page * 100, $chunk);
        }
        $h->page(SyncHarness::FEED . '?afterChangeNumber=' . $count, []);
        $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $h->sync()->run($id)->outcome->value);
        return $h;
    }
}
