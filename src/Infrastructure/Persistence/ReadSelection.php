<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

/** @internal Shared live visibility and complete, bounded index candidates for discovery reads. */
final class ReadSelection
{
    /** @var list<array{sql:string,parameters:array<string,mixed>}> */
    private array $statements = [];

    public function __construct(private readonly Database $database) {}

    public function active(): string
    {
        return "p.origin_status = 'active' AND p.publication_json IS NOT NULL";
    }

    public function deadline(): string
    {
        return '(p.expires_at IS NULL OR p.expires_at > :now)';
    }

    public function path(): string
    {
        return 'EXISTS (SELECT 1 FROM ' . $this->database->table('source_item') . ' i JOIN '
            . $this->database->table('source') . ' s ON s.id = i.source_id'
            . ' WHERE i.publication_id = p.id AND i.present = 1 AND s.enabled = 1'
            . ' AND i.generation = s.active_generation AND s.hidden_since IS NULL)';
    }

    public function visible(): string
    {
        return $this->active() . ' AND ' . $this->deadline() . ' AND ' . $this->path();
    }

    /** @param array<string,string> $filters */
    public function language(string $id, array $filters): string
    {
        $table = $this->database->table('search_membership');
        $kinds = str_contains($filters['contentLanguage'], '-') ? "l.kind = 'language'"
            : "l.kind IN ('language', 'language-base')";
        $known = 'EXISTS (SELECT 1 FROM ' . $table . ' l WHERE l.publication_id = ' . $id
            . ' AND ' . $kinds . ' AND l.value = :language)';
        return 'true' === ($filters['includeUnknownLanguage'] ?? 'false') ? '(' . $known
            . ' OR NOT EXISTS (SELECT 1 FROM ' . $table . ' u WHERE u.publication_id = ' . $id
            . " AND u.kind = 'language')"
            . ' OR EXISTS (SELECT 1 FROM ' . $table . ' u WHERE u.publication_id = ' . $id
            . " AND u.kind = 'language' AND u.value = 'und'))" : $known;
    }

    /** First complete indexed superset wins; callers still apply every filter and live visibility.
     * @param array<string,string> $filters
     * @param list<array{string,array<string,mixed>}> $additional
     * @return array{sql:string,parameters:array<string,mixed>,count:int}|null */
    public function candidates(array $filters, int $bound, bool $publisher = false, array $additional = []): ?array
    {
        $this->statements = [];
        $publication = $this->database->table('publication');
        $membership = $this->database->table('search_membership');
        $probes = [];
        if (isset($filters['id'])) {
            $probes[] = ['SELECT id FROM ' . $publication . ' WHERE publication_uri = :id', ['id' => $filters['id']]];
        }
        foreach (['q', 'location'] as $name) {
            if (mb_strlen($filters[$name] ?? '', 'UTF-8') < 3) {
                continue;
            }
            $text = mb_convert_case($filters[$name], MB_CASE_FOLD, 'UTF-8');
            $grams = [];
            for ($index = 0, $n = mb_strlen($text, 'UTF-8') - 2; $index < $n; ++$index) {
                $grams[] = '"' . str_replace('"', '""', mb_substr($text, $index, 3, 'UTF-8')) . '"';
            }
            $fts = $this->database->table('publication_fts');
            $column = 'q' === $name ? 'search_text' : 'location_text';
            // Column membership narrows candidates; the caller still verifies the exact substring.
            $probes[] = ['SELECT rowid AS id FROM ' . $fts . ' WHERE ' . $fts . ' MATCH :match',
                ['match' => $column . ' : (' . implode(' AND ', array_unique($grams)) . ')']];
        }
        if (isset($filters['type'])) {
            $probes[] = ["SELECT publication_id AS id FROM $membership WHERE kind = 'type' AND value = :type", ['type' => $filters['type']]];
        }
        if (isset($filters['contentLanguage']) && 'false' === ($filters['includeUnknownLanguage'] ?? 'false')) {
            $kinds = str_contains($filters['contentLanguage'], '-') ? "kind = 'language'" : "kind IN ('language', 'language-base')";
            $probes[] = ["SELECT publication_id AS id FROM $membership WHERE $kinds AND value = :language", ['language' => $filters['contentLanguage']]];
        }
        if (isset($filters['relationTarget'])) {
            $probes[] = ['SELECT publication_id AS id FROM ' . $this->database->table('relation')
                . ' WHERE predicate = :predicate AND target = :target', ['predicate' => $filters['relationPredicate'], 'target' => $filters['relationTarget']]];
        }
        if (isset($filters['type'], $filters['contentLanguage'])) {
            $probes[] = ["SELECT t.publication_id AS id FROM $membership t WHERE t.kind = 'type' AND t.value = :type AND " . $this->language('t.publication_id', $filters),
                ['type' => $filters['type'], 'language' => $filters['contentLanguage']]];
        }
        if ($publisher && isset($filters['publisher'])) {
            $probes[] = ["SELECT p.id FROM $publication p INDEXED BY {$publication}_publisher_order WHERE p.publisher_uri=:publisher AND " . $this->active(),
                ['publisher' => $filters['publisher']]];
        }
        foreach ([...$probes, ...$additional] as [$sql, $parameters]) {
            $bounded = $sql . ' LIMIT ' . ($bound + 1);
            $countSql = 'SELECT count(*) FROM (' . $bounded . ') probe_candidates';
            $this->statements[] = ['sql' => $countSql, 'parameters' => $parameters];
            $count = (int) $this->database->connection()->fetchOne($countSql, $parameters);
            if ($count <= $bound) {
                return ['sql' => $bounded, 'parameters' => $parameters, 'count' => $count];
            }
        }
        return null;
    }

    public function reset(): void
    {
        $this->statements = [];
    }

    /** @return list<array{sql:string,parameters:array<string,mixed>}> */
    public function statements(): array
    {
        return $this->statements;
    }
}
