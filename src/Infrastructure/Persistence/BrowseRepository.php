<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use DateTimeZone;
use Doctrine\DBAL\ParameterType;
use Doctrine\DBAL\Result;
use Tidkula\Core\Api\Browse\BrowseItem;
use Tidkula\Core\Api\Browse\BrowseOrder;
use Tidkula\Core\Api\Browse\BrowsePage;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Browse\PublisherPage;
use Tidkula\Core\Api\Publication\ConcreteTime;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Source\SourceInfo;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\TextRules;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\NameKey;
use Tidkula\Core\Domain\Search\Temporal;

/** @internal SQL and limited metadata projections for the local discovery API. */
final class BrowseRepository
{
    /** @var list<array{sql: string, parameters: array<string, mixed>}> */
    private array $statements = [];
    /** @var array<string, Text> */
    private array $displayNames;
    private readonly ReadSelection $selection;

    /** @param list<array<string, mixed>> $configuration */
    public function __construct(private readonly Database $database, array $configuration = [], private readonly int $probeRows = 4096, ?ReadSelection $selection = null)
    {
        $this->selection = $selection ?? new ReadSelection($database);
        $names = [];
        foreach ($configuration as $source) {
            if (null !== ($source['display_name'] ?? null)) {
                $names[$source['publisher']] = TextRules::configuredName($source['display_name']);
            }
        }
        $this->displayNames = $names;
    }

    public function page(BrowseRequest $request, DateTimeImmutable $now): BrowsePage
    {
        $this->statements = [];
        $this->selection->reset();
        $this->functions();
        $p = $this->database->table('publication');
        [$where, $parameters] = $this->conditions($request, $now);
        $index = BrowseOrder::Chronological === $request->order ? '_browse_date' : (null === $request->structure ? '_name' : '_structure_name');
        $from = " FROM $p p INDEXED BY $p$index WHERE " . $this->selection->active() . ' AND tidkula_search_work(p.id)=1 AND ' . $where;
        $filters = ['q' => $request->q, 'location' => $request->location];
        if (null !== $request->publisher) {
            $filters['publisher'] = $request->publisher;
        }
        if (null !== $request->type) {
            $filters['type'] = $request->type;
        }
        if (null !== $request->partOf) {
            $filters += ['relationPredicate' => 'https://schema.org/isPartOf', 'relationTarget' => $request->partOf];
        }
        $probe = $this->selection->candidates($filters, max($this->probeRows, $request->window->capacity), true, $this->dateCandidates($request, $parameters));
        if (null !== $probe) {
            $from = " FROM $p p NOT INDEXED WHERE p.id IN (" . $probe['sql'] . ') AND ' . $this->selection->active()
                . ' AND tidkula_search_work(p.id)=1 AND ' . $where;
            $parameters += $probe['parameters'];
        }
        $order = BrowseOrder::NameDescending === $request->order ? 'p.sort_name DESC, p.publication_uri DESC' : 'p.sort_name, p.publication_uri';
        if (null === $probe && BrowseOrder::Date === $request->order) {
            // Ordered group coroutines stop at the bounded requested offset; no index-wide date sort.
            $running = "SELECT id FROM $p INDEXED BY {$p}_time WHERE time_kind='interval' AND start_utc<:pivot AND end_utc>=:pivot"
                . " UNION ALL SELECT id FROM $p INDEXED BY {$p}_dates WHERE time_kind='date' AND start_date<=:past_last AND end_date>=:past_first";
            $prefix = "SELECT p.id FROM ($running) running CROSS JOIN $p p WHERE p.id=running.id AND " . $this->selection->active()
                . ' AND p.sort_undated=0 AND p.sort_start<:pivot_start AND tidkula_search_work(p.id)=1 AND ' . $this->group() . '=0 AND ' . $where
                . ' ORDER BY p.sort_start,p.sort_name,p.publication_uri LIMIT ' . $request->window->capacity;
            $branches = ['SELECT id FROM (' . $prefix . ')'];
            foreach ([0, 1, 2] as $group) {
                if (2 === $group && $request->hidePast) {
                    continue;
                }
                $groupIndex = 2 === $group ? '_browse_past' : '_browse_date';
                $groupOrder = 1 === $group ? 'p.sort_name,p.publication_uri' : 'p.sort_start' . (2 === $group ? ' DESC' : '') . ',p.sort_name,p.publication_uri';
                $range = 1 === $group ? 'p.sort_undated=1 AND p.sort_start=0' : ('p.sort_undated=0' . (0 === $group ? ' AND p.sort_start>=:pivot_start' : ' AND p.sort_start<:past_start'));
                if (isset($parameters['window_until'])) {
                    $range .= ' AND p.sort_start<:window_until';
                }
                $groupFilter = 1 === $group ? '' : ' AND ' . $this->group() . '=' . $group;
                $branch = "SELECT p.id FROM $p p INDEXED BY $p$groupIndex WHERE " . $this->selection->active()
                    . ' AND ' . $range . ' AND tidkula_search_work(p.id)=1' . $groupFilter . ' AND ' . $where
                    . ' ORDER BY ' . $groupOrder . ' LIMIT ' . $request->window->capacity;
                $branches[] = 'SELECT id FROM (' . $branch . ')';
            }
            $selection = implode(' UNION ALL ', $branches) . ' LIMIT ' . $request->window->capacity;
        } else {
            if (BrowseOrder::Chronological === $request->order) {
                $order = 'p.sort_undated,p.sort_start,p.sort_name,p.publication_uri';
            } elseif (BrowseOrder::Date === $request->order) {
                $group = $this->group();
                $order = $group . ', CASE WHEN ' . $group . '=2 THEN -p.sort_start ELSE p.sort_start END,p.sort_name,p.publication_uri';
            }
            $selection = 'SELECT p.id' . $from . ' ORDER BY ' . $order . ' LIMIT ' . $request->window->capacity;
        }
        // A bounded SQL-only set serves both the count and page in one read snapshot.
        // The window numbers the already ordered, capped stream; no PHP ID list or payload buffer.
        $pageSql = 'SELECT id FROM candidates ORDER BY ordinal LIMIT ' . $request->window->perPage . ' OFFSET ' . $request->window->offset;
        $sql = 'WITH candidates AS (SELECT id,row_number() OVER () AS ordinal FROM (' . $selection . ')) '
            . 'SELECT count(*) AS capped_count,NULL AS publication_uri,NULL AS name_json,NULL AS default_language,NULL AS event_status,NULL AS time_kind,NULL AS start_utc,NULL AS end_utc,NULL AS start_date,NULL AS end_date,NULL AS timezone'
            . ($request->includePublications ? ',NULL AS publication_json' : '') . ' FROM candidates UNION ALL '
            . "SELECT NULL,p.publication_uri,json_quote(json_extract(p.publication_json,'$.record.name')),"
            . "json_extract(p.publication_json,'$.record.defaultLanguage'),json_extract(p.publication_json,'$.record.eventStatus'),p.time_kind,p.start_utc,p.end_utc,p.start_date,p.end_date,p.timezone"
            . ($request->includePublications ? ',p.publication_json' : '')
            . ' FROM (' . $pageSql . ") selected CROSS JOIN $p p WHERE p.id=selected.id";
        $count = 0;
        $items = [];
        $originals = new Originals();
        foreach ($this->execute($sql, $parameters)->iterateAssociative() as $row) {
            if (null !== $row['capped_count']) {
                $count = (int) $row['capped_count'];
                continue;
            }
            $items[] = new BrowseItem(
                $row['publication_uri'],
                Rows::text($row['name_json']) ?? new Text(''),
                $row['default_language'],
                $request->includePublications ? $originals->stored($row['publication_json']) : null,
                $row['event_status'],
                $this->time($row),
            );
        }
        return new BrowsePage($items, $request->window->page, max(1, (int) ceil($count / $request->window->perPage)), $count);
    }

    /** @param array<string, mixed> $row */
    private function time(array $row): ?ConcreteTime
    {
        if (null === $row['time_kind']) {
            return null;
        }
        $kind = TimeKind::from($row['time_kind']);
        $start = TimeKind::Date === $kind ? $row['start_date'] : $this->timestamp($row['start_utc'], $row['timezone']);
        $end = TimeKind::Date === $kind ? $row['end_date'] : $this->timestamp($row['end_utc'], $row['timezone']);
        return new ConcreteTime(
            $kind,
            TimeKind::Instant === $kind ? null : $start,
            $end,
            TimeKind::Instant === $kind ? $start : null,
            $row['timezone'],
        );
    }

    private function timestamp(?string $value, ?string $timezone): ?string
    {
        if (null === $value) {
            return null;
        }
        $instant = (new DateTimeImmutable($value))->setTimezone(new DateTimeZone($timezone ?? 'UTC'));
        return $instant->format((strlen($instant->format('Y')) > 4 ? 'X' : 'Y') . '-m-d\TH:i:s'
            . (0 === $instant->getOffset() ? '\\Z' : 'P'));
    }

    public function publishers(PageWindow $window, bool $descending, DateTimeImmutable $now): PublisherPage
    {
        $this->statements = [];
        $this->selection->reset();
        $this->functions();
        $source = $this->database->table('source');
        $from = " FROM $source s WHERE tidkula_search_work(s.id)=1 AND " . $this->publisherVisibility();
        $parameters = ['now' => WireValidator::storageTime($now)];
        $count = (int) $this->execute('SELECT count(*) FROM (SELECT s.id' . $from . ' LIMIT ' . $window->capacity . ')', $parameters)->fetchOne();
        $order = $descending ? ' DESC' : '';
        $rows = $this->execute('SELECT s.*' . $from . ' ORDER BY tidkula_browse_name(s.publisher_name,s.publisher_uri)' . $order . ',s.publisher_uri' . $order
            . ' LIMIT ' . $window->perPage . ' OFFSET ' . $window->offset, $parameters)->fetchAllAssociative();
        return new PublisherPage(array_map($this->source(...), $rows), $window->page, max(1, (int) ceil($count / $window->perPage)), $count);
    }

    public function publisher(string $id, DateTimeImmutable $now): ?SourceInfo
    {
        $row = $this->execute(
            'SELECT s.* FROM ' . $this->database->table('source') . ' s WHERE s.publisher_uri=:publisher AND ' . $this->publisherVisibility(),
            ['publisher' => $id, 'now' => WireValidator::storageTime($now)],
        )->fetchAssociative();
        return false === $row ? null : $this->source($row);
    }

    private function publisherVisibility(): string
    {
        return 'EXISTS (SELECT 1 FROM ' . $this->database->table('publication')
            . ' p WHERE p.publisher_uri=s.publisher_uri AND tidkula_search_work(p.id)=1 AND ' . $this->selection->visible() . ')';
    }

    /** @param array<string, mixed> $row */
    private function source(array $row): SourceInfo
    {
        $name = Rows::text($row['publisher_name']);
        return new SourceInfo(
            (int) $row['id'],
            $row['publisher_uri'],
            (bool) $row['enabled'],
            Rows::instant($row['last_attempt_at']),
            Rows::instant($row['last_success_at']),
            (int) $row['consecutive_failures'],
            null,
            $name,
            $this->displayNames[$row['publisher_uri']] ?? $name,
            $row['publisher_url'],
        );
    }

    /** @return array{string, array<string, mixed>} */
    private function conditions(BrowseRequest $request, DateTimeImmutable $now): array
    {
        $zone = new DateTimeZone($request->timezone);
        $past = $now->setTimezone($zone)->modify('-' . $request->pastAfterDays . ' days')->getTimestamp();
        $parameters = ['now' => WireValidator::storageTime($now), 'past' => WireValidator::storageTime(new DateTimeImmutable('@' . $past)), 'timezone' => $request->timezone];
        $pastDate = new DateTimeImmutable('@' . $past);
        $parameters += ['past_start' => $past, 'past_first' => $pastDate->modify('-1 day')->format('Y-m-d'),
            'past_last' => $pastDate->modify('+1 day')->format('Y-m-d')];
        $where = [$this->selection->deadline()];
        foreach (['structure' => $request->structure?->value, 'publisher_uri' => $request->publisher] as $key => $value) {
            if (null !== $value) {
                $where[] = "p.$key=:$key";
                $parameters[$key] = $value;
            }
        }
        if ('' !== $request->q) {
            $where[] = 'instr(p.search_text,:q)>0';
            $parameters['q'] = mb_convert_case($request->q, MB_CASE_FOLD, 'UTF-8');
        }
        if ('' !== $request->location) {
            $where[] = 'instr(p.location_text,:location)>0';
            $parameters['location'] = mb_convert_case($request->location, MB_CASE_FOLD, 'UTF-8');
        }
        $membership = $this->database->table('search_membership');
        if (null !== $request->type) {
            $where[] = "EXISTS (SELECT 1 FROM $membership m WHERE m.publication_id=p.id AND m.kind='type' AND m.value=:type)";
            $parameters['type'] = $request->type;
        }
        foreach ($request->excludedTypes as $index => $type) {
            $where[] = "NOT EXISTS (SELECT 1 FROM $membership m WHERE m.publication_id=p.id AND m.kind='type' AND m.value=:excluded$index)";
            $parameters['excluded' . $index] = $type;
        }
        if (null !== $request->partOf) {
            $where[] = 'EXISTS (SELECT 1 FROM ' . $this->database->table('relation') . " r WHERE r.publication_id=p.id AND r.predicate='https://schema.org/isPartOf' AND r.target=:parent)";
            $parameters['parent'] = $request->partOf;
        }
        if ($request->hidePast) {
            $where[] = $this->group() . '<>2';
        }
        if (null !== $request->from || null !== $request->to) {
            $where[] = 'p.sort_undated=0';
            if (null !== $request->from) {
                $where[] = "((p.time_kind='date' AND p.end_date>:from_date) OR (p.time_kind<>'date' AND COALESCE(p.end_utc,p.start_utc)>=:from_time AND (p.time_kind<>'interval' OR p.end_utc>:from_time)))";
                $parameters['from_time'] = WireValidator::storageTime(Temporal::boundary($request->from, $zone));
                $parameters['from_date'] = $request->from;
            }
            if (null !== $request->to) {
                $where[] = "((p.time_kind='date' AND p.start_date<=:to_date) OR (p.time_kind<>'date' AND p.sort_start<:to_time))";
                $parameters['to_date'] = $request->to;
                $parameters['to_time'] = Temporal::boundary((new DateTimeImmutable($request->to . 'T12:00:00Z'))->modify('+1 day')->format('X-m-d'), $zone)->getTimestamp();
            }
        }
        $pivot = max($past, null !== $request->from ? Temporal::boundary($request->from, $zone)->getTimestamp() : $past);
        $pivotDate = new DateTimeImmutable('@' . $pivot);
        $parameters += ['pivot_start' => $pivot, 'pivot' => WireValidator::storageTime($pivotDate)];
        $parameters['past_first'] = $pivotDate->modify('-1 day')->format('Y-m-d');
        $parameters['past_last'] = $pivotDate->modify('+1 day')->format('Y-m-d');
        if (null !== $request->to) {
            $parameters['window_until'] = max($parameters['to_time'], (new DateTimeImmutable($request->to . 'T00:00:00Z'))->getTimestamp() + 172800);
        }
        $where[] = $this->selection->path();
        return [implode(' AND ', $where), $parameters];
    }

    /** @param array<string,mixed> $parameters
     * @return list<array{string,array<string,mixed>}> */
    private function dateCandidates(BrowseRequest $request, array $parameters): array
    {
        if (null === $request->from && null === $request->to) {
            return [];
        }
        $p = $this->database->table('publication');
        $interval = ["time_kind='interval'"];
        $point = ["time_kind IN ('instant','start')"];
        $dates = ["time_kind='date'"];
        $bind = [];
        if (null !== $request->from) {
            $interval[] = 'end_utc>:date_lower';
            $point[] = 'start_utc>=:date_lower';
            $dates[] = 'end_date>:civil_lower';
            $bind += ['date_lower' => $parameters['from_time'], 'civil_lower' => $request->from];
        }
        if (null !== $request->to) {
            $interval[] = $point[] = 'start_utc<:date_upper';
            $dates[] = 'start_date<=:civil_upper';
            $bind += ['date_upper' => WireValidator::storageTime(new DateTimeImmutable('@' . $parameters['to_time'])), 'civil_upper' => $request->to];
        }
        return [["SELECT id FROM $p INDEXED BY {$p}_time WHERE " . implode(' AND ', $interval)
            . " UNION ALL SELECT id FROM $p INDEXED BY {$p}_time WHERE " . implode(' AND ', $point)
            . " UNION ALL SELECT id FROM $p INDEXED BY {$p}_dates WHERE " . implode(' AND ', $dates), $bind]];
    }

    private function end(): string
    {
        return "CASE WHEN p.time_kind='date' THEN tidkula_browse_end(p.end_date,COALESCE(p.timezone,:timezone)) ELSE COALESCE(p.end_utc,p.start_utc) END";
    }
    private function group(): string
    {
        return 'CASE WHEN p.sort_undated=1 THEN 1 WHEN ' . $this->end() . '<:past THEN 2 ELSE 0 END';
    }
    private function functions(): void
    {
        $this->database->registerFunction('tidkula_browse_end', static fn(string $end, ?string $zone): string => WireValidator::storageTime(Temporal::boundary($end, new DateTimeZone($zone ?? 'UTC'))), 2);
        $this->database->registerFunction('tidkula_browse_name', fn(?string $json, string $publisher): string => NameKey::text($this->displayNames[$publisher] ?? Rows::text($json) ?? new Text($publisher)), 2);
    }
    /** @param array<string, mixed> $parameters */
    private function execute(string $sql, array $parameters): Result
    {
        $this->statements[] = ['sql' => $sql, 'parameters' => $parameters];
        return $this->database->connection()->executeQuery($sql, $parameters, array_map(static fn(mixed $value): ParameterType => is_int($value) ? ParameterType::INTEGER : ParameterType::STRING, $parameters));
    }
    /** @return list<array{sql: string, parameters: array<string, mixed>}> */
    public function statements(): array
    {
        return [...$this->selection->statements(), ...$this->statements];
    }
}
