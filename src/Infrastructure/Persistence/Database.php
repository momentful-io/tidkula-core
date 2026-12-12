<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use Doctrine\DBAL\Connection;
use Doctrine\DBAL\DriverManager;
use InvalidArgumentException;
use LogicException;
use PDO;
use RuntimeException;
use Throwable;
use Tidkula\Core\Api\Exception\IndexUnavailable;

/** @internal Core owns this SQLite connection; constructing the service does no I/O. */
final class Database
{
    private const PERMISSION_ERROR = 'Cannot access the SQLite WAL index. The web and sync users need'
        . ' write access to its directory, database and -wal/-shm files; use the same OS user'
        . ' or a shared writable group.';
    private ?Connection $connection = null;
    private bool $writing = false;

    public function __construct(
        private readonly string $path,
        private readonly string $prefix = 'tidkula_',
        private readonly int $busyTimeoutMs = 5000,
    ) {
        if ('' === $path || (':memory:' !== $path && !str_starts_with($path, '/'))) {
            throw new InvalidArgumentException('database_path must be an absolute local path or :memory:.');
        }
        if ('' !== $prefix && !preg_match('/\A[a-z_][a-z0-9_]*\z/D', $prefix)) {
            throw new InvalidArgumentException('table_prefix must be empty or a lowercase SQL identifier prefix.');
        }
        if ($busyTimeoutMs < 1) {
            throw new InvalidArgumentException('busy_timeout_ms must be positive.');
        }
    }

    /** Only explicit setup may pass $create=true. Ordinary reads never create a file. */
    public function connection(bool $create = false): Connection
    {
        $this->checkPermissions();
        if (null !== $this->connection && $this->connection->isConnected()) {
            return $this->connection;
        }

        if (':memory:' !== $this->path) {
            if (!$create && !is_file($this->path)) {
                throw new RuntimeException('The index is not set up. Run tidkula:setup first.');
            }
            $directory = dirname($this->path);
            if ($create && !is_dir($directory) && !@mkdir($directory, 0700, true) && !is_dir($directory)) {
                throw new RuntimeException('Cannot create the index directory.');
            }
        }

        $connection = DriverManager::getConnection(':memory:' === $this->path
            ? ['driver' => 'pdo_sqlite', 'memory' => true]
            : ['driver' => 'pdo_sqlite', 'path' => $this->path]);
        $connection->executeStatement('PRAGMA foreign_keys = ON');
        $connection->executeStatement('PRAGMA busy_timeout = ' . $this->busyTimeoutMs);
        $this->connection = $connection;

        return $connection;
    }

    public function registerFunction(string $name, callable $callback, int $arguments): void
    {
        $native = $this->connection()->getNativeConnection();
        if (!$native instanceof PDO) {
            throw new RuntimeException('SQLite functions require the configured PDO connection.');
        }
        if (method_exists($native, 'createFunction')) {
            $native->createFunction($name, $callback, $arguments);
        } else {
            $native->sqliteCreateFunction($name, $callback, $arguments);
        }
    }

    private function checkPermissions(): void
    {
        if (':memory:' === $this->path) {
            return;
        }
        $directory = dirname($this->path);
        while (!file_exists($directory) && dirname($directory) !== $directory) {
            $directory = dirname($directory);
        }
        if (!is_dir($directory) || !is_readable($directory) || !is_writable($directory)
            || ('/' === DIRECTORY_SEPARATOR && !is_executable($directory))) {
            throw new IndexUnavailable(self::PERMISSION_ERROR);
        }
        foreach ([dirname($this->path), $this->path, $this->path . '-wal', $this->path . '-shm'] as $path) {
            if (file_exists($path) && !is_writable($path)) {
                throw new IndexUnavailable(self::PERMISSION_ERROR);
            }
        }
    }

    public function table(string $name): string
    {
        if (!in_array(
            $name,
            ['source', 'publication', 'source_item', 'relation', 'feed_state', 'search_membership', 'publication_fts'],
            true,
        )) {
            throw new InvalidArgumentException('Unknown Core table.');
        }

        return $this->prefix . $name;
    }

    /**
     * Call inside the owning write transaction with the row just read under its lock.
     * @param array<string, mixed> $stored
     * @param array<string, mixed> $values
     */
    public function updateChanged(string $table, array $stored, array $values): void
    {
        $changed = array_filter($values, static fn(mixed $value, string $key): bool
            => !array_key_exists($key, $stored) || $stored[$key] !== $value, ARRAY_FILTER_USE_BOTH);
        if ([] !== $changed) {
            $this->connection()->update($this->table($table), $changed, ['id' => $stored['id']]);
        }
    }

    /**
     * Serialize the complete write, including counter assignment. Core owns the
     * native transaction; callbacks must not start a DBAL transaction inside it.
     *
     * @template T
     * @param callable(Connection): T $work
     * @return T
     */
    public function immediate(callable $work, bool $create = false): mixed
    {
        $connection = $this->connection($create);
        if ($this->writing || $connection->isTransactionActive()) {
            throw new LogicException('Core write transactions must have one owner.');
        }
        $connection->executeStatement('BEGIN IMMEDIATE');
        $this->writing = true;
        try {
            $result = $work($connection);
            $connection->executeStatement('COMMIT');

            return $result;
        } catch (Throwable $error) {
            $connection->executeStatement('ROLLBACK');
            throw $error;
        } finally {
            $this->writing = false;
        }
    }

    public function schemaSql(): string
    {
        $sql = file_get_contents(__DIR__ . '/../../../resources/schema.sqlite.sql');
        if (false === $sql) {
            throw new RuntimeException('The bundled SQLite schema is missing.');
        }

        return str_replace('tidkula_', $this->prefix, $sql);
    }

    public function exists(): bool
    {
        $this->checkPermissions();

        return null !== $this->connection || ':memory:' === $this->path || is_file($this->path);
    }
}
