<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use Generator;
use RuntimeException;
use Throwable;
use Tidkula\Core\Domain\Export\ExportRecord;
use Tidkula\Core\Domain\Export\ExportState;
use Tidkula\Core\Domain\Export\FeedIdentity;
use Tidkula\Core\Domain\Protocol\WireValidator;

/** @internal Feed selection uses the unique transport-order index and a bounded read snapshot. */
final readonly class FeedRepository
{
    public function __construct(private Database $database, private DatabaseSetup $setup) {}
    public function rotate(): void
    {
        $this->setup->rotateFeed();
    }

    public function identity(): FeedIdentity
    {
        $this->setup->requireInstalled();
        $row = $this->database->connection()->fetchAssociative('SELECT * FROM ' . $this->database->table(
            'feed_state',
        ) . ' WHERE id=1');
        if (false === $row) {
            throw new RuntimeException('Missing local feed state.');
        }
        return new FeedIdentity($row['feed_id'], $row['feed_url'], $row['epoch'], (int) $row['last_change']);
    }
    /** @template T
     * @param callable(): T $read
     * @return T */
    public function snapshot(callable $read): mixed
    {
        $db = $this->database->connection();
        $db->beginTransaction();
        try {
            $result = $read();
            $db->commit();
            return $result;
        } catch (Throwable $e) {
            $db->rollBack();
            throw $e;
        }
    }
    /** @return Generator<int,ExportRecord> */
    public function rows(int $after, int $limit, DateTimeImmutable $now): Generator
    {
        $publicationTable = $this->database->table('publication');
        $sourceTable = $this->database->table('source');
        $pathTable = $this->database->table('source_item');
        $cutoff = WireValidator::storageTime($now);
        $result = $this->database->connection()->executeQuery(
            "SELECT p.publication_uri,p.export_change,p.export_state,
            CASE WHEN p.export_state='updated' AND p.publication_json IS NOT NULL
                AND (p.origin_status='withdrawn' OR (p.origin_status='active'
                    AND (p.expires_at IS NULL OR p.expires_at>?)))
                AND EXISTS (SELECT 1 FROM $pathTable i JOIN $sourceTable s ON s.id=i.source_id
                    WHERE i.publication_id=p.id AND i.present=1 AND s.enabled=1
                    AND (i.generation=s.active_generation
                        OR (p.origin_status='withdrawn' AND s.pending_generation IS NOT NULL))
                    AND (p.origin_status='withdrawn' OR s.hidden_since IS NULL))
            THEN p.publication_json END AS payload FROM $publicationTable p
            WHERE p.export_change>? ORDER BY p.export_change LIMIT ?",
            [$cutoff,$after,$limit],
            [ParameterType::STRING,ParameterType::INTEGER,ParameterType::INTEGER],
        );
        foreach ($result->iterateAssociative() as $row) {
            if ('updated' === $row['export_state'] && null === $row['payload']) {
                throw new RuntimeException('Feed selection encountered an unreconciled visibility transition.');
            }
            yield new ExportRecord($row['publication_uri'], (int) $row['export_change'], ExportState::from(
                $row['export_state'],
            ), $row['payload']);
        }
    }
}
