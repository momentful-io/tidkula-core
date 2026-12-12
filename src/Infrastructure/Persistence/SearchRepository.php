<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\Exception;
use Doctrine\DBAL\Result;
use Generator;
use InvalidArgumentException;
use RuntimeException;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Api\Wire;
use Tidkula\Core\Domain\Export\FeedIdentity;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\SearchMatch;
use Tidkula\Core\Domain\Search\SearchPosition;
use Tidkula\Core\Domain\Search\Temporal;
use Tidkula\Core\Domain\Search\TimeRange;

/** @internal Ordered bounded SQL streams. The repository owns the one read snapshot. */
final class SearchRepository
{
    private readonly ReadSelection $selection;
    private int $examined = 0;
    /** @var list<array{sql: string, parameters: array<string, mixed>}> */
    private array $statements = [];

    public function __construct(
        private readonly Database $database,
        private readonly DatabaseSetup $setup,
        private readonly int $workBudget = 1000000,
        private readonly int $probeRows = 4096,
        ?ReadSelection $selection = null,
    ) {
        $this->selection = $selection ?? new ReadSelection($database);
        if ($workBudget < 100 || PHP_INT_MAX === $workBudget) {
            throw new InvalidArgumentException('Search needs a work budget >=100.');
        }
        if ($probeRows < 1 || PHP_INT_MAX === $probeRows) {
            throw new InvalidArgumentException('search.probe_rows must be positive and below PHP_INT_MAX.');
        }
    }

    /** @template T
     * @param callable(): T $read
     * @return T */
    public function snapshot(callable $read): mixed
    {
        try {
            $connection = $this->database->connection();
        } catch (IndexUnavailable $error) {
            throw $error;
        } catch (Exception|RuntimeException $error) {
            throw new IndexUnavailable(
                'Cannot open the local index; check permissions and explicit setup.',
                previous: $error,
            );
        }
        $level = $connection->getTransactionNestingLevel();
        try {
            $connection->beginTransaction();
            return $read();
        } finally {
            if ($connection->getTransactionNestingLevel() > $level) {
                $connection->rollBack();
            }
        }
    }

    public function begin(Temporal $temporal): void
    {
        $this->examined = 0;
        $this->statements = [];
        $this->selection->reset();
        $this->functions($temporal);
    }

    public function anchor(int $id): ?string
    {
        $uri = $this->database->connection()->fetchOne('SELECT publication_uri FROM '
            . $this->database->table('publication') . ' WHERE id = ?', [$id]);
        return false === $uri ? null : $uri;
    }

    public function examined(): int
    {
        return $this->examined;
    }

    public function exhausted(): bool
    {
        return $this->examined > $this->workBudget;
    }

    /**
     * @return Generator<int, SearchMatch>
 */
    public function matchingRows(Query $query, ?SearchPosition $key, DateTimeImmutable $now): Generator
    {
        $filters = $query->parameters;
        $need = (int) $filters['limit'] + 1;
        [$where, $parameters] = $this->conditions($query, $now);
        $seek = $this->seek($key, $parameters);
        $index = isset($filters['publisher']) ? '_publisher_order' : '_order';
        $range = isset($filters['publisher']) ? ' AND p.publisher_uri = :publisher' : '';
        $probe = $this->selection->candidates($query->parameters, $this->probeRows);
        if (null !== $probe) {
            if (0 !== $probe['count']) {
                yield from $this->smallPage($probe, $where . $seek, $parameters, $need);
            }
            return;
        }
        if (isset($filters['from']) || isset($filters['dateFrom'])) {
            $zone = new DateTimeZone($filters['timezone']);
            $from = isset($filters['from']) ? Wire::timestamp($filters['from']) : Temporal::boundary(
                $filters['dateFrom'],
                $zone,
            );
            $until = isset($filters['until']) ? Wire::timestamp($filters['until']) : Temporal::boundary(
                $filters['dateUntil'],
                $zone,
            );
            $lower = $from->getTimestamp();
            $upper = $until->getTimestamp() + 86400;
            if (null === $key || (0 === $key->sortUndated && $key->sortStart < $lower)) {
                foreach ($this->runningPage($query, $from, $where . $seek, $parameters, $need, $range, $seek) as $row) {
                    yield $row;
                    if (0 === --$need) {
                        return;
                    }
                }
            }
            $parameters += ['window_start' => $lower, 'window_until' => $upper];
            if (null === $key || 0 === $key->sortUndated) {
                foreach ($this->orderedPage(
                    $where . $seek,
                    $parameters,
                    $need,
                    ' AND p.sort_undated = 0 AND p.sort_start >= :window_start'
                    . ' AND p.sort_start < :window_until' . $range,
                    $index,
                ) as $row) {
                    yield $row;
                    if (0 === --$need) {
                        return;
                    }
                }
            }
            if ('true' === $filters['includeUndated']) {
                unset($parameters['window_start'], $parameters['window_until']);
                yield from $this->orderedPage(
                    $where . $seek,
                    $parameters,
                    $need,
                    ' AND p.sort_undated = 1' . $range,
                    $index,
                );
            }
            return;
        }
        yield from $this->orderedPage($where . $seek, $parameters, $need, $range, $index);
    }

    /**
     * @param array{sql: string, parameters: array<string, mixed>, count: int} $probe
     * @param array<string, mixed> $parameters
     * @return Generator<int, SearchMatch>
     */
    private function smallPage(array $probe, string $where, array $parameters, int $need): Generator
    {
        // The bounded subquery binds only filter values, never one parameter per candidate.
        $sql = 'SELECT p.id, p.sort_undated, p.sort_start, p.publication_uri FROM '
            . $this->database->table('publication') . ' p NOT INDEXED WHERE ' . $this->active()
            . ' AND p.id IN (' . $probe['sql'] . ') AND ' . $where
            . ' ORDER BY ' . $this->order('p') . ' LIMIT ' . $need;
        yield from $this->originals($sql, $parameters + $probe['parameters'], $need);
    }

    /**
     * @param array<string, mixed> $parameters
     * @return Generator<int, SearchMatch>
     */
    private function orderedPage(
        string $where,
        array $parameters,
        int $need,
        string $range = '',
        string $index = '_order',
    ): Generator {
        // LIMIT prevents filter pushdown/flattening. The coroutine streams, rather than materializing the budget.
        $driver = 'SELECT p.id, p.publication_uri, p.publisher_uri, p.structure, p.search_text, p.expires_at,'
            . ' p.time_kind, p.start_utc, p.end_utc, p.start_date, p.end_date, p.timezone,'
            . ' p.sort_undated, p.sort_start FROM ' . $this->database->table('publication') . ' p INDEXED BY '
            . $this->database->table('publication') . $index . ' WHERE ' . $this->active() . $range;
        $key = [];
        foreach (['key_undated', 'key_start', 'key_uri'] as $name) {
            if (isset($parameters[$name])) {
                $key[$name] = $parameters[$name];
            }
        }
        if ([] !== $key) {
            $driver .= ' AND (p.sort_undated,p.sort_start,p.publication_uri)'
                . ' > (:key_undated,:key_start,:key_uri)';
        }
        $driver .= ' AND tidkula_search_work(p.id) = 1 ORDER BY ' . $this->order('p')
            . ' LIMIT ' . ($this->workBudget + 1);
        $filtered = 'SELECT p.id, p.sort_undated, p.sort_start, p.publication_uri FROM (' . $driver . ') p'
            . ' WHERE ' . $where . ' LIMIT ' . $need;
        $page = 'SELECT * FROM (' . $filtered . ') matched ORDER BY ' . $this->order('matched') . ' LIMIT ' . $need;
        yield from $this->originals($page, $parameters, $need);
    }

    /** Load payloads only after the limited metadata page is ordered.
     * @param array<string, mixed> $parameters
     *
     * @return Generator<int, SearchMatch>
     */
    private function originals(string $page, array $parameters, int $need): Generator
    {
        $sql = 'SELECT p.* FROM (' . $page . ') selected CROSS JOIN ' . $this->database->table('publication')
            . ' p WHERE p.id = selected.id LIMIT ' . $need;
        $result = $this->execute($sql, $parameters);
        try {
            foreach ($result->iterateAssociative() as $row) {
                yield new SearchMatch(
                    (int) $row['id'],
                    $row['publication_json'],
                    (int) $row['publication_bytes'],
                    (int) $row['sort_undated'],
                    (int) $row['sort_start'],
                );
            }
        } finally {
            $result->free();
        }
    }

    /**
     * The running prefix is evaluated entirely in SQL: no PHP ID cap and no global-history fallback.
     * Rows sorting at/after the window boundary are excluded before the work counter.
     * @param array<string, mixed> $parameters
     * @return Generator<int, SearchMatch>
     */
    private function runningPage(
        Query $query,
        DateTimeImmutable $from,
        string $where,
        array $parameters,
        int $need,
        string $range,
        string $seek,
    ): Generator {
        $table = $this->database->table('publication');
        $civil = $query->parameters['dateFrom'] ?? $from->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d');
        $date = new DateTimeImmutable($civil . 'T00:00:00Z');
        $parameters += ['running_from' => WireValidator::storageTime($from), 'window_start' => $from->getTimestamp(),
            'running_last' => $date->modify('+1 day')->format('Y-m-d'),
            'running_first' => $date->modify('-1 day')->format('Y-m-d')];
        $candidates = 'SELECT id FROM ' . $table . ' INDEXED BY ' . $table
            . "_time WHERE time_kind = 'interval' AND start_utc < :running_from AND end_utc > :running_from"
            . ' UNION ALL SELECT id FROM ' . $table . ' INDEXED BY ' . $table
            . "_dates WHERE time_kind = 'date' AND start_date <= :running_last AND end_date >= :running_first";
        $driver = 'SELECT p.id, p.publication_uri, p.publisher_uri, p.structure, p.search_text, p.expires_at,'
            . ' p.time_kind, p.start_utc, p.end_utc, p.start_date, p.end_date, p.timezone,'
            . ' p.sort_undated, p.sort_start FROM (' . $candidates . ') running CROSS JOIN ' . $table . ' p'
            . ' WHERE p.id = running.id AND ' . $this->active() . $range . $seek
            . ' AND p.sort_undated = 0 AND p.sort_start < :window_start'
            . ' AND tidkula_search_work(p.id) = 1 LIMIT ' . ($this->workBudget + 1);
        // Do not limit the unsorted prefix before ORDER BY; SQLite keeps only page+1 metadata rows.
        $page = 'SELECT p.id, p.sort_undated, p.sort_start, p.publication_uri FROM (' . $driver . ') p'
            . ' WHERE ' . $where . ' ORDER BY ' . $this->order('p') . ' LIMIT ' . $need;
        yield from $this->originals($page, $parameters, $need);
    }

    private function languageCondition(string $id, Query $query): string
    {
        return $this->selection->language($id, $query->parameters);
    }

    /**
     * @return array{string, array<string, mixed>} */
    private function conditions(Query $query, DateTimeImmutable $now): array
    {
        $filters = $query->parameters;
        $where = [$this->selection->deadline()];
        $parameters = ['now' => WireValidator::storageTime($now)];
        $columns = ['id' => 'publication_uri', 'publisher' => 'publisher_uri', 'structure' => 'structure'];
        foreach ($columns as $name => $column) {
            if (isset($filters[$name])) {
                $where[] = 'p.' . $column . ' = :' . $name;
                $parameters[$name] = $filters[$name];
            }
        }
        if ('' !== ($filters['q'] ?? '')) {
            $where[] = 'instr(p.search_text, :text) > 0';
            $parameters['text'] = mb_convert_case($filters['q'], MB_CASE_FOLD, 'UTF-8');
        }
        if (isset($filters['relationTarget'])) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->database->table('relation')
                . ' r WHERE r.publication_id = p.id AND r.predicate = :predicate AND r.target = :target)';
            $parameters += ['predicate' => $filters['relationPredicate'], 'target' => $filters['relationTarget']];
        }
        if (isset($filters['type'])) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->database->table('search_membership')
                . " t WHERE t.publication_id = p.id AND t.kind = 'type' AND t.value = :type)";
            $parameters['type'] = $filters['type'];
        }
        if (isset($filters['contentLanguage'])) {
            $where[] = $this->languageCondition('p.id', $query);
            $parameters['language'] = $filters['contentLanguage'];
        }
        if (isset($filters['from']) || isset($filters['dateFrom'])) {
            $where[] = 'tidkula_search_time(p.time_kind,p.start_utc,p.end_utc,p.start_date,p.end_date,p.timezone) = 1';
        }
        // SQLite defers subqueries but keeps their written order: reject filter mismatches before path lookups.
        $where[] = $this->selection->path();
        return [implode(' AND ', $where), $parameters];
    }

    private function functions(Temporal $temporal): void
    {
        $this->database->registerFunction('tidkula_search_work', function (mixed $id): int {
            if (++$this->examined > $this->workBudget) {
                throw new WorkBudgetExceeded();
            }
            return 1;
        }, 1);
        $from = null === $temporal->from() ? null : WireValidator::storageTime($temporal->from());
        $until = null === $temporal->until() ? null : WireValidator::storageTime($temporal->until());
        $this->database->registerFunction('tidkula_search_time', static function (
            ?string $kind,
            ?string $start,
            ?string $end,
            ?string $startDate,
            ?string $endDate,
            ?string $zone,
        ) use ($temporal, $from, $until): int {
            if (null === $from) {
                return 1;
            }
            if (null === $kind) {
                return (int) $temporal->includesUndated();
            }
            // Fixed-width UTC storage keys compare directly inside the SQLite callback.
            // Civil dates still need the domain's zone and skipped-day rules.
            if (TimeKind::Date->value === $kind) {
                return (int) $temporal->matches(new TimeRange(
                    TimeKind::Date,
                    startDate: $startDate,
                    endDate: $endDate,
                    timezone: $zone,
                ));
            }
            if ($from >= $until) {
                return 0;
            }
            return (int) (TimeKind::Interval->value === $kind
                ? $start < $until && $end > $from
                : $start >= $from && $start < $until);
        }, 6);
    }

    /**

     * @param array<string, mixed> $parameters
     */
    private function seek(?SearchPosition $key, array &$parameters): string
    {
        if (null === $key) {
            return '';
        }
        $parameters += ['key_undated' => $key->sortUndated, 'key_start' => $key->sortStart, 'key_uri' => $key->uri];
        return ' AND (p.sort_undated,p.sort_start,p.publication_uri) > (:key_undated,:key_start,:key_uri)';
    }

    private function active(): string
    {
        return $this->selection->active();
    }

    private function order(string $alias): string
    {
        return $alias . '.sort_undated, ' . $alias . '.sort_start, ' . $alias . '.publication_uri';
    }

    /**
     * @param array<string, mixed> $parameters */
    private function execute(string $sql, array $parameters): Result
    {
        $this->statements[] = ['sql' => $sql, 'parameters' => $parameters];
        return $this->database->connection()->executeQuery($sql, $parameters);
    }

    public function feed(): FeedIdentity
    {
        $feed = $this->database->connection()->fetchAssociative('SELECT feed_id, feed_url, epoch, last_change FROM '
            . $this->database->table('feed_state') . ' WHERE id = 1');
        if (false === $feed || !is_string($feed['feed_url']) || !is_string($feed['epoch'])) {
            throw new IndexUnavailable('Missing feed identity; run explicit tidkula:setup.');
        }
        return new FeedIdentity($feed['feed_id'], $feed['feed_url'], $feed['epoch'], (int) $feed['last_change']);
    }

    /**
     * @internal Bounded SQL metadata for development plan verification, without originals.
     * @return list<array{sql: string, parameters: array<string, mixed>}>
     */
    public function statements(): array
    {
        return [...$this->selection->statements(), ...$this->statements];
    }

    public function ready(): void
    {
        try {
            $this->setup->requireInstalled();
            if (!in_array($this->database->connection()->fetchOne('PRAGMA journal_mode'), ['wal', 'memory'], true)) {
                throw new IndexUnavailable(
                    'The index requires SQLite WAL. Run tidkula:setup and check write access.',
                );
            }
        } catch (IndexUnavailable $error) {
            throw $error;
        } catch (Exception|RuntimeException $error) {
            throw new IndexUnavailable('Cannot open the local index. Check SQLite WAL permissions for web/sync'
                . ' users and explicit setup.', previous: $error);
        }
    }
}
