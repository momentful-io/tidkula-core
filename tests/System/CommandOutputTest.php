<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Console\Tester\CommandTester;
use Tidkula\Core\Adapter\Command\MaintenanceCommand;
use Tidkula\Core\Adapter\Command\SyncCommand;
use Tidkula\Core\Api\Source\Diagnostics;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Api\Source\SyncResult;
use Tidkula\Core\Api\System\CleanupPosition;
use Tidkula\Core\Api\System\MaintenanceResult;
use Tidkula\Core\Api\System\SystemApi;

final class CommandOutputTest extends TestCase
{
    public function testSyncLinesKeepResultFieldsAndUtcTimeForFailuresAndSuccess(): void
    {
        $clock = new MockClock('2026-12-06T15:00:00+03:00');
        $sources = $this->createMock(SourceApi::class);
        $sources->expects(self::never())->method('status');
        $sources->expects(self::exactly(3))->method('sync')->willReturnCallback(static fn(int $id): SyncResult => match ($id) {
            1 => new SyncResult(SyncOutcome::Ok, 2, 8),
            2 => new SyncResult(SyncOutcome::Error, 1, 4, 'provenance', new Diagnostics('detail', 'trace')),
            default => throw new RuntimeException('Private failure'),
        });
        $tester = new CommandTester(new SyncCommand($sources, $clock));
        $expected = [
            1 => ['outcome' => 'ok', 'pages' => 2, 'items' => 8, 'error' => null, 'last_error_detail' => null, 'last_error_debug' => null],
            2 => ['outcome' => 'error', 'pages' => 1, 'items' => 4, 'error' => 'provenance', 'last_error_detail' => 'detail', 'last_error_debug' => 'trace'],
            3 => ['outcome' => 'error', 'error' => 'internal-error', 'exception' => RuntimeException::class, 'last_error_detail' => null, 'last_error_debug' => null],
        ];
        foreach ($expected as $id => $fields) {
            self::assertSame(1 === $id ? 0 : 1, $tester->execute(['source-id' => (string) $id]));
            $lines = preg_split('/\R/', trim($tester->getDisplay()));
            self::assertIsArray($lines);
            self::assertCount(1, $lines);
            $row = json_decode($lines[0], true, 32, JSON_THROW_ON_ERROR);
            self::assertSame(['time' => '2026-12-06T12:00:0' . ($id - 1) . 'Z', 'source' => $id] + $fields, $row);
            $clock->modify('+1 second');
        }
    }

    /** @return iterable<string, array{MaintenanceResult, list<string>}> */
    public static function maintenanceOutput(): iterable
    {
        yield 'completed pass' => [new MaintenanceResult(0, 0, 0, false), [
            'time=2026-12-06T12:00:00Z reconciled=0 examined=0 purged=0 more=no',
        ]];
        yield 'continuation' => [new MaintenanceResult(2, 5, 3, true, new CleanupPosition('+002026-12-01T00:00:00Z', 7)), [
            'time=2026-12-06T12:00:00Z reconciled=2 examined=5 purged=3 more=yes',
            'time=2026-12-06T12:00:00Z Continue: --after-expiry=+002026-12-01T00:00:00Z --after-id=7',
        ]];
    }

    /** @param list<string> $expected */
    #[DataProvider('maintenanceOutput')]
    public function testMaintenanceTimesEveryLineWithoutChangingCountsOrContinuation(MaintenanceResult $result, array $expected): void
    {
        $system = $this->createMock(SystemApi::class);
        $system->expects(self::once())->method('maintain')->with(null)->willReturn($result);
        $tester = new CommandTester(new MaintenanceCommand($system, new MockClock('2026-12-06T07:00:00-05:00')));
        self::assertSame(0, $tester->execute([]));
        self::assertSame($expected, preg_split('/\R/', trim($tester->getDisplay())));
    }
}
