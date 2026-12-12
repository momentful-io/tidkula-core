<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Export;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Psr\Log\AbstractLogger;
use RuntimeException;
use Stringable;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Clock\Test\ClockSensitiveTrait;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\HttpKernelInterface;
use Symfony\Component\HttpKernel\Log\Logger;
use Throwable;
use Tidkula\Core\Adapter\Controller\DiscoveryController;
use Tidkula\Core\Adapter\EventListener\DiscoverySubscriber;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class DiscoveryTest extends TestCase
{
    use ClockSensitiveTrait;

    public function testDatabaseAndEscapedFailuresKeepThrowableCausesInOperatorLogs(): void
    {
        $logger = new class extends AbstractLogger {
            /** @var list<Throwable> */
            public array $errors = [];

            /** @param array<string, mixed> $context */
            public function log($level, string|Stringable $message, array $context = []): void
            {
                if (($context['exception'] ?? null) instanceof Throwable) {
                    $this->errors[] = $context['exception'];
                }
            }
        };
        $h = new SyncHarness();
        try {
            $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'log-test');
            $controller = new DiscoveryController($search, ExportFactory::feed($h), new Responses(), new CanonicalJson(), $logger);
            $h->database->connection()->executeStatement('ALTER TABLE tidkula_publication RENAME COLUMN time_kind TO broken');
            $response = $controller->searchResponse(Request::create('https://index.example/date/search'));
            self::assertSame(503, $response->getStatusCode());
            $this->assertNoOperatorDetails((string) $response->getContent());
            self::assertCount(1, $logger->errors);
            self::assertStringContainsString('time_kind', $logger->errors[0]->getMessage());
            self::assertStringNotContainsString('time_kind', (string) $response->getContent());
            $h->database->connection()->executeStatement('ALTER TABLE tidkula_feed_state RENAME COLUMN id TO broken');
            $response = $controller->descriptorResponse(Request::create('https://index.example/date/service'));
            self::assertSame(503, $response->getStatusCode());
            $this->assertNoOperatorDetails((string) $response->getContent());
            self::assertCount(2, $logger->errors);
            self::assertNotNull($logger->errors[1]->getPrevious());
            $failure = new RuntimeException('Private adapter failure');
            $event = new ExceptionEvent(
                new CoreKernel('/unused-log-test'),
                Request::create('/date/search'),
                HttpKernelInterface::MAIN_REQUEST,
                $failure,
            );
            $event->getRequest()->attributes->set('_tidkula_discovery', true);
            (new DiscoverySubscriber($logger))->exception($event);
            self::assertSame($failure, $logger->errors[2]);
            self::assertStringNotContainsString('Private adapter failure', (string) $event->getResponse()?->getContent());
            $this->assertNoOperatorDetails((string) $event->getResponse()?->getContent());
            $stream = fopen('php://memory', 'w+');
            if (false === $stream) {
                self::fail('Cannot open the local operator-log probe.');
            }
            (new DiscoverySubscriber(new Logger('error', $stream)))->exception($event);
            rewind($stream);
            self::assertStringContainsString('Private adapter failure', (string) stream_get_contents($stream));
            fclose($stream);
        } finally {
            $h->close();
        }
    }

    /** @return iterable<array{string, bool}> */
    public static function environments(): iterable
    {
        yield ['dev', true];
        yield ['test', false];
        yield ['prod', false];
    }

    public function testControllerConstructionFailuresStillHaveCorsNoStoreAndNoPrivateTrace(): void
    {
        $handler = get_exception_handler();
        $directory = sys_get_temp_dir() . '/tidkula-unavailable-' . bin2hex(random_bytes(6));
        $kernel = new CoreKernel($directory, ['search' => ['work_budget' => 99]]);
        try {
            foreach (['service', 'search'] as $path) {
                $response = $kernel->handle(Request::create('https://index.example/date/' . $path));
                self::assertSame(503, $response->getStatusCode());
                self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
                $this->assertNoOperatorDetails((string) $response->getContent());
                self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
                self::assertSame('Link, Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
                self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                self::assertStringNotContainsString('InvalidArgumentException', (string) $response->getContent());
                self::assertStringNotContainsString($directory, (string) $response->getContent());
            }
            self::assertFileDoesNotExist($directory . '/index.sqlite');
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }

    #[DataProvider('environments')]
    public function testFixtureLoaderIsRegisteredOnlyInDevAndSearchHttpWorksWithoutUi(string $environment, bool $dev): void
    {
        self::mockTime('2026-12-06T12:00:00Z');
        $handler = get_exception_handler();
        $directory = sys_get_temp_dir() . '/tidkula-discovery-http-' . bin2hex(random_bytes(6));
        $kernel = new CoreKernel($directory, debug: false, environment: $environment);
        try {
            $kernel->boot();
            $app = new Application($kernel);
            self::assertSame($dev, $app->has('tidkula:dev:fixtures'));
            $response = $kernel->handle(Request::create('https://index.example/date/service'));
            self::assertSame(503, $response->getStatusCode());
            $this->assertNoOperatorDetails((string) $response->getContent());
            self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
            self::assertFileDoesNotExist($directory . '/index.sqlite');
            $setup = $kernel->testContainer()->get(DatabaseSetup::class);
            self::assertInstanceOf(DatabaseSetup::class, $setup);
            $setup->install('https://index.example/date');
            if ($dev) {
                $loader = new CommandTester($app->find('tidkula:dev:fixtures'));
                self::assertSame(0, $loader->execute([]));
                self::assertStringContainsString('items=8', $loader->getDisplay());
                self::assertSame(0, $loader->execute([]));
            }
            $database = $kernel->testContainer()->get(Database::class);
            self::assertInstanceOf(Database::class, $database);
            $database->connection()->executeStatement('PRAGMA query_only = ON');
            $validator = new WireValidator();
            foreach (['service' => 'descriptorResponse', 'search' => 'searchResponse'] as $path => $kind) {
                $response = $kernel->handle(Request::create(
                    'https://index.example/date/' . $path,
                    server: ['HTTP_ORIGIN' => 'https://browser.example'],
                ));
                self::assertSame(200, $response->getStatusCode(), (string) $response->getContent());
                self::assertSame('application/ld+json; charset=utf-8', $response->headers->get('Content-Type'));
                self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
                self::assertSame('Link, Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
                self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
                self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                $wire = $validator->validate((string) $response->getContent(), $kind);
                if ('descriptorResponse' === $kind) {
                    self::assertSame(['index'], $wire->roles);
                    self::assertFalse(isset($wire->feeds));
                    self::assertSame([WireValidator::BASE . 'profiles/core/0.0.1',
                        WireValidator::BASE . 'profiles/search/0.0.1'], $wire->profiles);
                    self::assertFalse(isset($wire->submission));
                } else {
                    self::assertCount($dev ? 8 : 0, $wire->items);
                }
                $head = $kernel->handle(Request::create('https://index.example/date/' . $path, 'HEAD'));
                self::assertSame(200, $head->getStatusCode());
                self::assertSame('', $head->getContent());
                foreach (['Content-Type', 'Link', 'Access-Control-Allow-Origin', 'Cache-Control'] as $header) {
                    self::assertSame($response->headers->get($header), $head->headers->get($header));
                }
            }
            foreach (['timezone=leapseconds', 'timezone=tzdata.zi', 'id=urn:invalid', 'id=https%3A%2F%2Fhost.example%2Fa&id=https%3A%2F%2Fhost.example%2Fb',
                'id%5B%5D=https%3A%2F%2Fhost.example%2Fa'] as $raw) {
                $response = $kernel->handle(Request::create('https://index.example/date/search?' . $raw));
                self::assertSame(400, $response->getStatusCode());
                self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
                self::assertSame('application/problem+json; charset=utf-8', $response->headers->get('Content-Type'));
                $head = $kernel->handle(Request::create('https://index.example/date/search?' . $raw, 'HEAD'));
                self::assertSame(400, $head->getStatusCode());
                self::assertSame('', $head->getContent());
                self::assertSame('*', $head->headers->get('Access-Control-Allow-Origin'));
            }
            $response = $kernel->handle(Request::create('https://index.example/date/search', 'POST'));
            self::assertSame(405, $response->getStatusCode());
            self::assertSame('GET, HEAD', $response->headers->get('Allow'));
            self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
            $response = $kernel->handle(Request::create('https://index.example/date/submission', 'POST'));
            self::assertSame(404, $response->getStatusCode());
            $database->connection()->executeStatement('PRAGMA query_only = OFF');
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }
    public function testConfiguredUnavailableRetryHeaderIsUsed(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-retry-' . bin2hex(random_bytes(6));
        $handler = get_exception_handler();
        $kernel = new CoreKernel($directory, ['search' => ['unavailable_retry_after_seconds' => 37]]);
        try {
            $response = $kernel->handle(Request::create('https://index.example/date/service'));
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('37', $response->headers->get('Retry-After'));
            $this->assertNoOperatorDetails((string) $response->getContent());
            self::assertFileDoesNotExist($directory . '/index.sqlite');
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }

    private function assertNoOperatorDetails(string $body): void
    {
        foreach (['tidkula_core', 'tidkula:', '/tmp/', '/home/', 'SELECT ', 'SQLite', 'WAL', 'N12', 'N13', 'N23', 'write access', 'setup'] as $private) {
            self::assertStringNotContainsString($private, $body);
        }
        self::assertSame('temporarily unavailable', json_decode($body)->detail);
    }

}
