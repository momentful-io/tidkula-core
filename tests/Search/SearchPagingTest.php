<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use Doctrine\DBAL\Exception;
use PDO;
use PDOException;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use Psr\Log\NullLogger;
use RuntimeException;
use stdClass;
use Stringable;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Tidkula\Core\Adapter\Command\SearchIndexCommand;
use Tidkula\Core\Adapter\Controller\DiscoveryController;
use Tidkula\Core\Adapter\EventListener\DiscoverySubscriber;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Search\Browse;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\SearchCursor;
use Tidkula\Core\Domain\Search\SearchPosition;
use Tidkula\Core\Infrastructure\Persistence\BrowseRepository;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SearchPagingTest extends TestCase
{
    public function testMembershipAndFtsFollowRevisionWithdrawalAndPhysicalDeletion(): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->publication('39c3-infrastructure');
            $p->record->name = 'First needle';
            $p->record->contentLanguages = ['und-latn', 'de', 'de-at'];
            $this->ingest($h, [$p]);
            $db = $h->database->connection();
            $row = $h->row('39c3-infrastructure');
            self::assertSame(strlen($row['publication_json']), $row['publication_bytes']);
            self::assertSame(['de', 'de-at', 'und-latn'], $db->fetchFirstColumn(
                "SELECT value FROM tidkula_search_membership WHERE kind='language' ORDER BY value",
            ));
            self::assertSame(['de', 'und'], $db->fetchFirstColumn(
                "SELECT value FROM tidkula_search_membership WHERE kind='language-base' ORDER BY value",
            ));
            $search = $this->search($h);
            self::assertCount(0, $search->query(Query::parse('contentLanguage=fr&includeUnknownLanguage=true'))->items);
            self::assertCount(1, $search->query(Query::parse('contentLanguage=und'))->items);
            self::assertCount(1, $search->query(Query::parse('contentLanguage=de'))->items);
            $this->integrity($h);
            $p->revision = 2;
            $p->record->name = 'Replacement token';
            $p->record->contentTypes = ['urn:new:type'];
            unset($p->record->contentLanguages);
            $this->advance($h, $p, 2);
            self::assertCount(0, $search->query(Query::parse('q=needle'))->items);
            self::assertCount(1, $search->query(Query::parse('q=replacement'))->items);
            self::assertSame(['urn:new:type'], $db->fetchFirstColumn('SELECT value FROM tidkula_search_membership'));
            $this->integrity($h);
            $p->revision = 3;
            $p->status = 'withdrawn';
            unset($p->record);
            $this->advance($h, $p, 3);
            self::assertSame(0, (int) $db->fetchOne('SELECT count(*) FROM tidkula_search_membership'));
            self::assertCount(0, $search->query(Query::parse('q=replacement'))->items);
            $this->integrity($h);
            $db->executeStatement('DELETE FROM tidkula_source_item');
            $db->executeStatement('DELETE FROM tidkula_publication');
            $this->integrity($h);
        } finally {
            $h->close();
        }
    }

    public function testTriggersCoverEveryTextWriteWithAConfigurablePrefix(): void
    {
        foreach (['', 'other_'] as $prefix) {
            $database = new Database(':memory:', $prefix);
            (new DatabaseSetup($database))->install('https://index.example/date');
            $db = $database->connection();
            $p = $database->table('publication');
            $fts = $database->table('publication_fts');
            $db->insert($p, ['id' => 1, 'publisher_uri' => 'https://p.example',
                'publication_uri' => 'https://p.example/a', 'search_text' => 'needle']);
            self::assertSame(1, (int) $db->fetchOne("SELECT count(*) FROM $fts WHERE $fts MATCH 'nee'"));
            $db->executeStatement("UPDATE $p SET search_text='changed'");
            self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM $fts WHERE $fts MATCH 'nee'"));
            $db->executeStatement("UPDATE $p SET search_text=NULL");
            $db->executeStatement("INSERT INTO $fts($fts,rank) VALUES('integrity-check',1)");
            $db->executeStatement("UPDATE $p SET search_text='restored'");
            $db->executeStatement("DELETE FROM $p");
            $db->executeStatement("INSERT INTO $fts($fts,rank) VALUES('integrity-check',1)");
            self::assertSame(0, (int) $db->fetchOne("SELECT count(*) FROM $fts WHERE $fts MATCH 'res'"));
        }
    }

    public function testBudgetWarningAndHttp503HasNoRetryAfterOrPartialData(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            for ($i = 1; $i <= 101; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id .= '-' . $i;
                $items[] = $p;
            }
            $this->ingest($h, $items);
            $logger = new class extends AbstractLogger {
                /** @var list<string> */
                public array $levels = [];
                /** @param array<string, mixed> $context */
                public function log($level, string|Stringable $message, array $context = []): void
                {
                    $this->levels[] = (string) $level;
                }
            };
            $search = SearchFactory::create(
                $h->database,
                new DatabaseSetup($h->database),
                $h->clock,
                'test',
                workBudget: 100,
                logger: $logger,
            );
            $before = $h->snapshot();
            $request = Request::create('https://index.example/date/search?q=zz');
            $request->attributes->set('_tidkula_discovery', true);
            $response = (new DiscoveryController($search, ExportFactory::feed($h), new Responses(), new CanonicalJson(), $logger))->searchResponse($request);
            (new DiscoverySubscriber($logger))->response(new ResponseEvent(
                new CoreKernel('/unused-budget'),
                $request,
                HttpKernelInterface::MAIN_REQUEST,
                $response,
            ));
            self::assertSame(503, $response->getStatusCode());
            self::assertFalse($response->headers->has('Retry-After'));
            self::assertStringContainsString('narrow the query', (string) $response->getContent());
            self::assertStringNotContainsString('items', (string) $response->getContent());
            self::assertSame(['warning'], $logger->levels);
            self::assertSame($before, $h->snapshot());
            // A broad successful page no longer fails merely because the index has 101 rows.
            self::assertCount(20, $search->query(Query::parse(''))->items);
        } finally {
            $h->close();
        }
    }

    public function testKeysetHasNoUriBindsIdentityAndSecretAndSurvivesEarlierInsert(): void
    {
        $h = new SyncHarness();
        try {
            $this->ingest($h, [$h->publication('39c3'), $h->publication('40c3')]);
            $search = $this->search($h);
            $first = $search->query(Query::parse('limit=1'));
            self::assertNotNull($first->next);
            $raw = (string) parse_url($first->next, PHP_URL_QUERY);
            $token = Query::parse($raw)->parameters['cursor'];
            $value = json_decode(base64_decode(strtr(explode('.', $token)[0], '-_', '+/')), true);
            self::assertIsInt($value[3]);
            self::assertStringNotContainsString('https:', json_encode($value, JSON_THROW_ON_ERROR));
            self::assertLessThanOrEqual((new SearchCursor('test', 900))->maximumLength(), strlen($token));
            $earlier = $h->publication('39c3');
            $earlier->id .= '-earlier';
            $earlier->record->time->start = '2020-01-01';
            $earlier->record->time->end = '2020-01-02';
            $this->advance($h, $earlier, 3);
            self::assertSame($h->publication('40c3')->id, $search->query(Query::parse($raw))->items[0]->id);
            try {
                $this->search($h, 'other-secret')->query(Query::parse($raw));
                self::fail('Wrong secret accepted.');
            } catch (InvalidQuery $e) {
                self::assertSame(400, $e->status);
            }
            $h->database->connection()->executeStatement("UPDATE tidkula_feed_state SET epoch='another-index'");
            $this->expectException(InvalidQuery::class);
            try {
                $search->query(Query::parse($raw));
            } catch (InvalidQuery $e) {
                self::assertSame(410, $e->status);
                throw $e;
            }
        } finally {
            $h->close();
        }
    }

    public function testAllDaySortIsIndependentOfRequestZoneAndRunningIntervalsPrecedeSeek(): void
    {
        $h = new SyncHarness();
        try {
            $date = $h->publication('39c3-infrastructure');
            $date->id .= '-date';
            $date->record->time = (object) ['kind' => 'date', 'start' => '2026-12-28', 'end' => '2026-12-29'];
            $stamp = clone $date;
            $stamp->id .= '-stamp';
            $stamp->record = (object) get_object_vars($date->record);
            $stamp->record->time = (object) ['kind' => 'instant', 'at' => '2026-12-27T23:30:00Z'];
            $this->ingest($h, [$date, $stamp]);
            $search = $this->search($h);
            self::assertSame([$stamp->id, $date->id], array_column($search->query(Query::parse('timezone=Asia%2FTokyo'))->items, 'id'));
            self::assertSame([$date->id], array_column($search->query(Query::parse(
                'from=2026-12-27T15%3A30%3A00Z&until=2026-12-27T16%3A00%3A00Z&timezone=Asia%2FTokyo',
            ))->items, 'id'));
        } finally {
            $h->close();
        }
    }

    public function testMissingFtsAndAnOldIndexGiveExplicitSetupErrors(): void
    {
        foreach (['no such module: fts5', 'no such tokenizer: trigram'] as $failure) {
            $probe = $this->createMock(PDO::class);
            $probe->method('exec')->willThrowException(new PDOException($failure));
            try {
                DatabaseSetup::requireFts($probe);
                self::fail('Missing FTS/tokenizer was accepted.');
            } catch (RuntimeException $e) {
                self::assertStringContainsString('FTS5 with the trigram tokenizer', $e->getMessage());
                self::assertNotNull($e->getPrevious());
                self::assertSame($failure, $e->getPrevious()->getMessage());
            }
        }
        $h = new SyncHarness();
        try {
            $before = $h->snapshot();
            $h->database->connection()->executeStatement('DROP INDEX tidkula_publication_order');
            try {
                $this->search($h)->query(Query::parse(''));
                self::fail('Old search schema was accepted.');
            } catch (IndexUnavailable $e) {
                self::assertSame(DatabaseSetup::SCHEMA_ERROR, $e->getMessage());
            }
            self::assertSame($before, $h->snapshot());
        } finally {
            $h->close();
        }
    }

    public function testPlansForEveryQueryClassUseLimitedDriversAndLookups(): void
    {
        $h = new SyncHarness();
        try {
            $this->ingest($h, [$h->publication('39c3'), $h->publication('39c3-infrastructure')]);
            $search = $this->search($h);
            foreach (['', 'id=' . rawurlencode($h->publication('39c3')->id), 'publisher=' . rawurlencode(SyncHarness::PUBLISHER),
                'relationPredicate=urn%3Ap&relationTarget=urn%3At', 'type=' . rawurlencode('https://schema.org/Event'),
                'contentLanguage=de', 'q=infra', 'q=zz', 'structure=collection',
                'from=2026-12-28T00%3A00%3A00Z&until=2026-12-29T00%3A00%3A00Z',
                'dateFrom=2026-12-28&dateUntil=2026-12-29&includeUndated=true'] as $raw) {
                $search->query(Query::parse($raw));
                $statements = $search->statements();
                foreach ($statements as $statement) {
                    self::assertStringNotContainsString('OFFSET', $statement['sql']);
                    self::assertStringContainsString('LIMIT', $statement['sql']);
                    $plans = $h->database->connection()->fetchAllAssociative('EXPLAIN QUERY PLAN '
                        . $statement['sql'], $statement['parameters']);
                    $plan = implode(' ', array_column($plans, 'detail'));
                    if (str_contains($statement['sql'], 'INDEXED BY tidkula_publication_order')) {
                        self::assertStringContainsString('USING INDEX tidkula_publication_order', $plan);
                        self::assertStringContainsString('CO-ROUTINE', $plan);
                    }
                    if (str_contains($statement['sql'], 'MATCH :match')) {
                        self::assertStringContainsString('VIRTUAL TABLE INDEX', $plan);
                    }
                    if (str_contains($statement['sql'], 'SELECT publication_id AS id FROM tidkula_search_membership')) {
                        self::assertStringContainsString('PRIMARY KEY (kind=? AND value=?)', $plan);
                    }
                    if (str_starts_with($statement['sql'], 'SELECT id FROM tidkula_publication WHERE publisher_uri')) {
                        self::assertStringContainsString('publisher_uri=?', $plan);
                    }
                    if (str_starts_with($statement['sql'], 'SELECT publication_id AS id FROM tidkula_relation')) {
                        self::assertStringContainsString('tidkula_relation_target', $plan);
                    }
                    if (str_starts_with($statement['sql'], 'SELECT p.*')) {
                        self::assertStringContainsString('SEARCH p USING INTEGER PRIMARY KEY', implode(' ', array_column($plans, 'detail')));
                    }
                }
            }
        } finally {
            $h->close();
        }
    }

    public function testRebuildRepairsAStaleExternalIndexAndChecksExternalContent(): void
    {
        $h = new SyncHarness();
        try {
            $this->ingest($h, [$h->publication('39c3')]);
            $command = new CommandTester(new SearchIndexCommand(SourceFactory::system($h)));
            self::assertSame(0, $command->execute([]));
            $db = $h->database->connection();
            $db->executeStatement("INSERT INTO tidkula_publication_fts(tidkula_publication_fts) VALUES('delete-all')");
            try {
                $command->execute([]);
                self::fail('External-content corruption was not found.');
            } catch (Exception) {
                self::addToAssertionCount(1);
            }
            self::assertSame(0, $command->execute(['--rebuild' => true]));
            self::assertStringContainsString('integrity check passed', $command->getDisplay());
            self::assertCount(1, $this->search($h)->query(Query::parse('q=39c3'))->items);
        } finally {
            $h->close();
        }
    }

    public function testUnchangedMembershipsAreNotRewrittenAndRollbackRestoresFts(): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->publication('39c3-infrastructure');
            $p->record->name = 'Original needle';
            $this->ingest($h, [$p]);
            $db = $h->database->connection();
            // Fail on even an otherwise harmless rewrite of an unchanged projection.
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $operation) {
                $db->executeStatement('CREATE TRIGGER forbid_member_' . $operation . ' BEFORE ' . $operation
                    . " ON tidkula_search_membership BEGIN SELECT RAISE(ABORT,'unchanged membership rewritten'); END");
            }
            $p->revision = 2;
            $p->record->name = 'Second needle';
            $this->advance($h, $p, 2);
            $this->integrity($h);
            try {
                $h->database->immediate(function () use ($db): void {
                    $db->executeStatement("UPDATE tidkula_publication SET search_text='rolled back'");
                    throw new RuntimeException('fixture rollback');
                });
            } catch (RuntimeException $error) {
                self::assertSame('fixture rollback', $error->getMessage());
            }
            self::assertCount(1, $this->search($h)->query(Query::parse('q=second'))->items);
            self::assertCount(0, $this->search($h)->query(Query::parse('q=rolled'))->items);
            $this->integrity($h);
        } finally {
            $h->close();
        }
    }

    public function testOrderedScanAndSelectiveProbesGiveEquivalentLiteralResultsAcrossPages(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            $expected = ['all' => [], 'rare' => []];
            for ($i = 0; $i < 620; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id .= '-' . sprintf('%04d', $i);
                $p->record->name = 'Straße common text';
                $p->record->summary = $i % 71 === 0 ? 'literal [a]*% "quoted" 𝄞𝄞𝄞 needle' : 'ordinary programme';
                $p->record->contentTypes = [$i % 71 === 0 ? 'urn:type:rare' : 'urn:type:common'];
                $p->record->contentLanguages = [$i % 71 === 0 ? 'eo' : 'de-at'];
                $p->record->time = (object) ['kind' => 'instant', 'at' => '2026-12-28T12:00:00Z'];
                $items[] = $p;
                $expected['all'][] = $p->id;
                if ($i % 71 === 0) {
                    $expected['rare'][] = $p->id;
                }
            }
            $this->ingest($h, $items);
            $search = $this->search($h);
            foreach (['q=STRASSE' => 'all', 'type=urn%3Atype%3Acommon' => 'common',
                'q=needle' => 'rare', 'type=urn%3Atype%3Arare' => 'rare', 'contentLanguage=eo' => 'rare',
                'q=' . rawurlencode('[a]*%') => 'rare', 'q=' . rawurlencode('"quoted"') => 'rare',
                'q=' . rawurlencode('𝄞𝄞𝄞') => 'rare', 'contentLanguage=de' => 'common',
                'q=' . rawurlencode('literal & absent') => 'none'] as $raw => $group) {
                $found = [];
                $next = $raw . '&limit=37';
                do {
                    $page = $search->query(Query::parse($next));
                    array_push($found, ...array_column($page->items, 'id'));
                    $next = isset($page->next) ? (string) parse_url($page->next, PHP_URL_QUERY) : null;
                } while (null !== $next);
                $want = match ($group) {
                    'all' => $expected['all'],
                    'rare' => $expected['rare'],
                    'common' => array_values(array_diff($expected['all'], $expected['rare'])),
                    default => [],
                };
                self::assertSame($want, $found, $raw);
            }
        } finally {
            $h->close();
        }
    }

    public function testIncrementalAssemblyAtExactlyOneMiBAndOneByteBeyond(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            for ($i = 0; $i < 35; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id .= '-' . sprintf('%02d', $i);
                $p->record->summary = (object) array_fill_keys(['en', 'de', 'fr', 'es', 'it', 'pt', 'nl', 'da',
                    'sv', 'fi', 'pl', 'cs', 'sk', 'hu', 'ro', 'el'], str_repeat('x', 2000));
                $items[] = $p;
            }
            $this->ingest($h, $items);
            $search = $this->search($h);
            $query = Query::parse('limit=100');
            $canonical = new CanonicalJson();
            $page = json_decode((new Responses())->searchResponse($search->query($query)));
            $row = $h->database->connection()->fetchAssociative('SELECT * FROM tidkula_publication WHERE publication_uri=?', [$items[31]->id]);
            self::assertIsArray($row);
            $epoch = $h->database->connection()->fetchOne('SELECT epoch FROM tidkula_feed_state');
            $page->items = array_slice($items, 0, 32);
            $page->next = $query->url('https://index.example/date/search', (new SearchCursor('test', 7200))->encode($query, $epoch, new SearchPosition((int) $row['id'], (int) $row['sort_undated'], (int) $row['sort_start']), $h->clock->now()));
            $remove = strlen($canonical->encode($page)) - 1048576;
            self::assertGreaterThan(0, $remove);
            foreach (get_object_vars($items[0]->record->summary) as $language => $text) {
                $take = min(strlen($text) - 1, $remove);
                $items[0]->record->summary->{$language} = substr($text, $take);
                $remove -= $take;
            }
            self::assertSame(0, $remove);
            $items[0]->revision = 2;
            $this->advance($h, $items[0], 36);
            $exact = $search->query($query);
            self::assertNotNull($exact->next);
            self::assertCount(32, $exact->items);
            self::assertSame(1048576, strlen((new Responses())->searchResponse($exact)));
            $tail = $search->query(Query::parse((string) parse_url($exact->next, PHP_URL_QUERY)));
            self::assertSame(array_column(array_slice($items, 32), 'id'), array_column($tail->items, 'id'));
            $items[0]->record->summary->en .= 'x';
            $items[0]->revision = 3;
            $this->advance($h, $items[0], 37);
            $over = $search->query($query);
            self::assertNotNull($over->next);
            self::assertCount(31, $over->items);
            self::assertLessThan(1048576, strlen((new Responses())->searchResponse($over)));
            $tail = $search->query(Query::parse((string) parse_url($over->next, PHP_URL_QUERY)));
            self::assertSame(array_column(array_slice($items, 31), 'id'), array_column($tail->items, 'id'));
        } finally {
            $h->close();
        }
    }

    public function testColumnCandidatesKeepAddressCrowdsOutOfTextQueriesAndNameCrowdsOutOfLocation(): void
    {
        $h = new SyncHarness();
        try {
            $items = [];
            $expected = [];
            for ($i = 0; $i < 132; ++$i) {
                $p = $h->publication('39c3-infrastructure');
                $p->id = SyncHarness::PUBLISHER . '/publications/fts-' . sprintf('%03d', $i);
                $rare = $i >= 128 && $i < 131;
                $p->record->name = ($rare ? 'NeedlePlace ' : 'NameOnlyFlood ') . $i;
                if (131 === $i) {
                    // Every trigram is present, but not the complete literal substring.
                    $p->record->name = 'nee eed edl dle lep epl pla lac ace';
                }
                unset($p->record->summary);
                $p->record->location = (object) ['name' => 'Hall', 'address' => (object) [
                    'addressLocality' => $rare ? 'NameOnlyFlood' : 'NeedlePlace']];
                if ($rare) {
                    $expected[] = $p->id;
                }
                $items[] = $p;
            }
            $this->ingest($h, $items);
            $setup = new DatabaseSetup($h->database);
            $search = SearchFactory::create($h->database, $setup, $h->clock, 'test', workBudget: 100, probeRows: 32);
            self::assertSame($expected, array_column($search->query(Query::parse('q=needleplace'))->items, 'id'));
            $browse = new Browse(new BrowseRepository($h->database, probeRows: 32), new SearchRepository($h->database, $setup, workBudget: 100, probeRows: 32), $h->clock, new NullLogger());
            $page = $browse->page(new BrowseRequest(window: new PageWindow(1, 10, 1), order: BrowseOrder::Date, q: 'needleplace'));
            self::assertSame(3, $page->count);
            self::assertSame($expected, array_column($page->items, 'id'));
            $page = $browse->page(new BrowseRequest(window: new PageWindow(1, 10, 1), location: 'nameonlyflood'));
            self::assertSame(3, $page->count);
            self::assertSame($expected, array_column($page->items, 'id'));
        } finally {
            $h->close();
        }
    }

    private function search(SyncHarness $h, string $secret = 'test'): Search
    {
        return SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, $secret, cursorLifetimeSeconds: 7200);
    }

    /** @param list<stdClass> $publications */
    private function ingest(SyncHarness $h, array $publications): void
    {
        $items = array_map(fn($p, $i) => $h->updated($p, $i + 1), $publications, array_keys($publications));
        foreach (array_chunk($items, 20) as $page => $chunk) {
            $h->page(0 === $page ? SyncHarness::FEED : SyncHarness::FEED . '?afterChangeNumber=' . ($page * 20), $chunk);
        }
        $h->page(SyncHarness::FEED . '?afterChangeNumber=' . count($items), []);
        $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $h->sync()->run($id)->outcome->value);
    }

    private function advance(SyncHarness $h, stdClass $p, int $modified): void
    {
        $source = $h->sources->all()[0];
        $h->clock->modify('+1 hour');
        self::assertNotNull($source->activeNextUri);
        $h->page($source->activeNextUri, [$h->updated($p, $modified)]);
        $h->page(SyncHarness::FEED . '?afterChangeNumber=' . $modified, []);
        self::assertSame('ok', $h->sync()->run($source->id)->outcome->value);
    }

    private function integrity(SyncHarness $h): void
    {
        $h->database->connection()->executeStatement("INSERT INTO tidkula_publication_fts(tidkula_publication_fts,rank) VALUES('integrity-check',1)");
        self::addToAssertionCount(1);
    }
}
