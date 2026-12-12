<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use InvalidArgumentException;
use PDO;
use PDOException;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Source\Diagnostics;

/** @internal */
final class DatabaseSetup
{
    public const SCHEMA_ERROR = 'There is no usable database. Create one with tidkula:setup.'
        . ' If there is one from another version of Tidkula, delete it first.';

    public function requireInstalled(): void
    {
        if (!$this->isInstalled()) {
            throw new IndexUnavailable(self::SCHEMA_ERROR, diagnostics: new Diagnostics(self::SCHEMA_ERROR));
        }
    }

    public function __construct(private readonly Database $database) {}

    public function isInstalled(): bool
    {
        if (!$this->database->exists()) {
            return false;
        }

        $columns = $this->database->connection()->fetchFirstColumn(
            'SELECT name FROM pragma_table_info(?)',
            [$this->database->table('source')],
        );
        $publicationColumns = $this->database->connection()->fetchFirstColumn(
            'SELECT name FROM pragma_table_info(?)',
            [$this->database->table('publication')],
        );
        $publicationSql = $this->database->connection()->fetchOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$this->database->table('publication')],
        );
        $ftsSql = $this->database->connection()->fetchOne(
            "SELECT sql FROM sqlite_master WHERE type = 'table' AND name = ?",
            [$this->database->table('publication_fts')],
        );

        // The generated structure constraint is part of the installed schema.
        return 1 === preg_match(
            "/\bstructure\s+TEXT\s+CHECK\s*\(\s*structure\s+IN\s*\(\s*'collection'\s*,\s*'entry'\s*\)\s*\)/",
            (string) $publicationSql,
        ) && [] === array_diff(
            ['publisher_url', 'publisher_name', 'descriptor_checked_at', 'last_error_detail', 'last_error_debug', 'policy_due_at',
                'visibility_after_generation', 'visibility_after_id'],
            $columns,
        )
            && [] === array_diff(['location_country_code', 'location_region', 'location_postal_code',
                'location_locality', 'location_latitude', 'location_longitude', 'publication_bytes',
                'sort_undated', 'sort_start', 'sort_name', 'location_text'], $publicationColumns)
            && ['search_text', 'location_text'] === $this->database->connection()->fetchFirstColumn(
                'SELECT name FROM pragma_table_info(?)',
                [$this->database->table('publication_fts')],
            )
            && 1 === preg_match('/\bdetail\s*=\s*column\b/i', (string) $ftsSql)
            && 7 === $this->tableCount()
            && 4 === (int) $this->database->connection()->fetchOne(
                "SELECT COUNT(*) FROM sqlite_master WHERE name IN (?, ?, ?, ?)",
                [$this->database->table("publication") . "_name",
                    $this->database->table("publication") . "_structure_name",
                    $this->database->table("publication") . "_browse_date",
                    $this->database->table("publication") . "_browse_past"],
            )
            && 10 === (int) $this->database->connection()->fetchOne(
                "SELECT COUNT(*) FROM sqlite_master WHERE name IN (?, ?, ?, ?, ?, ?, ?, ?, ?, ?)",
                [$this->database->table('publication') . '_order',
                    $this->database->table('publication') . '_publisher_order',
                    $this->database->table('publication_fts') . '_insert',
                    $this->database->table('publication_fts') . '_update',
                    $this->database->table('publication_fts') . '_delete',
                    $this->database->table('source') . '_policy_due',
                    $this->database->table('source') . '_visibility_pending',
                    $this->database->table('publication') . '_export_expiry',
                    $this->database->table('publication') . '_expiry_restore',
                    $this->database->table('publication') . '_payload_expiry'],
            )
            && 1 === (int) $this->database->connection()->fetchOne(
                'SELECT COUNT(*) FROM ' . $this->database->table('feed_state') . ' WHERE id = 1',
            );
    }

    /** @internal Returns true on a fresh setup. Existing feed identity/progress is never reset. */
    public function install(string $publicBaseUri): bool
    {
        $baseUri = $this->validateBaseUri($publicBaseUri);
        self::requireFts(new PDO('sqlite::memory:'));
        // Journal mode persists in a file and cannot be changed inside a transaction.
        // SQLite's in-memory test databases necessarily retain their memory journal.
        $mode = $this->database->connection(create: true)->fetchOne('PRAGMA journal_mode = WAL');
        if (!in_array($mode, ['wal', 'memory'], true)) {
            throw new RuntimeException('Core requires SQLite WAL on a writable local filesystem.');
        }
        return $this->database->immediate(function (Connection $connection) use ($baseUri): bool {
            $count = $this->tableCount();
            if (0 !== $count) {
                if (!$this->isInstalled()) {
                    throw new RuntimeException(
                        self::SCHEMA_ERROR,
                    );
                }
                $feed = $connection->fetchAssociative('SELECT feed_id, feed_url, epoch FROM '
                    . $this->database->table('feed_state') . ' WHERE id = 1');
                if (false === $feed || $feed['feed_url'] !== $baseUri . '/feeds/' . $feed['epoch']
                    || $feed['feed_id'] !== $feed['feed_url']) {
                    throw new RuntimeException(
                        'The existing feed belongs to another public base URI; setup cannot replace its identity.',
                    );
                }
                return false;
            }

            // PDO SQLite executes the complete local DDL, including its constraints/indexes.
            $connection->executeStatement($this->database->schemaSql());
            $epoch = Uuid::v4()->toRfc4122();
            $feedUri = $baseUri . '/feeds/' . $epoch;
            $connection->insert($this->database->table('feed_state'), [
                'id' => 1, 'feed_id' => $feedUri, 'feed_url' => $feedUri,
                'epoch' => $epoch, 'last_change' => 0, 'min_cursor' => 0,
            ]);
            return true;
        }, create: true);
    }

    public function rotateFeed(): void
    {
        $this->requireInstalled();
        $this->database->immediate(function (Connection $connection): void {
            $table = $this->database->table('feed_state');
            $feed = $connection->fetchAssociative('SELECT feed_url,epoch FROM ' . $table . ' WHERE id=1');
            if (false === $feed) {
                throw new RuntimeException('Missing local feed state.');
            }
            $epoch = Uuid::v4()->toRfc4122();
            $url = substr($feed['feed_url'], 0, -strlen($feed['epoch'])) . $epoch;
            $connection->update(
                $table,
                ['feed_id' => $url,'feed_url' => $url,'epoch' => $epoch,'min_cursor' => 0],
                ['id' => 1],
            );
        });
    }

    public function checkSearchIndex(bool $rebuild): void
    {
        $this->requireInstalled();
        $fts = $this->database->table('publication_fts');
        $this->database->immediate(static function (Connection $connection) use ($fts, $rebuild): void {
            if ($rebuild) {
                $connection->executeStatement("INSERT INTO $fts($fts) VALUES ('rebuild')");
            }
            $connection->executeStatement("INSERT INTO $fts($fts,rank) VALUES ('integrity-check',1)");
        });
    }

    /** Probe built-ins before touching persistent storage; injectable PDO permits failure-path checks. */
    public static function requireFts(PDO $probe): void
    {
        try {
            $probe->exec("CREATE VIRTUAL TABLE feature_fts USING fts5(search_text, location_text, tokenize='trigram case_sensitive 1',"
                . " detail=column, columnsize=0)");
            $probe->exec("INSERT INTO feature_fts VALUES ('folded needle',''),('','folded needle')");
            $result = $probe->query("SELECT count(*) FROM feature_fts WHERE feature_fts MATCH 'search_text : nee'");
            if (false === $result || 1 !== (int) $result->fetchColumn()) {
                throw new RuntimeException('FTS5 trigram lookup failed.');
            }
            $result = $probe->query("SELECT count(*) FROM feature_fts WHERE feature_fts MATCH 'location_text : nee'");
            if (false === $result || 1 !== (int) $result->fetchColumn()) {
                throw new RuntimeException('FTS5 location lookup failed.');
            }
            $json = $probe->query("SELECT json_quote(json_extract('{\"name\":\"probe\"}', '$.name'))");
            if (false === $json || '"probe"' !== $json->fetchColumn()) {
                throw new RuntimeException('JSON metadata projection failed.');
            }
        } catch (PDOException|RuntimeException $error) {
            throw new RuntimeException(
                'Search requires SQLite FTS5 with the trigram tokenizer (case_sensitive 1),'
                . ' detail=column, columnsize=0 and JSON functions. Install a supported PDO SQLite build; setup stopped.',
                previous: $error,
            );
        }
    }

    private function tableCount(): int
    {
        $names = array_map(
            $this->database->table(...),
            ['source', 'publication', 'source_item', 'relation', 'feed_state', 'search_membership', 'publication_fts'],
        );

        return (int) $this->database->connection()->fetchOne(
            "SELECT COUNT(*) FROM sqlite_master WHERE type = 'table' AND name IN (?, ?, ?, ?, ?, ?, ?)",
            $names,
        );
    }

    private function validateBaseUri(string $uri): string
    {
        $parts = parse_url($uri);
        if (false === $parts || strlen($uri) > 1970 || !filter_var($uri, FILTER_VALIDATE_URL)
            || 'https' !== ($parts['scheme'] ?? null) || !isset($parts['host'])
            || strtolower($parts['host']) !== $parts['host'] || isset($parts['user']) || isset($parts['pass'])
            || isset($parts['query']) || isset($parts['fragment']) || 443 === ($parts['port'] ?? null)
            || preg_match('/[\x00-\x20\x7f-\xff\\\\]/', $uri)) {
            throw new InvalidArgumentException(
                'The public base URI must be canonical HTTPS without credentials, query, fragment or default port.',
            );
        }

        $path = rtrim($parts['path'] ?? '', '/');
        if (str_ends_with($parts['host'], '.') || preg_match('~(?:^|/)\.{1,2}(?:/|$)|//~', $path)
            || preg_match('/%(?![0-9A-F]{2})/', $uri)) {
            throw new InvalidArgumentException(
                'The public base URI must have a normalized host, path and percent-encoding.',
            );
        }
        preg_match_all('/%([0-9A-F]{2})/', $uri, $escapes);
        foreach ($escapes[1] as $escape) {
            if (preg_match('/[A-Za-z0-9._~-]/', rawurldecode('%' . $escape))) {
                throw new InvalidArgumentException(
                    'Unreserved characters must not be percent-encoded in the public base URI.',
                );
            }
        }

        return rtrim($uri, '/');
    }
}
