<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SyncRaceTest extends TestCase
{
    /** @return iterable<string, array{string, bool, bool}> */
    public static function races(): iterable
    {
        foreach (['advance', 'rebuild', 'epoch', 'disable', 'remove', 'remove-and-reload'] as $action) {
            foreach ([false, true] as $terminal) {
                foreach ([false, true] as $failure) {
                    yield $action . ($terminal ? '-tail' : '-page') . ($failure ? '-failure' : '-success') => [$action, $terminal, $failure];
                }
            }
        }
    }

    #[DataProvider('races')]
    public function testDelayedResponseCannotWriteAfterItsContextChanges(string $action, bool $terminal, bool $failure): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            if ($terminal) {
                self::assertSame('ok', $h->sync()->run($id)->outcome->value);
                $h->clock->sleep(3600);
            }
            $expected = null;
            $h->respond = static function (string $uri) use ($h, $id, $action, $terminal, $failure, &$expected): MockResponse {
                $h->respond = null;
                switch ($action) {
                    case 'advance':
                        $h->sync(1)->run($id);
                        break;
                    case 'rebuild':
                        $h->sources->rebuild($id);
                        break;
                    case 'epoch':
                        $h->fixture(SyncHarness::DESCRIPTOR, 'epoch-recovery/replacement-service.json', 'application/ld+json');
                        $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
                        break;
                    case 'disable':
                        $h->database->connection()->update('tidkula_source', ['enabled' => 0, 'status' => 'disabled'], ['id' => $id]);
                        break;
                    case 'remove':
                        $h->sources->remove($id);
                        break;
                    case 'remove-and-reload':
                        $h->sources->remove($id);
                        $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
                        break;
                }
                $expected = $h->snapshot();
                $body = $terminal ? json_encode(['license' => 'https://license.example/terms', 'items' => [], 'next' => $uri], JSON_THROW_ON_ERROR)
                    : (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/feed/initial-1.json');

                return new MockResponse($failure ? '{}' : $body, ['http_code' => $failure ? 503 : 200, 'response_headers' => ['Content-Type: application/json']]);
            };
            self::assertSame('obsolete', $h->sync()->run($id)->outcome->value);
            self::assertNotNull($expected);
            self::assertSame($expected, $h->snapshot(), 'Obsolete responses must not change any of the five tables.');
        } finally {
            $h->close();
        }
    }
}
