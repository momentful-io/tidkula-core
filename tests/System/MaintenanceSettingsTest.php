<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use InvalidArgumentException;
use LogicException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Domain\Export\FeedSettings;
use Tidkula\Core\Domain\System\Retention;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class MaintenanceSettingsTest extends TestCase
{
    /** @return iterable<string,array{string}> */
    public static function invalid(): iterable
    {
        foreach (['page0','page101','poll0','poll86401','license','negative retention','keep URI','feed batch','cleanup batch'] as $name) {
            yield $name => [$name];
        }
    }
    #[DataProvider('invalid')]
    public function testOperationalSettingsCannotDisableContractRules(string $name): void
    {
        $h = new SyncHarness();
        try {
            $this->expectException(InvalidArgumentException::class);
            match ($name) {
                'page0' => new FeedSettings(pageSize: 0),'page101' => new FeedSettings(pageSize: 101),'poll0' => new FeedSettings(pollInterval: 0),
                'poll86401' => new FeedSettings(pollInterval: 86401),
                'license' => new FeedSettings('http://terms.example/'), 'negative retention' => new Retention(-1),
                'keep URI' => new Retention(ids: ['relative']), 'feed batch' => ExportFactory::feed($h, batch: 0),
                'cleanup batch' => ExportFactory::maintenance($h, batch: 0), default => throw new LogicException('Unknown test setting.'),
            };
        } finally {
            $h->close();
        }
    }
    public function testFeedPollIntervalAcceptsBothProtocolBoundaries(): void
    {
        foreach ([1, 86400] as $seconds) {
            self::assertSame($seconds, (new FeedSettings(pollInterval: $seconds))->pollInterval);
        }
    }
    public function testConfiguredBaseReservesFullLengthContinuation(): void
    {
        $db = new Database(':memory:');
        $setup = new DatabaseSetup($db);
        $prefix = 'https://index.example/';
        $base = $prefix . str_repeat('x', 1970 - strlen($prefix));
        self::assertTrue($setup->install($base));
        $url = $db->connection()->fetchOne('SELECT feed_url FROM tidkula_feed_state');
        self::assertIsString($url);
        self::assertSame(2048, strlen($url . '?afterChangeNumber=9007199254740991'));
        $this->expectException(InvalidArgumentException::class);
        (new DatabaseSetup(new Database(':memory:')))->install($base . 'x');
    }
    public function testBoundedQueriesHaveNativeSeekPlans(): void
    {
        $h = new SyncHarness();
        try {
            $queries = [
                'publication_export_expiry' => "SELECT id FROM tidkula_publication WHERE origin_status='active' AND export_state='updated' AND expires_at IS NOT NULL AND expires_at<='+002026-12-06T12:00:00Z' ORDER BY expires_at,id LIMIT 100",
                'publication_expiry_restore' => "SELECT id FROM tidkula_publication WHERE origin_status='active' AND hidden_reason='expired' AND publication_json IS NOT NULL AND expires_at>'+002026-12-06T12:00:00Z' ORDER BY expires_at,id LIMIT 100",
                'publication_payload_expiry' => "SELECT id FROM tidkula_publication WHERE origin_status='active' AND publication_json IS NOT NULL AND expires_at IS NOT NULL AND expires_at<='+002026-12-06T12:00:00Z' AND (expires_at,id)>('+002025-01-01T00:00:00Z',1) ORDER BY expires_at,id LIMIT 100",
                'source_policy_due' => "SELECT id FROM tidkula_source WHERE enabled=1 AND hide_on_failure=1 AND hidden_since IS NULL AND policy_due_at IS NOT NULL AND policy_due_at<=1 ORDER BY policy_due_at,id LIMIT 100",
                'source_visibility_pending' => "SELECT id FROM tidkula_source WHERE visibility_after_id IS NOT NULL ORDER BY id LIMIT 1",
                'sqlite_autoindex_tidkula_source_item_1' => "SELECT generation,publication_id FROM tidkula_source_item WHERE source_id=1 AND (generation,publication_id)>('g',1) ORDER BY generation,publication_id LIMIT 100",
                'sqlite_autoindex_tidkula_publication_2' => "SELECT publication_uri FROM tidkula_publication WHERE export_change>1 ORDER BY export_change LIMIT 100",
            ];
            foreach ($queries as $index => $sql) {
                if (!str_starts_with($index, 'sqlite_')) {
                    $table = str_starts_with($index, 'source_') ? 'tidkula_source' : 'tidkula_publication';
                    $sql = str_replace('FROM ' . $table . ' WHERE', 'FROM ' . $table . ' INDEXED BY tidkula_' . $index . ' WHERE', $sql);
                }
                $plan = implode(' ', array_column($h->database->connection()->fetchAllAssociative('EXPLAIN QUERY PLAN ' . $sql), 'detail'));
                self::assertStringContainsString($index, $plan);
                self::assertStringNotContainsString('TEMP B-TREE', $plan);
            }
        } finally {
            $h->close();
        }
    }
}
