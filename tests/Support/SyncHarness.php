<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Closure;
use Random\Engine\Mt19937;
use Random\Randomizer;
use RuntimeException;
use stdClass;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Sync\Projection;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository as PublicationStore;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** Fixed clock and local-only HTTP fixtures, with a fresh on-disk database per test. */
final class SyncHarness
{
    public const PUBLISHER = 'https://publisher.example/date';
    public const DESCRIPTOR = self::PUBLISHER . '/service';
    public const FEED = self::PUBLISHER . '/feeds/c90fd936-2ac0-42e5-b01d-b790c5cfa631';
    public readonly Database $database;
    public readonly MockClock $clock;
    public readonly Sources $sources;
    public readonly BoundedHttpClient $http;
    public readonly WireValidator $validator;
    public readonly PublicationStore $store;
    private readonly string $directory;
    /** @var list<string> */
    public array $requests = [];
    /** @var Closure(string, array<string, mixed>): ?MockResponse|null */
    public ?Closure $respond = null;
    /** @var array<string, array{body: string, status: int, headers: list<string>}> */
    private array $routes = [];

    public function __construct(private readonly SourcePolicy $policy = new SourcePolicy(), private readonly int $visibilityBatch = 100)
    {
        $this->directory = sys_get_temp_dir() . '/tidkula-sync-' . bin2hex(random_bytes(8));
        $this->database = new Database($this->directory . '/index.sqlite');
        (new DatabaseSetup($this->database))->install('https://index.example/date');
        $this->clock = new MockClock('2026-12-06T12:00:00Z');
        $client = new MockHttpClient(function (string $method, string $url, array $options): MockResponse {
            if ('GET' !== $method) {
                throw new TransportException('Only GET is allowed by this fixture.');
            }
            $this->requests[] = $url;
            if (null !== $this->respond && null !== ($response = ($this->respond)($url, $options))) {
                return $response;
            }
            $route = $this->routes[$url] ?? throw new TransportException('No local fixture for this URI.');

            return new MockResponse($route['body'], ['http_code' => $route['status'], 'response_headers' => $route['headers']]);
        });
        $this->http = new BoundedHttpClient($client);
        $this->validator = new WireValidator();
        $this->store = new PublicationStore($this->database);
        $this->sources = new Sources(new SourceRepository($this->database, $this->store, $this->policy, $this->visibilityBatch), $this->http, new Documents($this->validator), $this->clock);
        $this->fixture(self::DESCRIPTOR, 'ccc-events/publisher-service.json', 'application/ld+json');
        $this->fixture(self::FEED, 'ccc-events/feed/initial-1.json');
        $this->fixture(self::FEED . '?afterChangeNumber=104', 'ccc-events/feed/initial-2.json');
        $this->fixture(self::FEED . '?afterChangeNumber=108', 'ccc-events/feed/initial-tail.json');
    }

    public function sync(int $maxPages = 100, float $maxSeconds = 60, bool $errorDetail = true, bool $debug = false, int $descriptorRefreshSeconds = 259200): SourceSync
    {
        return new SourceSync(
            new SourceRepository($this->database, $this->store, $this->policy, $this->visibilityBatch),
            $this->sources,
            new Projection(),
            new Documents($this->validator),
            $this->http,
            $this->clock,
            $maxPages,
            $maxSeconds,
            random: new Randomizer(new Mt19937(1)),
            errorDetail: $errorDetail,
            debug: $debug,
            descriptorRefreshSeconds: $descriptorRefreshSeconds,
        );
    }

    public function fixture(string $uri, string $file, string $type = 'application/json'): void
    {
        $this->set($uri, (string) file_get_contents(DateFixtures::ROOT . '/examples/' . $file), type: $type);
    }

    /** @param list<string> $headers */
    public function set(string $uri, string $body, int $status = 200, string $type = 'application/json', array $headers = []): void
    {
        $this->routes[$uri] = ['body' => $body, 'status' => $status, 'headers' => ['Content-Type: ' . $type, ...$headers]];
    }

    /** @param list<stdClass> $items */
    public function page(string $uri, array $items): void
    {
        $next = [] === $items ? $uri : explode('?', $uri)[0] . '?afterChangeNumber=' . $items[array_key_last($items)]->modified;
        $this->set($uri, json_encode(['license' => 'https://license.example/terms', 'next' => $next, 'items' => $items], JSON_THROW_ON_ERROR));
    }

    public function publication(string $name): stdClass
    {
        return $this->validator->validate((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publications/' . $name . '.json'));
    }

    public function updated(stdClass $p, int $modified): stdClass
    {
        return (object) ['id' => $p->id, 'kind' => 'date-publication', 'modified' => $modified, 'state' => 'updated', 'data' => $p];
    }

    /** @return array<string, mixed> */
    public function row(string $name): array
    {
        return $this->database->connection()->fetchAssociative('SELECT * FROM ' . $this->database->table('publication') . ' WHERE publication_uri = ?', [self::PUBLISHER . '/publications/' . $name]) ?: [];
    }

    /** @return array<string, list<array<string, mixed>>> */
    public function snapshot(bool $includeSource = true): array
    {
        $rows = [];
        foreach (['source', 'publication', 'source_item', 'relation', 'feed_state', 'search_membership'] as $name) {
            if ('source' !== $name || $includeSource) {
                $rows[$name] = $this->database->connection()->fetchAllAssociative('SELECT * FROM ' . $this->database->table($name) . ('search_membership' === $name ? ' ORDER BY kind, value, publication_id' : ' ORDER BY rowid'));
            }
        }

        return $rows;
    }

    public function change(): int
    {
        return (int) $this->database->connection()->fetchOne('SELECT last_change FROM ' . $this->database->table('feed_state'));
    }

    /** @return array<string, mixed> */
    public function source(int $id): array
    {
        return $this->database->connection()->fetchAssociative('SELECT * FROM ' . $this->database->table('source') . ' WHERE id=?', [$id]) ?: throw new RuntimeException('Expected an existing test source.');
    }

    public function close(): void
    {
        $this->database->connection()->close();
        (new Filesystem())->remove($this->directory);
    }
}
