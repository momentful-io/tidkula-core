<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\Config\Definition\Exception\InvalidConfigurationException;
use Symfony\Component\EventDispatcher\EventDispatcherInterface;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Adapter\EventListener\DiscoverySubscriber;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Domain\Export\FeedSettings;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Tests\Support\CoreKernel;

final class SettingsTest extends TestCase
{
    /** @return iterable<string, array{array<string, mixed>, class-string}> */
    public static function invalidSettings(): iterable
    {
        yield 'env timeout zero' => [['http' => ['timeout_seconds' => '%env(float:TIDKULA_INVALID_SETTING)%']], Sources::class];
        yield 'env pages zero' => [['sync' => ['max_pages' => '%env(int:TIDKULA_INVALID_SETTING)%']], SourceSync::class];
        yield 'descriptor refresh zero' => [['sync' => ['descriptor_refresh_seconds' => 0]], SourceSync::class];
        yield 'descriptor refresh negative' => [['sync' => ['descriptor_refresh_seconds' => -1]], SourceSync::class];
        yield 'descriptor refresh env' => [['sync' => ['descriptor_refresh_seconds' => '%env(int:TIDKULA_INVALID_SETTING)%']], SourceSync::class];
        yield 'time zero' => [['sync' => ['max_seconds' => 0]], SourceSync::class];
        yield 'retry order' => [['sync' => ['retry_delay_seconds' => 60, 'max_retry_delay_seconds' => 59]], SourceSync::class];
        yield 'search lifetime' => [['search' => ['cursor_lifetime_seconds' => 0]], Search::class];
        yield 'probe zero' => [['search' => ['probe_rows' => 0]], Search::class];
        yield 'probe negative' => [['search' => ['probe_rows' => -1]], Search::class];
        yield 'probe overflow' => [['search' => ['probe_rows' => PHP_INT_MAX]], Search::class];
        yield 'probe env' => [['search' => ['probe_rows' => '%env(int:TIDKULA_INVALID_SETTING)%']], Search::class];
        yield 'public retry zero' => [['search' => ['unavailable_retry_after_seconds' => 0]], DiscoverySubscriber::class];
        yield 'public retry negative' => [['search' => ['unavailable_retry_after_seconds' => -1]], DiscoverySubscriber::class];
        yield 'public retry env' => [['search' => ['unavailable_retry_after_seconds' => '%env(int:TIDKULA_INVALID_SETTING)%']], DiscoverySubscriber::class];
        yield 'search work budget' => [['search' => ['work_budget' => 99]], Search::class];
        foreach (['', str_repeat('𝄞', 257), ['EN' => 'Wrong tag'], [], ['en' => ''], 17] as $index => $name) {
            yield 'service name ' . $index => [['service' => ['name' => $name]], FeedApi::class];
            yield 'source display name ' . $index => [['sources' => [['descriptor' => 'https://publisher.example/service',
                'publisher' => 'https://publisher.example', 'display_name' => $name]]], SourceApi::class];
        }
    }

    /** @return iterable<array{int,bool}> */
    public static function pollIntervals(): iterable
    {
        yield [0, false];
        yield [1, true];
        yield [86400, true];
        yield [86401, false];
    }

    #[DataProvider('pollIntervals')]
    public function testFeedPollIntervalConfigurationMatchesDescriptorBounds(int $seconds, bool $valid): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-poll-setting-' . bin2hex(random_bytes(6));
        $handler = get_exception_handler();
        $kernel = new CoreKernel($directory, ['feed' => ['license_uri' => 'https://index.example/terms', 'poll_interval' => $seconds]]);
        try {
            if (!$valid) {
                $this->expectException(InvalidConfigurationException::class);
            }
            $kernel->boot();
            $settings = $kernel->testContainer()->get('tidkula_core.feed_settings');
            self::assertInstanceOf(FeedSettings::class, $settings);
            self::assertSame($seconds, $settings->pollInterval);
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }

    /** @return iterable<string, array{int, bool, bool}> */
    public static function responseBudgets(): iterable
    {
        yield 'literal below' => [2097151, false, false];
        yield 'literal boundary' => [2097152, false, true];
        yield 'env below' => [2097151, true, false];
        yield 'env boundary' => [2097152, true, true];
        yield 'larger general budget' => [4194304, false, true];
    }

    #[DataProvider('responseBudgets')]
    public function testHttpResponseCapacityIsCheckedAtStartupAfterResolvingEnv(int $bytes, bool $env, bool $valid): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-response-setting-' . bin2hex(random_bytes(6));
        $previous = getenv('TIDKULA_HTTP_BYTE_BUDGET');
        putenv('TIDKULA_HTTP_BYTE_BUDGET=' . $bytes);
        $handler = get_exception_handler();
        $kernel = new CoreKernel($directory, ['http' => ['max_response_bytes' => $env ? '%env(int:TIDKULA_HTTP_BYTE_BUDGET)%' : $bytes]]);
        try {
            if (!$valid) {
                $this->expectException(InvalidArgumentException::class);
            }
            $kernel->boot();
            self::assertInstanceOf(Sources::class, $kernel->testContainer()->get(Sources::class));
            self::assertFileDoesNotExist($directory . '/index.sqlite');
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            putenv(false === $previous ? 'TIDKULA_HTTP_BYTE_BUDGET' : 'TIDKULA_HTTP_BYTE_BUDGET=' . $previous);
            (new Filesystem())->remove($directory);
        }
    }

    /** @param array<string, mixed> $configuration @param class-string $service */
    #[DataProvider('invalidSettings')]
    public function testInvalidLiteralAndEnvSettingsFailBeforeCreatingAnIndex(array $configuration, string $service): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-settings-' . bin2hex(random_bytes(8));
        $previous = getenv('TIDKULA_INVALID_SETTING');
        putenv('TIDKULA_INVALID_SETTING=0');
        $handler = get_exception_handler();
        $kernel = new CoreKernel($directory, $configuration);
        try {
            $kernel->boot();
            try {
                if (DiscoverySubscriber::class === $service) {
                    $dispatcher = $kernel->testContainer()->get('event_dispatcher');
                    self::assertInstanceOf(EventDispatcherInterface::class, $dispatcher);
                    $dispatcher->getListeners('kernel.response');
                } else {
                    $kernel->testContainer()->get($service);
                }
                self::fail('An invalid operational setting was accepted.');
            } catch (InvalidArgumentException) {
                self::assertFileDoesNotExist($directory . '/index.sqlite');
            }
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            putenv(false === $previous ? 'TIDKULA_INVALID_SETTING' : 'TIDKULA_INVALID_SETTING=' . $previous);
            (new Filesystem())->remove($directory);
        }
    }
}
