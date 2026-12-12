<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PDO;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Tests\Support\FlagPublisher;
use Tidkula\Core\Tests\Support\SyncHarness;

final class FlagPublisherTest extends TestCase
{
    public function testBulkTimestampsAcrossPagesAndRestartUseOnlyExistingSourceData(): void
    {
        $h = new SyncHarness();
        try {
            $publisher = new FlagPublisher(
                self::sourcePath($h),
                $h->clock,
                epoch: 'a50fd936-2ac0-42e5-b01d-b790c5cfa631',
                lagMicroseconds: 2000000,
            );
            $h->respond = fn(string $uri) => $publisher->response($uri);
            $modified = $publisher->now() - 10000000;
            for ($id = 1; $id <= 125; ++$id) {
                $publisher->put('n' . str_pad((string) $id, 4, '0', STR_PAD_LEFT), $modified);
            }
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Partial, $h->sync(maxPages: 2)->run($source)->outcome);
            self::assertCount(74, $h->snapshot()['publication']);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertCount(125, $h->snapshot()['publication']);
            self::assertSame(125, $h->change());
            $tables = $publisher->connection()->query(
                "SELECT name FROM sqlite_master WHERE type='table' ORDER BY name",
            );
            self::assertNotFalse($tables);
            self::assertSame(['event'], $tables->fetchAll(PDO::FETCH_COLUMN));
        } finally {
            $h->close();
        }
    }

    public function testAProvenSafetyLagPreventsAYoungerCommitFromSkippingAnOlderTimestamp(): void
    {
        $h = new SyncHarness();
        try {
            $path = self::sourcePath($h);
            $publisher = new FlagPublisher(
                $path,
                $h->clock,
                epoch: 'a50fd936-2ac0-42e5-b01d-b790c5cfa631',
                lagMicroseconds: 2000000,
            );
            $h->respond = fn(string $uri) => $publisher->response($uri);
            $publisher->put('a', $publisher->now() - 10000000, 'Old a');
            $publisher->put('b', $publisher->now() - 9000000, 'Old b');
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            $before = $h->source($source);
            $h->clock->modify('+1 second');
            $assigned = $publisher->now(); // Source application assigns a timestamp, then its write is delayed.
            $h->clock->modify('+1 second');
            $publisher->put('b', $publisher->now(), 'New b'); // This newer timestamp commits first.
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame($before['active_next_uri'], $h->source($source)['active_next_uri']);
            $h->clock->modify('+1 second');
            $writer = new PDO('sqlite:' . $path);
            $writer->beginTransaction();
            $statement = $writer->prepare('UPDATE event SET updated_us=?,caption=? WHERE id=?');
            $statement->execute([$assigned, 'New a', 'a']);
            $writer->commit(); // Visibility occurs exactly two seconds after assignment, within the promised lag.
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame($before['active_next_uri'], $h->source($source)['active_next_uri']);
            $h->clock->modify('+2 seconds');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame($before['active_generation'], $h->source($source)['active_generation']);
            $rows = $h->database->connection()->fetchAllAssociative(
                'SELECT publication_uri,origin_revision,publication_json FROM tidkula_publication ORDER BY publication_uri',
            );
            self::assertSame($assigned, $rows[0]['origin_revision']);
            self::assertSame('New a', json_decode($rows[0]['publication_json'])->record->name);
            self::assertSame('New b', json_decode($rows[1]['publication_json'])->record->name);
            self::assertSame(4, $h->change());
        } finally {
            $h->close();
        }
    }

    public function testFlagsEmitExplicitDeletionsAcrossPagesAndHardDeletionWithoutAMarkerStaysIndexed(): void
    {
        $h = new SyncHarness();
        try {
            $publisher = new FlagPublisher(self::sourcePath($h), $h->clock, pageSize: 1);
            $h->respond = fn(string $uri) => $publisher->response($uri);
            $modified = $publisher->now() - 10000000;
            foreach (['a', 'b', 'c'] as $name) {
                $publisher->put($name, $modified);
            }
            $source = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            $original = $h->source($source);
            $publisher->hide('a', $publisher->now());
            $publisher->hide('b', $publisher->now());
            $h->clock->modify('+3 seconds');
            self::assertSame(SyncOutcome::Partial, $h->sync(maxPages: 1)->run($source)->outcome);
            self::assertSame(2, $h->database->connection()->fetchOne(
                "SELECT count(*) FROM tidkula_publication WHERE export_state='updated'",
            ));
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame(1, $h->database->connection()->fetchOne(
                "SELECT count(*) FROM tidkula_source_item WHERE present=1",
            ));
            self::assertSame($original['feed_epoch'], $h->source($source)['feed_epoch']);
            self::assertSame($original['active_generation'], $h->source($source)['active_generation']);
            self::assertSame(5, $h->change());
            self::assertSame([SyncHarness::DESCRIPTOR], array_values(array_filter(
                $h->requests,
                static fn(string $uri): bool => str_ends_with($uri, '/service'),
            )));
            self::assertSame('active', $h->database->connection()->fetchOne(
                'SELECT origin_status FROM tidkula_publication WHERE publication_uri=?',
                [FlagPublisher::BASE . '/publications/a'],
            ));

            $publisher->hardDelete('c');
            $h->clock->modify('+3 seconds');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame(1, $h->database->connection()->fetchOne(
                "SELECT count(*) FROM tidkula_publication WHERE export_state='updated'",
            ));
            self::assertSame($original['feed_url'], $h->source($source)['feed_url']);
            self::assertSame(5, $h->change());
            // A genuine reset/compaction retains the recent flags; missing old paths retire only at completion.
            $publisher->reset('b50fd936-2ac0-42e5-b01d-b790c5cfa631');
            $h->clock->modify('+3 seconds');
            self::assertSame(SyncOutcome::Partial, $h->sync(maxPages: 1)->run($source)->outcome);
            self::assertSame($original['active_generation'], $h->source($source)['active_generation']);
            self::assertSame(1, $h->database->connection()->fetchOne(
                "SELECT count(*) FROM tidkula_publication WHERE export_state='updated'",
            ));
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            self::assertSame(0, $h->database->connection()->fetchOne(
                "SELECT count(*) FROM tidkula_publication WHERE export_state='updated'",
            ));
            self::assertSame(6, $h->change());
            $h->clock->modify('+8 days');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($source)->outcome);
            $retained = $publisher->connection()->query('SELECT count(*) FROM event WHERE is_public=0');
            self::assertNotFalse($retained);
            self::assertSame(2, $retained->fetchColumn());


        } finally {
            $h->close();
        }
    }

    private static function sourcePath(SyncHarness $h): string
    {
        $path = $h->database->connection()->getParams()['path'] ?? null;
        self::assertIsString($path);
        return dirname($path) . '/source.sqlite';
    }
}
