<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use ErrorException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Tidkula\Core\Adapter\Command\SourceLoadCommand;
use Tidkula\Core\Adapter\Command\SyncCommand;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Api\Source\SourceDefinition;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class OldSchemaApiTest extends TestCase
{
    public function testConsoleAdmissionAndSelectedSyncKeepTheClearOperatorDiagnostic(): void
    {
        $h = new SyncHarness();
        try {
            $h->database->connection()->executeStatement('ALTER TABLE tidkula_source DROP COLUMN publisher_name');
            $api = SourceFactory::api($h);
            $load = new CommandTester(new SourceLoadCommand($api, [[
                'descriptor' => SyncHarness::DESCRIPTOR, 'publisher' => SyncHarness::PUBLISHER, 'feed_id' => null,
            ]]));
            self::assertSame(1, $load->execute([]));
            self::assertStringContainsString(DatabaseSetup::SCHEMA_ERROR, $load->getDisplay());
            $sync = new CommandTester(new SyncCommand($api));
            self::assertSame(1, $sync->execute(['source-id' => '1']));
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, json_decode($sync->getDisplay())->last_error_detail);
            self::assertSame([], $h->requests);
        } finally {
            $h->close();
        }
    }
    /** @return iterable<string, array{string, string}> */
    public static function operations(): iterable
    {
        foreach (['publisher_name', 'descriptor_checked_at', 'structure-check'] as $column) {
            foreach (['setup', 'list', 'status', 'load', 'sync', 'rebuild', 'remove', 'query',
                'describe', 'read', 'rotate', 'checkSearchIndex', 'maintain'] as $operation) {
                yield $column . ' / ' . $operation => [$column, $operation];
            }
        }
    }

    #[DataProvider('operations')]
    public function testEveryDatabaseUsingTopicOperationReportsAnOldIndexBeforeDoingWork(string $column, string $operation): void
    {
        $h = new SyncHarness();
        $feed = ExportFactory::feed($h);
        $epoch = $feed->describe()->feeds[0]->epoch;
        $sources = SourceFactory::api($h);
        $system = SourceFactory::system($h);
        $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'old-schema');
        if ('structure-check' === $column) {
            $this->restoreEarlierStructureConstraint($h);
        } else {
            $h->database->connection()->executeStatement('ALTER TABLE tidkula_source DROP COLUMN ' . $column);
        }
        $before = $h->snapshot();
        set_error_handler(static function (int $severity, string $message, string $file, int $line): never {
            throw new ErrorException($message, 0, $severity, $file, $line);
        });
        try {
            try {
                match ($operation) {
                    'setup' => $system->setup('https://index.example/date'),
                    'list' => $sources->list(),
                    'status' => $sources->status(),
                    'load' => $sources->load(new SourceDefinition(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER)),
                    'sync' => $sources->sync(999),
                    'rebuild' => $sources->rebuild(999),
                    'remove' => $sources->remove(999),
                    'query' => $search->query(SearchRequest::parse('')),
                    'describe' => $feed->describe(),
                    'read' => $feed->read(FeedRequest::parse($epoch)),
                    'rotate' => $feed->rotate(),
                    'checkSearchIndex' => $system->checkSearchIndex(),
                    'maintain' => $system->maintain(),
                    default => self::fail('Unknown test operation.'),
                };
                self::fail('An old schema was accepted.');
            } catch (CoreException $error) {
                self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
                self::assertSame('temporarily unavailable', $error->publicDetail);
                self::assertStringNotContainsString('SQLSTATE', $error->getMessage());
                self::assertSame([], $h->requests);
                self::assertSame($before, $h->snapshot());
            }
        } finally {
            restore_error_handler();
            $h->close();
        }
    }

    private function restoreEarlierStructureConstraint(SyncHarness $h): void
    {
        $connection = $h->database->connection();
        $table = $h->database->table('publication');
        $statements = $connection->fetchFirstColumn(
            "SELECT sql FROM sqlite_master WHERE tbl_name = ? AND sql IS NOT NULL ORDER BY type = 'table' DESC",
            [$table],
        );
        self::assertNotEmpty($statements);
        // Recreate the actual prior table and all its indexes/triggers, not just
        // its metadata. Every other schema object and the feed identity survive.
        $connection->executeStatement('DROP TABLE ' . $table);
        foreach ($statements as $sql) {
            $connection->executeStatement(str_replace("'entry'", "'content-item'", (string) $sql));
        }
        self::assertStringContainsString("'content-item'", (string) $connection->fetchOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$table],
        ));
    }
}
