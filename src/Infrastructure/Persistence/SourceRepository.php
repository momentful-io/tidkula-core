<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use Doctrine\DBAL\ParameterType;
use InvalidArgumentException;
use RuntimeException;
use Symfony\Component\Uid\Uuid;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Feed\FeedDescriptor;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Source\Diagnostics;
use Tidkula\Core\Api\Source\SourceInfo;
use Tidkula\Core\Api\Source\SourceStatus;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Sync\PreparedPublication;
use Tidkula\Core\Domain\Sync\ReceivedFeedResponse;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Domain\Sync\SourceState;

/** @internal Source snapshots, acquisition paths and their atomic progress commits. */
final readonly class SourceRepository
{
    public function __construct(
        private Database $database,
        private PublicationRepository $publications,
        private SourcePolicy $policy = new SourcePolicy(),
        private int $visibilityBatch = 100,
    ) {
        if ($visibilityBatch < 1) {
            throw new InvalidArgumentException('expiry.maintenance_batch must be positive.');
        }
    }

    public function ready(): void
    {
        (new DatabaseSetup($this->database))->requireInstalled();
    }

    public function get(int $id): ?SourceState
    {
        $row = $this->database->connection()->fetchAssociative(
            'SELECT * FROM ' . $this->database->table('source') . ' WHERE id = ?',
            [$id],
        );
        return false === $row ? null : Rows::source($row);
    }

    public function byDescriptor(string $uri): ?SourceState
    {
        $row = $this->database->connection()->fetchAssociative(
            'SELECT * FROM ' . $this->database->table('source') . ' WHERE descriptor_uri = ?',
            [$uri],
        );
        return false === $row ? null : Rows::source($row);
    }

    /** @return list<SourceState> */
    public function all(): array
    {
        return array_map(Rows::source(...), $this->database->connection()->fetchAllAssociative(
            'SELECT * FROM ' . $this->database->table('source') . ' ORDER BY id',
        ));
    }

    /** @return list<SourceStatus> */
    public function status(bool $detail = true, bool $debug = false): array
    {
        return array_map(
            static fn(array $row): SourceStatus => Rows::status($row, $detail, $debug),
            $this->database->connection()->fetchAllAssociative(
                'SELECT id,publisher_uri,publisher_name,feed_url,enabled,status,'
                . 'last_attempt_at,last_success_at,consecutive_failures,'
                . 'retry_after_at,hidden_since,last_error_code,last_error_detail,last_error_debug FROM '
                . $this->database->table('source') . ' ORDER BY id',
            ),
        );
    }

    /** Must be rechecked under the owning write lock; equality is by complete snapshot value. */
    public function isCurrent(SourceState $captured): bool
    {
        return $captured->enabled && $this->get($captured->id) == $captured;
    }

    public function admit(
        ?SourceState $captured,
        string $descriptor,
        string $publisher,
        ?string $selected,
        FeedDescriptor $feed,
        DateTimeImmutable $now,
        ?Text $name = null,
        ?string $url = null,
    ): int {
        return $this->database->immediate(function () use (
            $captured,
            $descriptor,
            $publisher,
            $selected,
            $feed,
            $now,
            $name,
            $url,
        ): int {
            $table = $this->database->table('source');
            $db = $this->database->connection();
            if (null === $captured) {
                if (false !== $db->fetchOne('SELECT id FROM ' . $table
                    . ' WHERE descriptor_uri = ? OR publisher_uri = ?', [$descriptor, $publisher])) {
                    throw new InvalidDocument(
                        'source-configuration',
                        'Another source already binds this descriptor or publisher.',
                    );
                }
                $db->insert($table, [
                    'descriptor_uri' => $descriptor, 'publisher_uri' => $publisher, 'configured_feed_id' => $selected,
                    'publisher_name' => self::nameJson($name), 'publisher_url' => $url,
                    'descriptor_checked_at' => WireValidator::storageTime($now),
                    'feed_id' => $feed->id, 'feed_url' => $feed->url, 'feed_epoch' => $feed->epoch,
                    'feed_min_cursor' => 0, 'poll_interval' => $feed->pollInterval,
                    'pending_generation' => Uuid::v4()->toRfc4122(), 'pending_next_uri' => $feed->url,
                    'monitor_started_at' => WireValidator::storageTime($now),
                    'hide_on_failure' => (int) $this->policy->hideUnreachable,
                    'failure_threshold' => $this->policy->failureThreshold,
                    'stale_after_seconds' => $this->policy->staleAfterSeconds,
                ]);
                return (int) $db->lastInsertId();
            }
            if (!$this->isCurrent($captured)) {
                throw new InvalidDocument('obsolete-source', 'Source changed while its descriptor was fetched.');
            }
            $this->applyFeed($captured, $feed, $selected);
            if (null !== $name) {
                $this->database->updateChanged(
                    'source',
                    $this->stored($captured->id),
                    ['publisher_name' => self::nameJson($name)],
                );
            }
            $this->database->updateChanged(
                'source',
                $this->stored($captured->id),
                ['descriptor_checked_at' => WireValidator::storageTime($now), 'publisher_url' => $url],
            );
            $this->applyPolicy($captured->id, $this->policy, $now);
            return $captured->id;
        });
    }

    public function recover(
        SourceState $captured,
        FeedDescriptor $feed,
        ?Text $name = null,
        ?DateTimeImmutable $checkedAt = null,
        ?string $url = null,
    ): ?SourceState {
        return $this->database->immediate(function () use ($captured, $feed, $name, $checkedAt, $url): ?SourceState {
            if (!$this->isCurrent($captured)) {
                return null;
            }
            $this->applyFeed($captured, $feed, $captured->configuredFeedId);
            if (null !== $name) {
                $this->database->updateChanged(
                    'source',
                    $this->stored($captured->id),
                    ['publisher_name' => self::nameJson($name)],
                );
            }
            if (null !== $checkedAt) {
                $this->database->updateChanged(
                    'source',
                    $this->stored($captured->id),
                    ['descriptor_checked_at' => WireValidator::storageTime($checkedAt), 'publisher_url' => $url],
                );
            }
            return $this->get($captured->id);
        });
    }

    public function rebuild(int $id, DateTimeImmutable $now): void
    {
        $this->database->immediate(function () use ($id, $now): void {
            $source = $this->get($id);
            if (null === $source || !$source->enabled) {
                throw new InvalidArgumentException('An enabled source is required for a rebuild.');
            }
            $affected = $this->publicationIds($id);
            $this->database->updateChanged('source', $this->stored($id), [
                'pending_generation' => Uuid::v4()->toRfc4122(), 'pending_next_uri' => $source->feedUrl,
                'status' => 'partial', 'retry_after_at' => null, 'last_error_code' => null,
            ]);
            $this->publications->reconcile($affected, $now);
        });
    }

    public function remove(int $id, DateTimeImmutable $now): void
    {
        $this->database->immediate(function () use ($id, $now): void {
            if (null === $this->get($id)) {
                throw new InvalidArgumentException('Unknown source.');
            }
            $affected = $this->publicationIds($id);
            $this->database->connection()->delete($this->database->table('source_item'), ['source_id' => $id]);
            $this->database->connection()->delete($this->database->table('source'), ['id' => $id]);
            $this->publications->reconcile($affected, $now, 'source-removed');
        });
    }

    /** @return array<int, bool> */
    public function publicationIds(int $sourceId): array
    {
        $ids = $this->database->connection()->fetchFirstColumn('SELECT DISTINCT publication_id FROM '
            . $this->database->table('source_item') . ' WHERE source_id = ?', [$sourceId]);
        return array_fill_keys(array_map(intval(...), $ids), false);
    }

    /** Caller owns the write transaction; every visited path consumes budget.
     * An optional source ID limits a sync completion to its own bounded first step. */
    public function reconcileVisibility(DateTimeImmutable $now, int $budget, ?int $sourceId = null): int
    {
        $db = $this->database->connection();
        $sourceTable = $this->database->table('source');
        $used = 0;
        while ($used < $budget) {
            $row = $db->fetchAssociative(
                "SELECT id,active_generation,pending_generation,visibility_after_generation,visibility_after_id
                FROM $sourceTable INDEXED BY {$sourceTable}_visibility_pending
                WHERE visibility_after_id IS NOT NULL"
                . (null === $sourceId ? '' : ' AND id=?') . ' ORDER BY id LIMIT 1',
                null === $sourceId ? [] : [$sourceId],
            );
            if (false === $row) {
                break;
            }
            $paths = $db->fetchAllAssociative(
                'SELECT generation,publication_id FROM '
                . $this->database->table('source_item') . ' WHERE source_id=? AND (generation,publication_id)>(?,?)'
                . ' ORDER BY generation,publication_id LIMIT ?',
                [(int) $row['id'], $row['visibility_after_generation'],
                    (int) $row['visibility_after_id'], $budget - $used],
                [ParameterType::INTEGER, ParameterType::STRING,
                    ParameterType::INTEGER, ParameterType::INTEGER],
            );
            if ([] === $paths) {
                $db->update(
                    $sourceTable,
                    ['visibility_after_generation' => null,'visibility_after_id' => null],
                    ['id' => $row['id']],
                );
                ++$used;
                continue;
            }
            $this->publications->reconcile(array_fill_keys(array_map(static fn(
                array $row,
            ): int => (int) $row['publication_id'], $paths), false), $now);
            // Completed replacement paths retire with the same bounded scan. Incomplete scans keep all routes.
            if (null === $row['pending_generation']) {
                foreach ($paths as $path) {
                    if ($path['generation'] !== $row['active_generation']) {
                        $db->delete($this->database->table('source_item'), [
                            'source_id' => $row['id'],'generation' => $path['generation'],
                            'publication_id' => $path['publication_id']]);
                    }
                }
            }
            $last = $paths[array_key_last($paths)];
            $db->update(
                $sourceTable,
                ['visibility_after_generation' => $last['generation'],
                    'visibility_after_id' => $last['publication_id']],
                ['id' => $row['id']],
            );
            $used += count($paths);
        }
        return $used;
    }

    /** @param list<PreparedPublication|null> $prepared */
    public function applyPage(
        SourceState $captured,
        ReceivedFeedResponse $page,
        array $prepared,
        DateTimeImmutable $attempt,
        DateTimeImmutable $now,
    ): ?SourceState {
        return $this->database->immediate(function () use ($captured, $page, $prepared, $attempt, $now): ?SourceState {
            if (!$this->isCurrent($captured)) {
                return null;
            }
            $generation = $captured->pendingGeneration ?? $captured->activeGeneration
                ?? throw new RuntimeException('Source has no acquisition generation.');
            $affected = [];
            foreach ($page->items as $index => $item) {
                try {
                    $observed = $this->publications->observe($captured, $generation, $item, $prepared[$index]);
                } catch (InvalidDocument $error) {
                    throw new InvalidDocument(
                        $error->reason,
                        $error->getMessage(),
                        'item ' . ($index + 1) . '; pointer /items/' . $index,
                    );
                }
                $affected[$observed->id] = ($affected[$observed->id] ?? false) || $observed->changed;
            }
            $terminal = [] === $page->items;
            $values = ['last_attempt_at' => WireValidator::storageTime($attempt), 'last_error_code' => null,
                'last_error_detail' => null, 'last_error_debug' => null,
                'status' => $terminal ? 'ok' : 'partial', 'retry_after_at' => null, 'license_uri' => $page->license];
            if ($terminal) {
                if (null !== $captured->pendingGeneration && null === $captured->hiddenSince) {
                    $affected += $this->publicationIds($captured->id);
                }
                $values = ['last_success_at' => WireValidator::storageTime($now), 'consecutive_failures' => 0,
                    'hidden_since' => null, 'policy_due_at' => null,
                    'visibility_after_generation' => null !== $captured->hiddenSince ? ''
                        : (null !== $captured->pendingGeneration ? null : $captured->visibilityAfterGeneration),
                    'visibility_after_id' => null !== $captured->hiddenSince ? 0
                        : (null !== $captured->pendingGeneration ? null : $captured->visibilityAfterId),
                    'retry_after_at' => WireValidator::storageTime(
                        $now->modify('+' . $captured->pollInterval . ' seconds'),
                    ),
                    'active_generation' => $generation, 'active_next_uri' => $page->next,
                    'pending_generation' => null, 'pending_next_uri' => null] + $values;
            } else {
                $values[null !== $captured->pendingGeneration ? 'pending_next_uri' : 'active_next_uri'] = $page->next;
            }
            $this->database->updateChanged('source', $this->stored($captured->id), $values);
            $this->publications->reconcile($affected, $now);
            if ($terminal && null !== $captured->pendingGeneration && null === $captured->hiddenSince) {
                $this->database->connection()->executeStatement('DELETE FROM ' . $this->database->table('source_item')
                    . ' WHERE source_id = ? AND generation <> ?', [$captured->id, $generation]);
            }
            if ($terminal && null !== $captured->hiddenSince) {
                $this->reconcileVisibility($now, $this->visibilityBatch, $captured->id);
            }
            return $this->get($captured->id);
        });
    }

    public function partial(
        SourceState $captured,
        DateTimeImmutable $attempt,
        ?string $reason,
        bool $wait,
        Diagnostics $diagnostics,
        DateTimeImmutable $now,
    ): bool {
        return $this->database->immediate(function () use (
            $captured,
            $attempt,
            $reason,
            $wait,
            $diagnostics,
            $now,
        ): bool {
            if (!$this->isCurrent($captured)) {
                return false;
            }
            $this->database->updateChanged('source', $this->stored($captured->id), [
                'status' => 'partial', 'last_attempt_at' => WireValidator::storageTime($attempt),
                'last_error_code' => $reason, 'last_error_detail' => $diagnostics->detail,
                'last_error_debug' => $diagnostics->debug,
                'retry_after_at' => $wait ? WireValidator::storageTime(
                    $now->modify('+' . $captured->pollInterval . ' seconds'),
                ) : null,
            ]);
            return true;
        });
    }

    public function failure(
        SourceState $captured,
        DateTimeImmutable $attempt,
        string $reason,
        int $failures,
        int $delay,
        Diagnostics $diagnostics,
        DateTimeImmutable $now,
    ): bool {
        return $this->database->immediate(function () use (
            $captured,
            $attempt,
            $reason,
            $failures,
            $delay,
            $diagnostics,
            $now,
        ): bool {
            if (!$this->isCurrent($captured)) {
                return false;
            }
            $this->database->updateChanged('source', $this->stored($captured->id), [
                'status' => 'error', 'last_attempt_at' => WireValidator::storageTime($attempt),
                'last_error_code' => $reason, 'consecutive_failures' => $failures,
                'last_error_detail' => $diagnostics->detail, 'last_error_debug' => $diagnostics->debug,
                'retry_after_at' => WireValidator::storageTime($now->modify('+' . $delay . ' seconds')),
            ]);
            $this->applyDuePolicy($captured->id, $now);
            return true;
        });
    }

    /** Apply administrator changes without changing sync attempt/success/failure bookkeeping. */
    public function configurePolicy(SourceState $captured, DateTimeImmutable $now): ?SourceState
    {
        $values = $this->policyValues($captured, $this->policy, $now);
        if ($captured->hideOnFailure === $this->policy->hideUnreachable
            && $captured->failureThreshold === $this->policy->failureThreshold
            && $captured->staleAfterSeconds === $this->policy->staleAfterSeconds
            && $captured->policyDueAt === $values['policy_due_at'] && !array_key_exists('hidden_since', $values)) {
            return $captured;
        }
        return $this->database->immediate(function () use ($captured, $now): ?SourceState {
            if (!$this->isCurrent($captured)) {
                return null;
            }
            $this->database->updateChanged(
                'source',
                $this->stored($captured->id),
                ['descriptor_checked_at' => WireValidator::storageTime($now)],
            );
            $this->applyPolicy($captured->id, $this->policy, $now);
            return $this->get($captured->id);
        });
    }
    /** Caller holds the owning lock. Uses stored policy, never silently reconfigures on a public read. */
    public function applyDuePolicy(int $id, DateTimeImmutable $now): void
    {
        $source = $this->get($id) ?? throw new RuntimeException('Source disappeared during policy work.');
        $this->applyPolicy($id, new SourcePolicy(
            $source->hideOnFailure,
            $source->failureThreshold,
            $source->staleAfterSeconds,
        ), $now);
    }
    private function applyPolicy(int $id, SourcePolicy $policy, DateTimeImmutable $now): void
    {
        $stored = $this->stored($id);
        $this->database->updateChanged('source', $stored, $this->policyValues(Rows::source($stored), $policy, $now));
    }
    /** @return array<string,mixed> */
    private function policyValues(SourceState $source, SourcePolicy $policy, DateTimeImmutable $now): array
    {
        $values = ['hide_on_failure' => (int) $policy->hideUnreachable,'failure_threshold' => $policy->failureThreshold,
            'stale_after_seconds' => $policy->staleAfterSeconds];
        if (!$policy->hideUnreachable && $source->hideOnFailure && null !== $source->hiddenSince) {
            // Explicitly disabling the opt-in policy permits restoration. A descriptor/partial success never does.
            return $values + ['hidden_since' => null,'policy_due_at' => null,
                'visibility_after_generation' => '','visibility_after_id' => 0];
        }
        $due = $policy->deadline($source);
        if (null !== $due && $due <= $now->getTimestamp()) {
            return $values + ['hidden_since' => WireValidator::storageTime($now),'policy_due_at' => null,
                'visibility_after_generation' => '','visibility_after_id' => 0];
        }
        return $values + ['policy_due_at' => $due];
    }

    private function applyFeed(SourceState $old, FeedDescriptor $feed, ?string $selected): void
    {
        $changes = [$old->feedId !== $feed->id, $old->feedUrl !== $feed->url, $old->feedEpoch !== $feed->epoch];
        if (in_array(true, $changes, true) && in_array(false, $changes, true)) {
            throw new InvalidDocument(
                'invalid-epoch',
                'A replacement generation must change epoch, feed ID and URL together.',
            );
        }
        $values = ['configured_feed_id' => $selected, 'poll_interval' => $feed->pollInterval];
        if ($changes[0]) {
            $values += ['feed_id' => $feed->id, 'feed_url' => $feed->url, 'feed_epoch' => $feed->epoch,
                'pending_generation' => Uuid::v4()->toRfc4122(), 'pending_next_uri' => $feed->url,
                'status' => 'partial', 'retry_after_at' => null, 'last_error_code' => null];
        }
        $this->database->updateChanged('source', $this->stored($old->id), $values);
    }

    private static function nameJson(?Text $name): ?string
    {
        return null === $name ? null : (new CanonicalJson())->encode($name->value ?? (object) $name->variants);
    }

    /** @return array<string, mixed> */
    private function stored(int $id): array
    {
        return $this->database->connection()->fetchAssociative('SELECT * FROM '
            . $this->database->table('source') . ' WHERE id = ?', [$id])
            ?: throw new RuntimeException('Source disappeared inside its owning write transaction.');
    }
    /**
     * @return list<SourceInfo>
     */
    public function info(): array
    {
        $this->ready();
        return array_map(
            static fn(
                array $source,
            ): SourceInfo => new SourceInfo(
                (int) $source['id'],
                $source['publisher_uri'],
                (bool) $source['enabled'],
                null === $source['last_attempt_at'] ? null : new DateTimeImmutable(
                    $source['last_attempt_at'],
                ),
                null === $source['last_success_at'] ? null : new DateTimeImmutable($source['last_success_at']),
                (int) $source['consecutive_failures'],
                $source['last_error_code'],
                Rows::text($source['publisher_name']),
                url: $source['publisher_url'],
            ),
            $this->database->connection()->fetchAllAssociative(
                'SELECT id, publisher_uri, publisher_name, publisher_url, enabled, last_attempt_at,'
                . ' last_success_at, consecutive_failures, last_error_code FROM ' . $this->database->table('source')
                . ' ORDER BY publisher_uri',
            ),
        );
    }

}
