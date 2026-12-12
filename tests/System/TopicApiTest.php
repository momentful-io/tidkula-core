<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\System\SystemApi;
use Tidkula\Core\Tests\Support\CoreKernel;

final class TopicApiTest extends TestCase
{
    public function testTheEntryPointAndIndependentAliasesShareTheSameTopics(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-topics-' . bin2hex(random_bytes(6));
        $kernel = new CoreKernel($directory);
        try {
            $kernel->boot();
            $container = $kernel->getContainer();
            $core = $container->get(Core::class);
            self::assertInstanceOf(Core::class, $core);
            self::assertSame($container->get(SourceApi::class), $core->sources());
            self::assertSame($container->get(SearchApi::class), $core->search());
            self::assertSame($container->get(FeedApi::class), $core->feed());
            self::assertSame($container->get(SystemApi::class), $core->system());
            self::assertFalse($container->has('tidkula_core.database'));
            self::assertFalse($container->has('tidkula_core.command.dev_fixtures'));
            self::assertFalse(is_file($directory . '/index.sqlite'));
            self::assertTrue($core->system()->setup('https://index.example/date'));
            self::assertSame([], $core->sources()->list());
            self::assertSame([], $core->feed()->describe()->feeds);
        } finally {
            $kernel->shutdown();
            (new Filesystem())->remove($directory);
            restore_exception_handler();
        }
    }
}
