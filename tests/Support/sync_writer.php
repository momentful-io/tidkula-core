<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

use Symfony\Component\Clock\MockClock;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Domain\Protocol\FeedPosition;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository as PublicationStore;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SyncFactory;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

$path = $_SERVER['argv'][1] ?? throw new RuntimeException('Missing database path.');
$id = $_SERVER['argv'][2] ?? throw new RuntimeException('Missing source ID.');
$ready = $_SERVER['argv'][3] ?? throw new RuntimeException('Missing ready signal path.');
$release = $_SERVER['argv'][4] ?? throw new RuntimeException('Missing release signal path.');
$fetched = $_SERVER['argv'][5] ?? throw new RuntimeException('Missing fetched signal path.');
$database = new Database($path);
$database->registerFunction('tidkula_pause', static function () use ($ready, $release): int {
    if ('-' !== $ready && !is_file($ready)) {
        file_put_contents($ready, 'holding the write transaction');
        $deadline = hrtime(true) + 3_000_000_000;
        while (!is_file($release)) {
            if (hrtime(true) > $deadline) {
                throw new RuntimeException('Concurrency test release did not arrive.');
            }
            usleep(5000);
        }
    }

    return 0;
}, 0);
$source = $database->connection()->fetchAssociative('SELECT * FROM tidkula_source WHERE id = ?', [(int) $id]);
if (false === $source) {
    throw new RuntimeException('Missing test source.');
}
$clock = new MockClock('2026-12-06T12:00:00Z');
$client = new MockHttpClient(static function (string $method, string $url) use ($source, $fetched): MockResponse {
    if ('-' !== $fetched) {
        file_put_contents($fetched, 'fetched outside the write transaction');
    }
    $number = FeedPosition::fromUri($url)->modified;
    $file = match ($number) {
        0 => 'initial-1.json', 104 => 'initial-2.json', 108 => 'initial-tail.json',
        default => throw new RuntimeException('Unexpected fixture cursor.'),
    };
    $body = (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/feed/' . $file);
    $body = str_replace('https://publisher.example/date', $source['publisher_uri'], $body);

    return new MockResponse($body, ['response_headers' => ['Content-Type: application/json']]);
});
$http = new BoundedHttpClient($client);
$validator = new WireValidator();
$store = new PublicationStore($database);
$sources = SyncFactory::sources($database, $http, $validator, $store, $clock);
$result = (SyncFactory::sync($database, $sources, $store, $validator, $http, $clock))->run((int) $id);
echo json_encode($result, JSON_THROW_ON_ERROR), "\n";
exit('ok' === $result->outcome->value ? 0 : 1);
