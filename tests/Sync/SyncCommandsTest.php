<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\FixtureServer;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SyncCommandsTest extends TestCase
{
    /** @return iterable<string, array{?bool, bool}> */
    public static function diagnosticModes(): iterable
    {
        yield 'default detail and debug' => [null, true];
        yield 'detail and production debug' => [true, false];
        yield 'no detail, debug' => [false, true];
        yield 'neither field' => [false, false];
    }

    #[DataProvider('diagnosticModes')]
    public function testConfiguredDiagnosticsAndKernelDebugControlActualFailedSync(?bool $detail, bool $debug): void
    {
        $server = new FixtureServer();
        $directory = sys_get_temp_dir() . '/tidkula-diagnostics-' . bin2hex(random_bytes(8));
        $handler = get_exception_handler();
        $config = null === $detail ? [] : ['diagnostics' => ['error_detail' => $detail]];
        $kernel = new CoreKernel($directory, $config, $server->baseUri(), $debug);
        try {
            $kernel->boot();
            $app = new Application($kernel);
            $container = $kernel->testContainer();
            $setup = $container->get(DatabaseSetup::class);
            self::assertInstanceOf(DatabaseSetup::class, $setup);
            $setup->install('https://index.example/date');
            $sources = $container->get(Sources::class);
            self::assertInstanceOf(Sources::class, $sources);
            $id = $sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            // The page is valid but belongs to a different exact publisher identity.
            $database = $container->get(Database::class);
            self::assertInstanceOf(Database::class, $database);
            $database->connection()->update('tidkula_source', [
                'publisher_uri' => 'https://publisher.example/another-publisher',
            ], ['id' => $id]);
            $sync = new CommandTester($app->find('tidkula:sync'));
            self::assertSame(1, $sync->execute([]));
            $source = $sources->get($id);
            self::assertNotNull($source);
            self::assertSame('provenance', $source->lastErrorCode);
            self::assertSame($detail ?? true, null !== $source->lastErrorDetail);
            self::assertSame($debug, null !== $source->lastErrorDebug);
            $result = json_decode(trim($sync->getDisplay()), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame('2026-12-06T12:00:00Z', $result['time']);
            self::assertSame($source->lastErrorDetail, $result['last_error_detail']);
            self::assertSame($source->lastErrorDebug, $result['last_error_debug']);
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            $server->stop();
            (new Filesystem())->remove($directory);
        }
    }

    public function testConfiguredSourcesCanBeLoadedSyncedInspectedRebuiltAndRemovedThroughTheHost(): void
    {
        $server = new FixtureServer();
        $directory = sys_get_temp_dir() . '/tidkula-cli-' . bin2hex(random_bytes(8));
        $exceptionHandler = get_exception_handler();
        $kernel = new CoreKernel($directory, ['sources' => [['descriptor' => SyncHarness::DESCRIPTOR, 'publisher' => SyncHarness::PUBLISHER]]], $server->baseUri());
        try {
            $app = new Application($kernel);
            $setup = new CommandTester($app->find('tidkula:setup'));
            self::assertFileDoesNotExist($directory . '/index.sqlite');
            self::assertSame(0, $setup->execute(['public-base-uri' => 'https://index.example/date']));
            $load = new CommandTester($app->find('tidkula:source:load'));
            self::assertSame(0, $load->execute([]));
            $loadAgain = new CommandTester($app->find('tidkula:source:load'));
            self::assertSame(0, $loadAgain->execute([]));
            self::assertStringContainsString('Publisher 1: https://publisher.example/date', $loadAgain->getDisplay());
            $sync = new CommandTester($app->find('tidkula:sync'));
            self::assertSame(0, $sync->execute([]));
            self::assertStringContainsString('"outcome":"ok"', $sync->getDisplay());
            $db = $kernel->testContainer()->get(Database::class);
            self::assertInstanceOf(Database::class, $db);
            self::assertSame(8, $db->connection()->fetchOne('SELECT COUNT(*) FROM tidkula_publication'));
            $status = new CommandTester($app->find('tidkula:status'));
            self::assertSame(0, $status->execute([]));
            $rows = json_decode($status->getDisplay(), true, 32, JSON_THROW_ON_ERROR);
            self::assertCount(1, $rows);
            self::assertSame('ok', $rows[0]['status']);
            self::assertNotNull($rows[0]['last_success_at']);
            self::assertSame(0, $sync->execute(['source-id' => '1']));
            self::assertStringContainsString('"outcome":"waiting"', $sync->getDisplay());
            $rebuild = new CommandTester($app->find('tidkula:source:rebuild'));
            self::assertSame(0, $rebuild->execute(['source-id' => '1']));
            self::assertSame(0, $sync->execute(['source-id' => '1']));
            self::assertSame(8, $db->connection()->fetchOne('SELECT last_change FROM tidkula_feed_state'));
            $remove = new CommandTester($app->find('tidkula:source:remove'));
            self::assertSame(0, $remove->execute(['source-id' => '1']));
            self::assertSame(0, $db->connection()->fetchOne('SELECT COUNT(*) FROM tidkula_source'));
            self::assertSame(8, $db->connection()->fetchOne('SELECT COUNT(*) FROM tidkula_publication WHERE origin_revision = 1 AND export_state = ?', ['deleted']));
        } finally {
            $kernel->shutdown();
            if ($exceptionHandler !== get_exception_handler()) {
                restore_exception_handler();
            }
            $server->stop();
            (new Filesystem())->remove($directory);
        }
    }
}
