<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Tests\Support\FixtureServer;
use Tidkula\Core\Tests\Support\LoopbackClient;

final class HttpBoundaryTest extends TestCase
{
    /** @return iterable<array{string}> */
    public static function privateAddresses(): iterable
    {
        foreach (['127.0.0.1', '10.0.0.1', '172.16.0.1', '192.168.1.1', '169.254.169.254', '100.100.100.200',
            '0.0.0.0', '224.0.0.1', '192.0.0.1', '192.88.99.1', '[100::1]', '[ff00::1]', '[::1]', '[::]', '[fe80::1]', '[fc00::1]', '[::ffff:127.0.0.1]',
            '[64:ff9b::a9fe:a9fe]', '[2002:7f00:1::1]'] as $address) {
            yield [$address];
        }
    }

    #[DataProvider('privateAddresses')]
    public function testPrivateAddressIsBlockedBeforeTransport(string $address): void
    {
        $calls = 0;
        $transport = new MockHttpClient(static function () use (&$calls): MockResponse {
            ++$calls;
            return new MockResponse('{}', ['response_headers' => ['Content-Type: application/json']]);
        });
        try {
            (new BoundedHttpClient(new NoPrivateNetworkHttpClient($transport, BoundedHttpClient::BLOCKED_SUBNETS)))->get('https://' . $address . '/feed');
            self::fail('A private target was accepted.');
        } catch (FetchException) {
            self::assertSame(0, $calls);
        }
    }

    public function testDnsResultIsPinnedAndActualPrimaryIpIsChecked(): void
    {
        $calls = 0;
        $transport = new MockHttpClient(static function (string $method, string $uri, array $options) use (&$calls): MockResponse {
            ++$calls;
            self::assertSame('8.8.8.8', $options['resolve']['publisher.example']);
            self::assertSame(0, $options['max_redirects']);
            self::assertSame('', $options['proxy']);
            self::assertSame('*', $options['no_proxy']);
            self::assertTrue($options['verify_peer']);
            self::assertTrue($options['verify_host']);
            ($options['on_progress'])(0, 0, ['primary_ip' => '127.0.0.1', 'url' => $uri]);

            return new MockResponse('{}');
        });
        $guard = (new NoPrivateNetworkHttpClient($transport, BoundedHttpClient::BLOCKED_SUBNETS))->withOptions(['resolve' => ['publisher.example' => '8.8.8.8']]);
        try {
            (new BoundedHttpClient($guard))->get('https://publisher.example/feed');
            self::fail('An unexpected private connection IP was accepted.');
        } catch (FetchException) {
            self::assertSame(1, $calls);
        }
    }

    public function testActualConnectionAlsoAppliesTheMinimumVersionRangeSupplement(): void
    {
        $calls = 0;
        $transport = new MockHttpClient(static function (string $method, string $url, array $options) use (&$calls): MockResponse {
            ++$calls;
            ($options['on_progress'])(0, 0, ['primary_ip' => '224.0.0.1', 'url' => $url]);

            return new MockResponse('{}', ['response_headers' => ['Content-Type: application/json']]);
        });
        try {
            (new BoundedHttpClient(new NoPrivateNetworkHttpClient($transport, BoundedHttpClient::BLOCKED_SUBNETS)))->get('https://8.8.8.8/feed');
            self::fail('A disallowed primary address reached the caller.');
        } catch (FetchException) {
            self::assertSame(1, $calls);
        }
    }

    public function testResponseBudgetMustAcceptTheTransferredPageCapacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new BoundedHttpClient(new MockHttpClient(), maxResponseBytes: 2097151);
    }

    /** @return iterable<string, array{string, int}> */
    public static function oversizedResponses(): iterable
    {
        foreach (['huge', 'gzip'] as $path) {
            yield $path . ' default budget' => [$path, 2097152];
            yield $path . ' larger budget' => [$path, 4194304];
        }
    }

    #[DataProvider('oversizedResponses')]
    public function testRawAndDecompressedResponsesAreBounded(string $path, int $bytes): void
    {
        $server = new FixtureServer(router: dirname(__DIR__) . '/Fixtures/http-boundary/router.php');
        try {
            $client = new BoundedHttpClient(new LoopbackClient($server->baseUri()), maxResponseBytes: $bytes);
            $this->expectException(2097152 === $bytes ? FetchException::class : InvalidDocument::class);
            $uri = 'https://publisher.example/' . $path;
            $response = $client->get($uri);
            (new WireValidator(maxInputBytes: $bytes))->validate($response->body, 'feedResponse', $uri);
        } finally {
            $server->stop();
        }
    }

    public function testPaddedPageAtTheTransferredLimitIsAccepted(): void
    {
        $server = new FixtureServer(router: dirname(__DIR__) . '/Fixtures/http-boundary/router.php');
        try {
            $uri = 'https://publisher.example/padded';
            $response = (new BoundedHttpClient(new LoopbackClient($server->baseUri())))->get($uri);
            self::assertSame(2097152, strlen($response->body));
            $page = (new WireValidator())->validate($response->body, 'feedResponse', $uri);
            self::assertSame([], $page->items);
        } finally {
            $server->stop();
        }
    }

    public function testRequestHasATotalDeadline(): void
    {
        $server = new FixtureServer(router: dirname(__DIR__) . '/Fixtures/http-boundary/router.php');
        $started = hrtime(true);
        try {
            $client = new BoundedHttpClient(new LoopbackClient($server->baseUri()), timeoutSeconds: 0.05);
            try {
                $client->get('https://publisher.example/delay');
                self::fail('A stalled response did not time out.');
            } catch (FetchException) {
                self::assertLessThan(0.5, (hrtime(true) - $started) / 1e9);
            }
        } finally {
            $server->stop();
        }
    }

    public function testRedirectIsReturnedWithoutFetchingTheLocation(): void
    {
        $server = new FixtureServer(router: dirname(__DIR__) . '/Fixtures/http-boundary/router.php');
        try {
            $response = (new BoundedHttpClient(new LoopbackClient($server->baseUri())))->get('https://publisher.example/redirect');
            self::assertSame(302, $response->status);
        } finally {
            $server->stop();
        }
    }
}
