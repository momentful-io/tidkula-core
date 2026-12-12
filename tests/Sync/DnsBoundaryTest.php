<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Process\Process;

final class DnsBoundaryTest extends TestCase
{
    public function testEachHostIsResolvedOncePerRunAndPinsAreSharedAcrossItsPages(): void
    {
        $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Support/dns_cache_probe.php']);
        $process->mustRun();
        $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
        self::assertSame([1, 2, 2, 3], $result['counts']);
        self::assertSame(['ok', 'waiting', 'ok'], $result['outcomes']);
        self::assertCount(5, $result['pins']);
        self::assertSame(['8.8.8.8'], array_unique($result['pins']));
    }
}
