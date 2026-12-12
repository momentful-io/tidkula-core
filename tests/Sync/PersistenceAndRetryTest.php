<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Console\Tester\CommandTester;
use Tidkula\Core\Adapter\Command\StatusCommand;
use Tidkula\Core\Adapter\Command\SyncCommand;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class PersistenceAndRetryTest extends TestCase
{
    private SyncHarness $h;

    protected function setUp(): void
    {
        $this->h = new SyncHarness();
    }

    protected function tearDown(): void
    {
        $this->h->close();
    }

    public function testIdlePollAndExactPageReplayOnlyWriteSourceBookkeeping(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $db = $this->h->database->connection();
        $db->executeStatement('CREATE TEMP TABLE writes (table_name TEXT)');
        foreach (['source', 'publication', 'source_item', 'relation', 'feed_state'] as $name) {
            foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
                $db->executeStatement('CREATE TEMP TRIGGER audit_' . $name . '_' . $event
                    . ' AFTER ' . $event . ' ON tidkula_' . $name
                    . " BEGIN INSERT INTO writes VALUES ('" . $name . "'); END");
            }
        }
        $before = $this->h->snapshot(false);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(['source'], $db->fetchFirstColumn('SELECT table_name FROM writes'));
        self::assertSame($before, $this->h->snapshot(false));

        // Replay the exact previously observed pages, including upstream counters.
        $db->update('tidkula_source', ['active_next_uri' => SyncHarness::FEED, 'retry_after_at' => null], ['id' => $id]);
        $db->executeStatement('DELETE FROM writes');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(['source'], $db->fetchFirstColumn('SELECT DISTINCT table_name FROM writes'));
        self::assertSame($before, $this->h->snapshot(false));

        $db->executeStatement('DELETE FROM writes');
        self::assertSame($id, $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER));
        self::assertSame(['source'], $db->fetchFirstColumn('SELECT table_name FROM writes'));
        self::assertSame(
            $this->h->clock->now()->format('Y-m-d\TH:i:s\Z'),
            (new DateTimeImmutable($this->h->source($id)['descriptor_checked_at']))->format('Y-m-d\TH:i:s\Z'),
        );
        self::assertSame($before, $this->h->snapshot(false));
    }

    public function testRecoveryWithChangedPollIntervalCountsAndBacksOffAgainstTheReplacementSnapshot(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=108', '{}', 410);
        $this->h->clock->modify('+1 day');
        self::assertSame('recovery-pending', $this->h->sync()->run($id)->error);
        $descriptor = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
        ++$descriptor->feeds[0]->pollInterval;
        $this->h->set(SyncHarness::DESCRIPTOR, json_encode($descriptor, JSON_THROW_ON_ERROR), type: 'application/ld+json');
        $this->h->clock->modify('+1 day');
        $result = $this->h->sync()->run($id);
        self::assertSame('error', $result->outcome->value);
        self::assertSame('recovery-no-replacement', $result->error);
        self::assertSame(1, $this->h->source($id)['consecutive_failures']);
        self::assertSame($descriptor->feeds[0]->pollInterval, $this->h->source($id)['poll_interval']);
        self::assertNotNull($this->h->source($id)['retry_after_at']);
    }

    public function testCompletedCatchupReconcilesASmallSourceWithinTheBoundedFirstStep(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $this->h->database->immediate(function () use ($id): void {
            $this->h->database->connection()->update('tidkula_source', [
                'hidden_since' => WireValidator::storageTime($this->h->clock->now()),
            ], ['id' => $id]);
            $this->h->store->reconcile($this->h->sources->publicationIds($id), $this->h->clock->now());
        });
        self::assertSame(16, $this->h->change());
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(24, $this->h->change());
        self::assertNull($this->h->source($id)['hidden_since']);
        self::assertSame(8, $this->h->database->connection()->fetchOne(
            "SELECT COUNT(*) FROM tidkula_publication WHERE export_state = 'updated'",
        ));
    }

    public function testSchemaCauseIsPersistedAndShownWithoutPayloadAndClearedOnSuccess(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $p = $this->h->publication('39c3-opening');
        $p->revision = 'secret-payload-with-credentials';
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $sync = new CommandTester(new SyncCommand(SourceFactory::api($this->h, $this->h->sync(debug: true))));
        self::assertSame(1, $sync->execute([]));
        $line = json_decode(trim($sync->getDisplay()), true, 32, JSON_THROW_ON_ERROR);
        $source = $this->h->source($id);
        self::assertSame('invalid-structure', $source['last_error_code']);
        self::assertSame($source['last_error_detail'], $line['last_error_detail']);
        self::assertStringContainsString('HTTP 200', $line['last_error_detail']);
        self::assertStringContainsString('item 1', $line['last_error_detail']);
        self::assertStringContainsString('keyword type', $line['last_error_detail']);
        self::assertStringContainsString('/items/0/data/revision', $line['last_error_detail']);
        self::assertStringContainsString('InvalidDocument', $line['last_error_debug']);
        self::assertStringContainsString('WireValidator.php:', $line['last_error_debug']);
        self::assertLessThanOrEqual(1024, strlen($line['last_error_detail']));
        self::assertLessThanOrEqual(16384, strlen($line['last_error_debug']));
        self::assertStringNotContainsString('secret-payload', $sync->getDisplay());
        $status = new CommandTester(new StatusCommand(SourceFactory::api($this->h)));
        self::assertSame(0, $status->execute([]));
        self::assertStringContainsString('last_error_detail', $status->getDisplay());
        self::assertStringNotContainsString('secret-payload', $status->getDisplay());
        $this->h->page(SyncHarness::FEED, []);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync(debug: true)->run($id)->outcome->value);
        self::assertNull($this->h->source($id)['last_error_detail']);
        self::assertNull($this->h->source($id)['last_error_debug']);
    }

    public function testDisabledDetailAndProductionDebugAreNullEvenAfterADebugFailure(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, '{}', 503);
        self::assertNotNull($this->h->sync(debug: true)->run($id)->diagnostics->debug);
        $this->h->clock->modify('+1 day');
        $result = $this->h->sync(errorDetail: false)->run($id);
        self::assertSame('http-503', $result->error);
        self::assertNull($result->diagnostics->detail);
        self::assertNull($result->diagnostics->debug);
        self::assertNull($this->h->source($id)['last_error_detail']);
        self::assertNull($this->h->source($id)['last_error_debug']);
    }

    public function testSemanticErrorKeepsItsItemPositionAfterATransportDeletion(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $p = $this->h->publication('39c3-opening');
        $p->record->time->timezone = 'Mars/Olympus';
        $deleted = (object) ['id' => SyncHarness::PUBLISHER . '/missing', 'kind' => 'date-publication',
            'modified' => 1, 'state' => 'deleted'];
        $this->h->page(SyncHarness::FEED, [$deleted, $this->h->updated($p, 2)]);
        $result = $this->h->sync()->run($id);
        self::assertSame('invalid-timezone', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('item 2', $result->diagnostics->detail);
        self::assertStringNotContainsString('Mars/Olympus', $result->diagnostics->detail);
        self::assertSame([], $this->h->snapshot()['publication']);
    }

    public function testStatusMasksHistoricalDiagnosticsWhenDisabledWithoutWriting(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, '{}', 503);
        $this->h->sync(debug: true)->run($id);
        $before = $this->h->snapshot();
        self::assertNotNull($before['source'][0]['last_error_debug']);
        $status = new CommandTester(new StatusCommand(SourceFactory::api($this->h), errorDetail: false));
        self::assertSame(0, $status->execute([]));
        $row = json_decode($status->getDisplay(), true, 32, JSON_THROW_ON_ERROR)[0];
        self::assertNull($row['last_error_detail']);
        self::assertNull($row['last_error_debug']);
        self::assertSame($before, $this->h->snapshot());
        $debugStatus = new CommandTester(new StatusCommand(SourceFactory::api($this->h, debug: true), debug: true));
        self::assertSame(0, $debugStatus->execute([]));
        $row = json_decode($debugStatus->getDisplay(), true, 32, JSON_THROW_ON_ERROR)[0];
        self::assertSame($before['source'][0]['last_error_debug'], $row['last_error_debug']);
    }

    public function testHigherRevisionAddsOnlyNewRelationsAndKeepsUnchangedPairs(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $db = $this->h->database->connection();
        $db->executeStatement('CREATE TEMP TABLE relation_writes (operation TEXT)');
        foreach (['INSERT', 'UPDATE', 'DELETE'] as $event) {
            $db->executeStatement('CREATE TEMP TRIGGER relations_' . $event . ' AFTER ' . $event
                . " ON tidkula_relation BEGIN INSERT INTO relation_writes VALUES ('" . $event . "'); END");
        }
        $p = $this->h->publication('39c3-opening');
        $p->revision = 2;
        $p->record->relations[] = (object) ['predicate' => 'https://schema.org/about', 'target' => 'https://external.example/topic'];
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [$this->h->updated($p, 109)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=109', []);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame(['INSERT'], $db->fetchFirstColumn('SELECT operation FROM relation_writes'));
        self::assertSame(8, $db->fetchOne('SELECT COUNT(*) FROM tidkula_relation'));
        self::assertSame(9, $this->h->change());
    }

    public function testUnsafeObjectKeysAreRedactedFromSchemaPointers(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $p = $this->h->publication('39c3-opening');
        $p->record->name = (object) ['en' => 'ok', 'https://user:password@example.org' => []];
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $result = $this->h->sync(debug: true)->run($id);
        self::assertSame('invalid-structure', $result->error);
        self::assertStringNotContainsString('password', json_encode($result, JSON_THROW_ON_ERROR));

        $p = $this->h->publication('39c3-opening');
        $p->extensions = (object) ['urn:test:opaque' => (object) ['1234567890123456' => 9007199254740992]];
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $this->h->clock->modify('+1 day');
        $result = $this->h->sync(debug: true)->run($id);
        self::assertSame('unsafe-number', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('item 1', $result->diagnostics->detail);
        self::assertStringNotContainsString('1234567890123456', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('9007199254740992', json_encode($result, JSON_THROW_ON_ERROR));
    }

    public function testVanishedSourceIsSkippedAndUnexpectedFailureDoesNotStopLaterSources(): void
    {
        $first = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $second = $this->otherSource('second');
        $third = $this->otherSource('third');
        $this->h->respond = function (string $uri) use ($second): null {
            if (SyncHarness::FEED === $uri) {
                $this->h->sources->remove($second);
                throw new RuntimeException('https://user:secret@example.org token=PAYLOAD ' . str_repeat('x', 20000));
            }
            return null;
        };
        $command = new CommandTester(new SyncCommand(SourceFactory::api($this->h, $this->h->sync(debug: true))));
        self::assertSame(1, $command->execute([]));
        $lines = array_map(
            static fn(string $line): array => json_decode($line, true, 32, JSON_THROW_ON_ERROR),
            explode("\n", trim($command->getDisplay())),
        );
        self::assertSame([$first, $second, $third], array_column($lines, 'source'));
        self::assertSame(['error', 'skipped', 'ok'], array_column($lines, 'outcome'));
        self::assertSame(RuntimeException::class, $lines[0]['exception']);
        self::assertSame('internal-error', $this->h->source($first)['last_error_code']);
        self::assertSame(1, $this->h->source($first)['consecutive_failures']);
        self::assertSame('ok', $this->h->source($third)['status']);
        self::assertStringNotContainsString('secret', $command->getDisplay());
        self::assertStringNotContainsString('PAYLOAD', $this->h->source($first)['last_error_debug']);
    }

    private function otherSource(string $name): int
    {
        $descriptor = str_replace(
            'publisher.example',
            $name . '.example',
            (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'),
        );
        $publisher = str_replace('publisher.example', $name . '.example', SyncHarness::PUBLISHER);
        $this->h->set($publisher . '/service', $descriptor, type: 'application/ld+json');
        $this->h->page(str_replace('publisher.example', $name . '.example', SyncHarness::FEED), []);

        return $this->h->sources->load($publisher . '/service', $publisher);
    }
}
