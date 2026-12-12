<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use PHPUnit\Framework\TestCase;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\ClockConsumer;
use Tidkula\Core\Tests\Support\CoreKernel;

final class BootstrapTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testCoreBootsWithoutUiAndOnlyAnExplicitCommandCreatesTheIndex(): void
    {
        self::mockTime('2026-12-06T12:00:00Z');
        $exceptionHandler = get_exception_handler();
        $directory = sys_get_temp_dir() . '/tidkula-core-' . bin2hex(random_bytes(8));
        $kernel = new CoreKernel($directory);
        try {
            $kernel->boot();
            $container = $kernel->testContainer();
            self::assertFalse($container->has('twig'));
            self::assertFalse(class_exists('App\\Kernel'));
            self::assertInstanceOf(Database::class, $container->get(Database::class));
            self::assertInstanceOf(DatabaseSetup::class, $setup = $container->get(DatabaseSetup::class));
            self::assertFalse($setup->isInstalled());
            self::assertFileDoesNotExist($directory . '/index.sqlite');

            $consumer = $container->get(ClockConsumer::class);
            self::assertInstanceOf(ClockConsumer::class, $consumer);
            $clock = $consumer->clock;
            self::assertInstanceOf(Clock::class, $clock);
            self::assertSame($clock, $consumer->psrClock);
            self::assertSame('2026-12-06T12:00:00+00:00', $clock->now()->format(DATE_ATOM));
            self::mockTime('+1 day');
            self::assertSame('2026-12-07T12:00:00+00:00', $consumer->psrClock->now()->format(DATE_ATOM));

            $application = new Application($kernel);
            $command = new CommandTester($application->find('tidkula:setup'));
            self::assertSame(0, $command->execute(['public-base-uri' => 'https://index.example/date']));
            self::assertTrue($setup->isInstalled());
            self::assertFileExists($directory . '/index.sqlite');
            self::assertSame(0, $command->execute(['public-base-uri' => 'https://index.example/date']));
            self::assertStringContainsString('already set up', $command->getDisplay());
        } finally {
            $kernel->shutdown();
            // FrameworkBundle 7.4 registers a process-wide exception handler on boot.
            if ($exceptionHandler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }
}
