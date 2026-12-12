<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Symfony\Component\HttpClient {
    // Test-process-only system resolver substitute; never touches public DNS.
    /** @return list<string> */
    function gethostbynamel(string $hostname): array
    {
        $GLOBALS['tidkula_dns_calls'][] = $hostname;
        return ['8.8.8.8'];
    }
}

namespace {
    require __DIR__ . '/../../vendor/autoload.php';

    use Symfony\Component\HttpClient\MockHttpClient;
    use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
    use Symfony\Component\HttpClient\Response\MockResponse;
    use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
    use Tidkula\Core\Tests\Support\DateFixtures;
    use Tidkula\Core\Tests\Support\SyncFactory;
    use Tidkula\Core\Tests\Support\SyncHarness;

    $GLOBALS['tidkula_dns_calls'] = [];
    $h = new SyncHarness();
    $pins = [];
    $transport = new MockHttpClient(static function (string $method, string $url, array $options) use (&$pins): MockResponse {
        $pins[] = $options['resolve']['publisher.example'] ?? null;
        $file = match ($url) {
            SyncHarness::DESCRIPTOR => 'publisher-service.json',
            SyncHarness::FEED => 'feed/initial-1.json',
            SyncHarness::FEED . '?afterChangeNumber=104' => 'feed/initial-2.json',
            SyncHarness::FEED . '?afterChangeNumber=108' => 'feed/initial-tail.json',
            default => throw new RuntimeException('Unexpected local fixture request.'),
        };
        return new MockResponse(
            (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/' . $file),
            ['response_headers' => ['Content-Type: ' . (str_contains($url, '/service') ? 'application/ld+json' : 'application/json')]],
        );
    });
    $http = new BoundedHttpClient(new NoPrivateNetworkHttpClient($transport, BoundedHttpClient::BLOCKED_SUBNETS));
    $sources = SyncFactory::sources($h->database, $http, $h->validator, $h->store, $h->clock);
    $sync = SyncFactory::sync($h->database, $sources, $h->store, $h->validator, $http, $h->clock);
    try {
        $id = $sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $counts = [count($GLOBALS['tidkula_dns_calls'])];
        $outcomes = [$sync->run($id)->outcome->value];
        $counts[] = count($GLOBALS['tidkula_dns_calls']);
        $outcomes[] = $sync->run($id)->outcome->value; // Waiting causes no DNS operation.
        $counts[] = count($GLOBALS['tidkula_dns_calls']);
        $h->clock->modify('+1 day');
        $outcomes[] = $sync->run($id)->outcome->value;
        $counts[] = count($GLOBALS['tidkula_dns_calls']);
        echo json_encode(['counts' => $counts, 'outcomes' => $outcomes, 'pins' => $pins], JSON_THROW_ON_ERROR);
    } finally {
        $h->close();
    }
}
