<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use Doctrine\DBAL\Exception;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\Process\Process;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;

final class DatabaseSetupTest extends TestCase
{
    private string $directory;
    private Database $database;

    protected function setUp(): void
    {
        $this->directory = sys_get_temp_dir() . '/tidkula-db-' . bin2hex(random_bytes(8));
        $this->database = new Database($this->directory . '/index.sqlite');
    }

    protected function tearDown(): void
    {
        if ($this->database->exists()) {
            $this->database->connection()->close();
        }
        (new Filesystem())->remove($this->directory);
    }

    public function testSetupIsIdempotentAndOpeningAnotherConnectionDoesNotResetTheFeed(): void
    {
        $setup = new DatabaseSetup($this->database);
        self::assertTrue($setup->install('https://index.example/date'));
        $connection = $this->database->connection();
        $connection->executeStatement('UPDATE tidkula_feed_state SET last_change = 42');
        $before = $connection->fetchAssociative('SELECT * FROM tidkula_feed_state');
        self::assertIsArray($before);
        self::assertMatchesRegularExpression('/^[a-f0-9]{8}-[a-f0-9]{4}-4[a-f0-9]{3}-[89ab][a-f0-9]{3}-[a-f0-9]{12}$/', $before['epoch']);
        self::assertSame('https://index.example/date/feeds/' . $before['epoch'], $before['feed_url']);

        $other = new Database($this->directory . '/index.sqlite', busyTimeoutMs: 25);
        self::assertSame(1, (int) $other->connection()->fetchOne('PRAGMA foreign_keys'));
        self::assertSame(25, (int) $other->connection()->fetchOne('PRAGMA busy_timeout'));
        self::assertFalse((new DatabaseSetup($other))->install('https://index.example/date/'));
        self::assertSame($before, $other->connection()->fetchAssociative('SELECT * FROM tidkula_feed_state'));
        $other->connection()->close();
    }

    public function testAnIndexWithoutFtsColumnMembershipRequiresRecreationWithoutResettingIt(): void
    {
        $setup = new DatabaseSetup($this->database);
        $setup->install('https://index.example/date');
        $db = $this->database->connection();
        $before = $db->fetchAssociative('SELECT * FROM tidkula_feed_state');
        $db->executeStatement('DROP TABLE tidkula_publication_fts');
        $db->executeStatement("CREATE VIRTUAL TABLE tidkula_publication_fts USING fts5(search_text,location_text,content='tidkula_publication',content_rowid='id',tokenize='trigram case_sensitive 1',detail=none,columnsize=0)");
        self::assertFalse($setup->isInstalled());
        try {
            $setup->requireInstalled();
            self::fail('An index without column membership must require recreation.');
        } catch (IndexUnavailable $error) {
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
        }
        try {
            $setup->install('https://index.example/date');
            self::fail('Setup must not migrate the old FTS table.');
        } catch (RuntimeException $error) {
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
        }
        self::assertSame($before, $db->fetchAssociative('SELECT * FROM tidkula_feed_state'));
    }

    public function testAnOrdinaryConnectionCannotCreateAnIndex(): void
    {
        try {
            $this->database->connection();
            self::fail('Opening a missing index must fail.');
        } catch (RuntimeException $error) {
            self::assertStringContainsString('tidkula:setup', $error->getMessage());
        }
        self::assertDirectoryDoesNotExist($this->directory);
    }

    public function testRepeatedSetupEnablesWalWithoutChangingDurabilityOrFeedState(): void
    {
        $setup = new DatabaseSetup($this->database);
        $setup->install('https://index.example/date');
        $db = $this->database->connection();
        $before = $db->fetchAssociative('SELECT * FROM tidkula_feed_state');
        $synchronous = $db->fetchOne('PRAGMA synchronous');
        self::assertSame('delete', $db->fetchOne('PRAGMA journal_mode = DELETE'));
        self::assertFalse($setup->install('https://index.example/date'));
        self::assertSame('wal', $db->fetchOne('PRAGMA journal_mode'));
        self::assertSame($synchronous, $db->fetchOne('PRAGMA synchronous'));
        self::assertSame($before, $db->fetchAssociative('SELECT * FROM tidkula_feed_state'));
    }

    public function testSetupRejectsTheOldDiagnosticSchemaWithoutMigratingOrResettingIt(): void
    {
        $setup = new DatabaseSetup($this->database);
        $setup->install('https://index.example/date');
        $db = $this->database->connection();
        $before = $db->fetchAssociative('SELECT * FROM tidkula_feed_state');
        $db->executeStatement('ALTER TABLE tidkula_source DROP COLUMN last_error_detail');
        self::assertFalse($setup->isInstalled());
        try {
            $setup->install('https://index.example/date');
            self::fail('An old schema must require explicit recreation.');
        } catch (RuntimeException $error) {
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
        }
        self::assertSame($before, $db->fetchAssociative('SELECT * FROM tidkula_feed_state'));
    }

    public function testIndependentReaderSeesCommittedStateWhileWriterSpillsItsPageCache(): void
    {
        (new DatabaseSetup($this->database))->install('https://index.example/date');
        $db = $this->database->connection();
        $db->executeStatement('PRAGMA cache_size = 16');
        $this->database->immediate(function () use ($db): void {
            for ($i = 0; $i < 1000; ++$i) {
                $db->insert('tidkula_publication', ['publisher_uri' => 'https://publisher.example',
                    'publication_uri' => 'https://publisher.example/' . $i, 'search_text' => str_repeat('x', 2000)]);
            }
        });
        $this->database->immediate(function () use ($db): void {
            $db->executeStatement("UPDATE tidkula_publication SET hidden_reason = 'no-source'");
            $reader = new Process([PHP_BINARY, dirname(__DIR__) . '/Support/wal_reader.php', $this->directory . '/index.sqlite']);
            $reader->setTimeout(2)->mustRun();
            $result = json_decode($reader->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame(1000, $result['count']);
            self::assertLessThan(0.5, $result['seconds']);
        });
        self::assertSame(0, $db->fetchOne('SELECT COUNT(*) FROM tidkula_publication WHERE hidden_reason IS NULL'));
    }

    public function testIndexMissingLocationProjectionRequiresExplicitRecreationWithoutResettingFeed(): void
    {
        $setup = new DatabaseSetup($this->database);
        $setup->install('https://index.example/date');
        $db = $this->database->connection();
        $before = $db->fetchAssociative('SELECT * FROM tidkula_feed_state');
        $db->executeStatement('ALTER TABLE tidkula_publication RENAME COLUMN location_country_code TO old_country');
        self::assertFalse($setup->isInstalled());
        try {
            $setup->install('https://index.example/date');
            self::fail('An old index must require explicit recreation.');
        } catch (RuntimeException $error) {
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
        }
        self::assertSame($before, $db->fetchAssociative('SELECT * FROM tidkula_feed_state'));
    }

    public function testReopeningThroughCoreReappliesConnectionPragmas(): void
    {
        (new DatabaseSetup($this->database))->install('https://index.example/date');
        $this->database->connection()->close();
        self::assertSame(1, (int) $this->database->connection()->fetchOne('PRAGMA foreign_keys'));
        self::assertSame(5000, (int) $this->database->connection()->fetchOne('PRAGMA busy_timeout'));
    }

    public function testCustomPrefixIncludesIndexesAndForeignKeysAndLeavesUnrelatedTablesAlone(): void
    {
        $this->database = new Database($this->directory . '/index.sqlite', 'custom_');
        $connection = $this->database->connection(create: true);
        $connection->executeStatement('CREATE TABLE unrelated (id INTEGER PRIMARY KEY)');
        (new DatabaseSetup($this->database))->install('https://index.example/date');
        $tables = $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table' ORDER BY name");
        self::assertSame(['custom_feed_state', 'custom_publication', 'custom_publication_fts', 'custom_publication_fts_config',
            'custom_publication_fts_data', 'custom_publication_fts_idx', 'custom_relation', 'custom_search_membership',
            'custom_source', 'custom_source_item', 'unrelated'], $tables);
        $connection->insert('custom_publication', ['id' => 1, 'publisher_uri' => 'https://publisher.example', 'publication_uri' => 'https://publisher.example/1']);
        $connection->insert('custom_relation', ['publication_id' => 1, 'predicate' => 'https://schema.org/isPartOf', 'target' => 'https://external.example/missing']);
        self::assertSame([], $connection->fetchAllAssociative('PRAGMA foreign_key_check'));
        $this->expectException(Exception::class);
        $connection->insert('custom_relation', ['publication_id' => 999, 'predicate' => 'https://schema.org/isPartOf', 'target' => 'https://external.example/missing']);
    }

    public function testAFailedSetupRollsBackAllDdlAndCanBeRetried(): void
    {
        $connection = $this->database->connection(create: true);
        $connection->executeStatement('CREATE TABLE unrelated (id INTEGER PRIMARY KEY)');
        $connection->executeStatement('CREATE INDEX tidkula_publication_time ON unrelated (id)');
        try {
            (new DatabaseSetup($this->database))->install('https://index.example/date');
            self::fail('The conflicting index must abort setup.');
        } catch (Exception) {
            self::assertSame(['unrelated'], $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'"));
        }
        $connection->executeStatement('DROP INDEX tidkula_publication_time');
        self::assertTrue((new DatabaseSetup($this->database))->install('https://index.example/date'));
    }

    public function testPartialSchemasAreRejectedWithoutRepairingOrResettingThem(): void
    {
        $connection = $this->database->connection(create: true);
        $connection->executeStatement('CREATE TABLE tidkula_source (id INTEGER PRIMARY KEY)');
        try {
            (new DatabaseSetup($this->database))->install('https://index.example/date');
            self::fail('A partial schema requires operator repair.');
        } catch (RuntimeException $error) {
            self::assertSame(DatabaseSetup::SCHEMA_ERROR, $error->getMessage());
        }
        self::assertSame(['tidkula_source'], $connection->fetchFirstColumn("SELECT name FROM sqlite_master WHERE type = 'table'"));
    }

    public function testSetupCannotRebindAnExistingFeedToAnotherBase(): void
    {
        $setup = new DatabaseSetup($this->database);
        $setup->install('https://index.example/date');
        $before = $this->database->connection()->fetchAssociative('SELECT * FROM tidkula_feed_state');
        try {
            $setup->install('https://other.example/date');
            self::fail('Setup must preserve the existing identity.');
        } catch (RuntimeException) {
            self::assertSame($before, $this->database->connection()->fetchAssociative('SELECT * FROM tidkula_feed_state'));
        }
    }

    public function testASecondWriterTimesOutWithoutResettingTheFeed(): void
    {
        (new DatabaseSetup($this->database))->install('https://index.example/date');
        $connection = $this->database->connection();
        $connection->executeStatement('BEGIN IMMEDIATE');
        $other = new Database($this->directory . '/index.sqlite', busyTimeoutMs: 25);
        $started = microtime(true);
        try {
            (new DatabaseSetup($other))->install('https://index.example/date');
            self::fail('A competing writer must respect the busy timeout.');
        } catch (Exception) {
            self::assertLessThan(1.0, microtime(true) - $started);
        } finally {
            $connection->executeStatement('ROLLBACK');
            $other->connection()->close();
        }
        self::assertSame(0, (int) $connection->fetchOne('SELECT last_change FROM tidkula_feed_state'));
    }

    #[DataProvider('invalidBases')]
    public function testInvalidBaseUrisDoNotCreateAFile(string $uri): void
    {
        try {
            (new DatabaseSetup($this->database))->install($uri);
            self::fail('Invalid base URI accepted.');
        } catch (InvalidArgumentException) {
            self::assertFalse($this->database->exists());
        }
    }

    /** @return iterable<array{string}> */
    public static function invalidBases(): iterable
    {
        foreach (['http://index.example/date', 'https://INDEX.example/date', 'https://user:pass@index.example/date', 'https://index.example:443/date', 'https://index.example/date?x=1', 'https://index.example/date#x', "https://index.example/\n"] as $uri) {
            yield [$uri];
        }
        foreach (['https://index.example/a/../date', 'https://index.example/./date', 'https://index.example/date/.', 'https://index.example/date/..',
            'https://index.example/a//date', 'https://index.example//date', 'https://index.example.', 'https://index.example./date',
            'https://index.example/%7euser', 'https://index.example/%7Euser', 'https://index.example/%41', 'https://index.example/%2e',
            'https://index.example/%2Fuser%3a', 'https://index.example/%GG', 'https://index.example/%'] as $uri) {
            yield [$uri];
        }
    }

    public function testUnsafeConfigurationIsRejectedBeforeIo(): void
    {
        foreach ([['relative.sqlite', 'tidkula_', 10], [$this->directory . '/index.sqlite', 'x;DROP TABLE x;', 10], [$this->directory . '/index.sqlite', 'tidkula_', 0]] as [$path, $prefix, $timeout]) {
            try {
                new Database($path, $prefix, $timeout);
                self::fail('Invalid database configuration accepted.');
            } catch (InvalidArgumentException) {
                self::assertDirectoryDoesNotExist($this->directory);
            }
        }
    }

    public function testCanonicalEscapesAndTrailingSlashNormalizationAreAccepted(): void
    {
        $setup = new DatabaseSetup($this->database);
        self::assertTrue($setup->install('https://index.example:8443/date%2Fselection/'));
        self::assertFalse($setup->install('https://index.example:8443/date%2Fselection'));
    }
}
