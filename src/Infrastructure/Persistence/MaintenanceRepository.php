<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Tidkula\Core\Api\System\CleanupPosition;
use Tidkula\Core\Api\System\MaintenanceResult;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\System\Retention;

/** @internal Indexed, resumable local work. No publisher I/O; one owner per write batch. */
final readonly class MaintenanceRepository
{
    public function __construct(
        private Database $database,
        private PublicationRepository $publications,
        private SourceRepository $sources,
    ) {}
    public function pending(DateTimeImmutable $now): bool
    {
        $db = $this->database->connection();
        $sourceTable = $this->database->table('source');
        $publicationTable = $this->database->table('publication');
        $cutoff = WireValidator::storageTime($now);
        return false !== $db->fetchOne("SELECT id FROM $sourceTable INDEXED BY {$sourceTable}_policy_due
            WHERE enabled=1 AND hide_on_failure=1 AND hidden_since IS NULL
            AND policy_due_at IS NOT NULL AND policy_due_at<=?
            ORDER BY policy_due_at,id LIMIT 1", [$now->getTimestamp()])
            || false !== $db->fetchOne(
                "SELECT id FROM $sourceTable INDEXED BY {$sourceTable}_visibility_pending
                WHERE visibility_after_id IS NOT NULL ORDER BY id LIMIT 1",
            )
            || false !== $db->fetchOne("SELECT id FROM $publicationTable INDEXED BY {$publicationTable}_export_expiry
                WHERE origin_status='active' AND export_state='updated'
                AND expires_at IS NOT NULL AND expires_at<=? ORDER BY expires_at,id LIMIT 1", [$cutoff])
            || false !== $db->fetchOne("SELECT id FROM $publicationTable INDEXED BY {$publicationTable}_expiry_restore
                WHERE origin_status='active' AND hidden_reason='expired'
                AND publication_json IS NOT NULL AND expires_at>? ORDER BY expires_at,id LIMIT 1", [$cutoff]);
    }
    public function prepare(DateTimeImmutable $now, int $budget): int
    {
        if (!$this->pending($now)) {
            return 0;
        }
        return $this->database->immediate(fn(): int => $this->reconcile($now, $budget));
    }
    /** Caller owns BEGIN IMMEDIATE. Count source deadlines, visited path rows and publication rows. */
    private function reconcile(DateTimeImmutable $now, int $budget): int
    {
        $db = $this->database->connection();
        $sourceTable = $this->database->table('source');
        $publicationTable = $this->database->table('publication');
        $used = 0;
        $due = $db->fetchFirstColumn(
            "SELECT id FROM $sourceTable INDEXED BY {$sourceTable}_policy_due
            WHERE enabled=1 AND hide_on_failure=1 AND hidden_since IS NULL
            AND policy_due_at IS NOT NULL AND policy_due_at<=? ORDER BY policy_due_at,id LIMIT ?",
            [$now->getTimestamp(), $budget],
            [ParameterType::INTEGER, ParameterType::INTEGER],
        );
        foreach ($due as $id) {
            $this->sources->applyDuePolicy((int) $id, $now);
            ++$used;
        }
        $used += $this->sources->reconcileVisibility($now, $budget - $used);
        $cutoff = WireValidator::storageTime($now);
        $deadlines = [
            'export_expiry' => "export_state='updated' AND expires_at IS NOT NULL AND expires_at<=?",
            'expiry_restore' => "hidden_reason='expired' AND publication_json IS NOT NULL AND expires_at>?",
        ];
        foreach ($deadlines as $index => $predicate) {
            if ($used >= $budget) {
                break;
            }
            $ids = $db->fetchFirstColumn(
                "SELECT id FROM $publicationTable INDEXED BY {$publicationTable}_{$index}
                WHERE origin_status='active' AND $predicate ORDER BY expires_at,id LIMIT ?",
                [$cutoff, $budget - $used],
                [ParameterType::STRING, ParameterType::INTEGER],
            );
            $this->publications->reconcile(array_fill_keys(array_map(intval(...), $ids), false), $now);
            $used += count($ids);
        }
        return $used;
    }
    public function maintain(
        DateTimeImmutable $now,
        int $budget,
        Retention $retention,
        ?CleanupPosition $after,
    ): MaintenanceResult {
        return $this->database->immediate(function () use ($now, $budget, $retention, $after): MaintenanceResult {
            $reconciled = $this->reconcile($now, $budget);
            $remaining = $budget - $reconciled;
            if (0 === $remaining || $this->pending($now)) {
                return new MaintenanceResult($reconciled, 0, 0, true, $after);
            }
            $cutoff = $retention->cutoff($now);
            if (null === $cutoff) {
                return new MaintenanceResult($reconciled, 0, 0, false);
            }
            $publicationTable = $this->database->table('publication');
            $db = $this->database->connection();
            $excluded = [];
            $values = [];
            foreach (['publication_uri' => $retention->ids, 'publisher_uri' => $retention->publishers] as $column => $keep) {
                if ([] !== $keep) {
                    $excluded[] = $column . ' NOT IN (' . implode(',', array_fill(0, count($keep), '?')) . ')';
                    array_push($values, ...array_keys($keep));
                }
            }
            if ([] !== $retention->types) {
                $membership = $this->database->table('search_membership');
                $excluded[] = "NOT EXISTS (SELECT 1 FROM $membership m WHERE m.publication_id=$publicationTable.id"
                    . " AND m.kind='type' AND m.value IN (" . implode(',', array_fill(0, count($retention->types), '?')) . '))';
                array_push($values, ...array_keys($retention->types));
            }
            $rows = $db->fetchAllAssociative(
                "SELECT id,publication_uri,publisher_uri,expires_at
                FROM $publicationTable INDEXED BY {$publicationTable}_payload_expiry
                WHERE origin_status='active' AND publication_json IS NOT NULL
                AND expires_at IS NOT NULL AND expires_at<=?"
                . (null === $after ? '' : ' AND (expires_at,id)>(?,?)')
                . ([] === $excluded ? '' : ' AND ' . implode(' AND ', $excluded)) . ' ORDER BY expires_at,id LIMIT ?',
                [$cutoff, ...(null === $after ? [] : [$after->expiresAt,$after->id]), ...$values, $remaining + 1],
                [ParameterType::STRING, ...(null === $after ? [] : [ParameterType::STRING,
                    ParameterType::INTEGER]), ...array_fill(0, count($values), ParameterType::STRING), ParameterType::INTEGER],
            );
            $more = count($rows) > $remaining;
            if ($more) {
                array_pop($rows);
            }
            $purged = 0;
            $next = null;
            foreach ($rows as $row) {
                $id = (int) $row['id'];
                $next = new CleanupPosition($row['expires_at'], $id);
                // The lock protects this state and the current retention decision. Originals are never deleted.
                $this->publications->reconcile([$id => false], $now);
                $this->publications->purgePayload($id);
                ++$purged;
            }
            return new MaintenanceResult($reconciled, count($rows), $purged, $more, $more ? $next : null);
        });
    }
}
