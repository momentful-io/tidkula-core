<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use RuntimeException;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Publication\Relation;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Sync\Membership;
use Tidkula\Core\Domain\Sync\ObservedPublication;
use Tidkula\Core\Domain\Sync\PreparedPublication;
use Tidkula\Core\Domain\Sync\ReceivedFeedItem;
use Tidkula\Core\Domain\Sync\SourceState;

/** @internal Original state and route observations are separate; callers own the write transaction. */
final class PublicationRepository
{
    public function __construct(
        private readonly Database $database,
    ) {}

    /**
     * A transport deletion never invents an original revision or withdrawal.
     */
    public function observe(
        SourceState $source,
        string $generation,
        ReceivedFeedItem $item,
        ?PreparedPublication $prepared,
    ): ObservedPublication {
        $db = $this->database->connection();
        $table = $this->database->table('publication');
        $old = $db->fetchAssociative('SELECT * FROM ' . $table . ' WHERE publication_uri = ?', [$item->id]);
        if (false !== $old && $old['publisher_uri'] !== $source->publisherUri) {
            throw new InvalidDocument('provenance', 'A publication ID is already bound to another authority.');
        }
        $changed = false;
        if (false === $old) {
            $db->insert($table, ['publication_uri' => $item->id, 'publisher_uri' => $source->publisherUri]);
            $id = (int) $db->lastInsertId();
        } else {
            $id = (int) $old['id'];
        }
        if (null !== $prepared) {
            $row = Rows::projection($prepared->projection);
            if (false === $old || null === $old['origin_revision']
                || $row['origin_revision'] > (int) $old['origin_revision']) {
                $changed = true;
                if ('withdrawn' === $row['origin_status']) {
                    $row['hidden_reason'] = null;
                }
                $this->database->updateChanged('publication', false === $old ? ['id' => $id] : $old, $row);
                $this->relations($id, $prepared->relations);
                $this->memberships($id, $prepared->memberships);
            } elseif ($row['origin_revision'] === (int) $old['origin_revision']) {
                if ($row['origin_hash'] !== $old['origin_hash']) {
                    throw new InvalidDocument('revision-conflict', 'Equal revision has different canonical content.');
                }
                if (null === $old['publication_json']) {
                    // Private payload cleanup keeps revision/hash. A complete,
                    // matching original can supply its payload again.
                    $this->database->updateChanged('publication', $old, $row);
                    $this->relations($id, $prepared->relations);
                    $this->memberships($id, $prepared->memberships);
                }
            }
        }
        $db->executeStatement(
            'INSERT INTO ' . $this->database->table('source_item')
            . ' (source_id, generation, publication_id, upstream_modified, present) VALUES (?, ?, ?, ?, ?)'
            . ' ON CONFLICT(source_id, generation, publication_id) DO UPDATE SET'
            . ' upstream_modified = excluded.upstream_modified, present = excluded.present'
            . ' WHERE upstream_modified <> excluded.upstream_modified OR present <> excluded.present',
            [$source->id, $generation, $id, (int) $item->modified, 'updated' === $item->state->value ? 1 : 0],
        );

        return new ObservedPublication($id, $changed);
    }

    /** @param array<int, bool> $affected */
    public function reconcile(array $affected, DateTimeImmutable $now, string $missingReason = 'no-source'): void
    {
        $db = $this->database->connection();
        $table = $this->database->table('publication');
        foreach ($affected as $id => $originalChanged) {
            $publication = $db->fetchAssociative('SELECT * FROM ' . $table . ' WHERE id = ?', [$id]);
            if (false === $publication) {
                continue;
            }
            $withdrawn = 'withdrawn' === $publication['origin_status'];
            $path = ' FROM ' . $this->database->table('source_item') . ' i JOIN '
                . $this->database->table('source') . ' s ON s.id=i.source_id WHERE i.publication_id=?'
                . ' AND i.present=1 AND s.enabled=1 AND (i.generation=s.active_generation'
                . ($withdrawn ? ' OR s.pending_generation IS NOT NULL' : '') . ')';
            $accepted = false !== $db->fetchOne('SELECT 1' . $path . ' LIMIT 1', [$id]);
            $usable = $withdrawn ? $accepted
                : false !== $db->fetchOne('SELECT 1' . $path . ' AND s.hidden_since IS NULL LIMIT 1', [$id]);
            $reason = null;
            if (!$accepted) {
                $reason = $missingReason;
            } elseif (!$withdrawn && null !== $publication['expires_at'] && new DateTimeImmutable(
                $publication['expires_at'],
            ) <= $now) {
                $reason = 'expired';
            } elseif (!$usable) {
                $reason = 'source-unreachable';
            }
            $state = null === $reason && null !== $publication['publication_json'] ? 'updated'
                : ('absent' === $publication['export_state'] ? 'absent' : 'deleted');
            $values = ['hidden_reason' => $reason, 'export_state' => $state];
            if ($state !== $publication['export_state'] || ('updated' === $state && $originalChanged)) {
                $values['export_change'] = $this->nextChange();
            }
            $this->database->updateChanged('publication', $publication, $values);
        }
    }

    /** @param list<Relation> $relations */
    private function relations(int $id, array $relations): void
    {
        $relations = array_map(static fn(
            Relation $relation,
        ): array => ['predicate' => $relation->predicate, 'target' => $relation->target], $relations);
        $db = $this->database->connection();
        $table = $this->database->table('relation');
        $stored = $db->fetchAllAssociative(
            'SELECT predicate, target FROM ' . $table . ' WHERE publication_id = ?',
            [$id],
        );
        foreach ($stored as $relation) {
            if (!in_array($relation, $relations, true)) {
                $db->delete($table, ['publication_id' => $id] + $relation);
            }
        }
        foreach ($relations as $relation) {
            if (!in_array($relation, $stored, true)) {
                $db->insert($table, ['publication_id' => $id] + $relation);
            }
        }
    }

    /** Reused by authoritative withdrawals and future payload removal; caller owns the transaction. */
    public function clearMemberships(int $id): void
    {
        $this->database->connection()->delete($this->database->table('search_membership'), ['publication_id' => $id]);
    }

    /** @param list<Membership> $values */
    private function memberships(int $id, array $values): void
    {
        $values = array_map(static fn(
            Membership $membership,
        ): array => ['kind' => $membership->kind->value, 'value' => $membership->value], $values);
        $db = $this->database->connection();
        $table = $this->database->table('search_membership');
        $stored = $db->fetchAllAssociative('SELECT kind, value FROM ' . $table
            . ' WHERE publication_id = ? ORDER BY kind, value', [$id]);
        if ($stored === $values) {
            return;
        }
        if ([] === $values) {
            $this->clearMemberships($id);
            return;
        }
        foreach ($stored as $value) {
            if (!in_array($value, $values, true)) {
                $db->delete($table, ['publication_id' => $id] + $value);
            }
        }
        foreach ($values as $value) {
            if (!in_array($value, $stored, true)) {
                $db->insert($table, ['publication_id' => $id] + $value);
            }
        }
    }

    /** Caller holds the write lock and has reconciled the current removal first. */
    public function purgePayload(int $id): void
    {
        $db = $this->database->connection();
        $db->delete($this->database->table('relation'), ['publication_id' => $id]);
        $this->clearMemberships($id);
        $values = array_fill_keys(['publication_json','structure','search_text','sort_name','location_text','time_kind','start_utc','end_utc',
            'start_date','end_date','timezone','location_country_code','location_region','location_postal_code',
            'location_locality','location_latitude','location_longitude'], null);
        $values += ['publication_bytes' => 0,'sort_undated' => 1,'sort_start' => 0];
        $db->update($this->database->table('publication'), $values, ['id' => $id]);
    }

    private function nextChange(): int
    {
        $db = $this->database->connection();
        $table = $this->database->table('feed_state');
        $current = $db->fetchOne('SELECT last_change FROM ' . $table . ' WHERE id = 1');
        if (false === $current || (int) $current >= CanonicalJson::MAX_INTEGER) {
            throw new RuntimeException('Local feed counter unavailable or exhausted.');
        }
        $next = (int) $current + 1;
        $db->update($table, ['last_change' => $next], ['id' => 1]);

        return $next;
    }
}
