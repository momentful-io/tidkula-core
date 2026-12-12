<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\FixtureServer;

final class FixtureServerTest extends TestCase
{
    public function testCccInitialFeedIsServedVerbatimThroughARealLocalHttpServer(): void
    {
        $server = new FixtureServer();
        try {
            $descriptor = $server->get('/date/service');
            self::assertSame(200, $descriptor['status']);
            self::assertSame('application/ld+json', $descriptor['type']);
            $document = json_decode($descriptor['body'], true, 512, JSON_THROW_ON_ERROR);
            $uri = $document['feeds'][0]['url'];
            $items = [];
            for ($page = 0; $page < 3; ++$page) {
                $parts = parse_url($uri);
                self::assertIsArray($parts);
                $path = $parts['path'] ?? null;
                self::assertIsString($path);
                $response = $server->get($path . (isset($parts['query']) ? '?' . $parts['query'] : ''));
                self::assertSame(200, $response['status']);
                self::assertSame('application/json', $response['type']);
                $file = ['initial-1', 'initial-2', 'initial-tail'][$page];
                self::assertSame(file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/feed/' . $file . '.json'), $response['body']);
                $data = json_decode($response['body'], true, 512, JSON_THROW_ON_ERROR);
                $items = array_merge($items, $data['items']);
                if (2 === $page) {
                    self::assertSame([], $data['items']);
                    self::assertSame($uri, $data['next']);
                }
                $uri = $data['next'];
            }
            self::assertCount(8, $items);
            self::assertCount(7, array_merge(...array_map(static fn(array $item): array => $item['data']['record']['relations'] ?? [], $items)));
            self::assertSame(404, $server->get('/composer.json')['status']);
            $negative = $server->get('/fixtures/examples/invalid/withdrawn-extension.json');
            self::assertSame(200, $negative['status']);
            self::assertSame(file_get_contents(DateFixtures::ROOT . '/examples/invalid/withdrawn-extension.json'), $negative['body']);
        } finally {
            $server->stop();
        }
    }

    #[DataProvider('lifecycleRoutes')]
    public function testIndependentLifecycleScenarios(string $scenario, string $path, string $fixture, int $status): void
    {
        $server = new FixtureServer($scenario);
        try {
            $response = $server->get($path);
            self::assertSame($status, $response['status']);
            self::assertSame(file_get_contents(DateFixtures::ROOT . '/examples/' . $fixture), $response['body']);
        } finally {
            $server->stop();
        }
    }

    /** @return iterable<array{string, string, string, int}> */
    public static function lifecycleRoutes(): iterable
    {
        yield ['withdrawal', '/date/feeds/c90fd936-2ac0-42e5-b01d-b790c5cfa631?afterChangeNumber=108', 'ccc-events/lifecycle/withdrawal-page.json', 200];
        yield ['expiry', '/date/feeds/d92701ad-dd58-462b-aac6-dff2ec0e0ead?afterChangeNumber=900', 'ccc-events/lifecycle/expiry-page.json', 200];
        yield ['epoch', '/date/feeds/c536d623-7bfd-4a14-98e9-16499b7ce222?afterChangeNumber=200', 'epoch-recovery/old-feed-gone.json', 410];
        yield ['epoch', '/date/feeds/6d9fd839-9aa4-46ce-a5a2-54324db016dc?afterChangeNumber=2', 'epoch-recovery/replacement-2.json', 200];
    }
}
