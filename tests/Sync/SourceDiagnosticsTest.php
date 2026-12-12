<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use RuntimeException;
use Symfony\Bundle\FrameworkBundle\Console\Application;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpClient\Exception\TimeoutException;
use Symfony\Component\HttpClient\Exception\TransportException;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Symfony\Component\Process\Process;
use Tidkula\Core\Adapter\Command\SourceLoadCommand;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SourceDiagnosticsTest extends TestCase
{
    private SyncHarness $h;

    protected function setUp(): void
    {
        $this->h = new SyncHarness();
    }

    protected function tearDown(): void
    {
        $this->h->close();
    }

    public function testBlockedConnectionRetainsItsCauseInTheExceptionAndRecordedDiagnostics(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $transport = new MockHttpClient(static function (): MockResponse {
            self::fail('A private address reached the transport.');
        });
        $guard = (new NoPrivateNetworkHttpClient($transport, BoundedHttpClient::BLOCKED_SUBNETS))
            ->withOptions(['resolve' => ['publisher.example' => '127.0.0.1']]);
        $http = new BoundedHttpClient($guard);
        try {
            $http->get('https://127.0.0.1/feed?access_token=secret-value\'tail-secret');
            self::fail('Loopback should have been blocked.');
        } catch (FetchException $error) {
            self::assertInstanceOf(TransportException::class, $error->getPrevious());
            self::assertStringContainsString('is blocked', $error->detail());
            self::assertStringNotContainsString('secret-value', $error->detail());
            self::assertStringNotContainsString('tail-secret', $error->detail());
        }
        $sync = SyncFactory::sync(
            $this->h->database,
            $this->h->sources,
            $this->h->store,
            $this->h->validator,
            $http,
            $this->h->clock,
            debug: true,
        );
        $result = $sync->run($id);
        self::assertSame('http-transport', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertNotNull($result->diagnostics->debug);
        self::assertStringContainsString('is blocked', $result->diagnostics->detail);
        self::assertStringContainsString('Caused by ' . TransportException::class, $result->diagnostics->debug);
        self::assertSame($result->diagnostics->detail, $this->h->source($id)['last_error_detail']);
        self::assertSame(1, $this->h->source($id)['consecutive_failures']);
    }

    /** @return iterable<string, array{class-string<TransportException>, string, string}> */
    public static function transportCauses(): iterable
    {
        yield 'DNS' => [TransportException::class, 'Could not resolve host "publisher.example".', 'Could not resolve'];
        yield 'TLS' => [TransportException::class,
            'SSL certificate problem for "https://publisher.example/private-path?token=do-not-log\'tail-secret".',
            'SSL certificate'];
        yield 'refused' => [TransportException::class, 'Connection refused for "https://publisher.example/feed".', 'Connection refused'];
        yield 'timeout' => [TimeoutException::class, 'Idle timeout reached for "https://publisher.example/feed".', 'Idle timeout'];
    }

    /** @param class-string<TransportException> $class */
    #[DataProvider('transportCauses')]
    public function testCommonTransportFailuresHaveDistinctBoundedDiagnostics(string $class, string $message, string $cause): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $error = new $class($message);
        $this->h->respond = static fn(): never => throw $error;
        $result = $this->h->sync(debug: true)->run($id);
        self::assertSame('http-transport', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertNotNull($result->diagnostics->debug);
        self::assertStringContainsString($cause, $result->diagnostics->detail);
        self::assertStringContainsString('Caused by ' . $class, $result->diagnostics->debug);
        self::assertStringNotContainsString('do-not-log', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('tail-secret', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertStringNotContainsString('private-path', json_encode($result, JSON_THROW_ON_ERROR));
        self::assertLessThanOrEqual(1024, strlen($result->diagnostics->detail));
        self::assertLessThanOrEqual(16384, strlen($result->diagnostics->debug));
    }

    /** @return iterable<array{int}> */
    public static function goneStatuses(): iterable
    {
        yield [404];
        yield [410];
    }

    #[DataProvider('goneStatuses')]
    public function testRecoveryReportsTheGoneFeedStatusRatherThanTheSuccessfulDescriptor(int $status): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $before = $this->h->source($id);
        $this->h->set(SyncHarness::FEED . '?afterChangeNumber=108', '{}', $status);
        $this->h->clock->modify('+1 day');
        $result = $this->h->sync()->run($id);
        self::assertSame('partial', $result->outcome->value);
        self::assertSame('recovery-pending', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('HTTP ' . $status, $result->diagnostics->detail);
        self::assertStringContainsString('the descriptor still lists it', $result->diagnostics->detail);
        self::assertStringContainsString('waiting for a new feed generation', $result->diagnostics->detail);
        self::assertStringNotContainsString('HTTP 200', $result->diagnostics->detail);
        self::assertSame($result->diagnostics->detail, $this->h->source($id)['last_error_detail']);
        self::assertSame(0, $this->h->source($id)['consecutive_failures']);
        self::assertSame($before['last_success_at'], $this->h->source($id)['last_success_at']);
    }

    public function testFailedDescriptorRecoveryStillReportsTheDescriptorStatus(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, '{}', 410);
        $this->h->set(SyncHarness::DESCRIPTOR, '{}', 503);
        $result = $this->h->sync()->run($id);
        self::assertSame('recovery-descriptor-http-503', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('HTTP 503', $result->diagnostics->detail);
        self::assertStringNotContainsString('HTTP 410', $result->diagnostics->detail);
        self::assertSame(1, $this->h->source($id)['consecutive_failures']);
    }

    public function testLoadingExistingPublishersRefreshesChangedDescriptorsAndPreservesThemOnFailure(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->sync()->run($id);
        $before = $this->h->snapshot(false);
        $descriptor = (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json');
        $oldEpoch = json_decode($descriptor, false, 32, JSON_THROW_ON_ERROR)->feeds[0]->epoch;
        $newEpoch = '123e4567-e89b-42d3-a456-426614174000';
        $changed = str_replace($oldEpoch, $newEpoch, $descriptor);
        $this->h->set(SyncHarness::DESCRIPTOR, $changed, type: 'application/ld+json');
        $other = 'https://other.example/date';
        $this->h->set($other . '/service', str_replace('publisher.example', 'other.example', $descriptor), type: 'application/ld+json');
        $configuration = [
            ['descriptor' => SyncHarness::DESCRIPTOR, 'publisher' => SyncHarness::PUBLISHER, 'feed_id' => null],
            ['descriptor' => $other . '/service', 'publisher' => $other, 'feed_id' => null],
        ];
        $command = new CommandTester(new SourceLoadCommand(SourceFactory::api($this->h), $configuration));
        self::assertSame(0, $command->execute([]));
        self::assertSame($newEpoch, $this->h->source($id)['feed_epoch']);
        self::assertNotNull($this->h->source($id)['pending_generation']);
        self::assertSame($before, $this->h->snapshot(false));
        $captured = $this->h->source($id);
        $this->h->set(SyncHarness::DESCRIPTOR, '', 503);
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('Source configuration 1: http-503', $command->getDisplay());
        self::assertStringContainsString('Publisher 2: https://other.example/date', $command->getDisplay());
        self::assertSame($captured, $this->h->source($id));
        self::assertSame($before, $this->h->snapshot(false));
    }

    public function testAdmissionShowsSchemaCauseAndContinuesAfterAnUnexpectedFailure(): void
    {
        $descriptor = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
        $descriptor->feeds[0]->pollInterval = 'payload-value-not-for-output';
        $this->h->set(SyncHarness::DESCRIPTOR, json_encode($descriptor, JSON_THROW_ON_ERROR), type: 'application/ld+json');
        $other = 'https://other.example/date';
        $third = 'https://third.example/date';
        $this->h->set($third . '/service', str_replace(
            'publisher.example',
            'third.example',
            (string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'),
        ), type: 'application/ld+json');
        $this->h->respond = static function (string $uri) use ($other): null {
            if ($other . '/service' === $uri) {
                throw new RuntimeException('Authorization: secret-credential; payload-value-not-for-output');
            }
            return null;
        };
        $configuration = [
            ['descriptor' => SyncHarness::DESCRIPTOR, 'publisher' => SyncHarness::PUBLISHER, 'feed_id' => null],
            ['descriptor' => $other . '/service', 'publisher' => $other, 'feed_id' => null],
            ['descriptor' => $third . '/service', 'publisher' => $third, 'feed_id' => null],
        ];
        $command = new CommandTester(new SourceLoadCommand(SourceFactory::api($this->h), $configuration));
        self::assertSame(1, $command->execute([]));
        $output = $command->getDisplay();
        self::assertCount(3, explode("\n", trim($output)));
        self::assertStringContainsString('Source configuration 1: invalid-structure.', $output);
        self::assertStringContainsString('keyword type; pointer /feeds/0/pollInterval', $output);
        self::assertStringContainsString('Document does not match the bundled DATE schema.', $output);
        self::assertStringContainsString('Source configuration 2: internal-error. ' . RuntimeException::class, $output);
        self::assertStringContainsString('Publisher 1: https://third.example/date', $output);
        self::assertStringNotContainsString('secret-credential', $output);
        self::assertStringNotContainsString('payload-value-not-for-output', $output);
        self::assertCount(1, $this->h->sources->all());
        self::assertSame($third, $this->h->source(1)['publisher_uri']);
        $withoutDetail = new CommandTester(new SourceLoadCommand(SourceFactory::api($this->h), $configuration, errorDetail: false));
        self::assertSame(1, $withoutDetail->execute([]));
        self::assertStringContainsString('Source configuration 1: invalid-structure.', $withoutDetail->getDisplay());
        self::assertStringNotContainsString('keyword', $withoutDetail->getDisplay());
        self::assertStringNotContainsString('Document does not match', $withoutDetail->getDisplay());
        self::assertStringContainsString('internal-error. ' . RuntimeException::class, $withoutDetail->getDisplay());
        self::assertCount(1, $this->h->sources->all());
    }

    public function testDescriptorTransportFailureDoesNotReuseTheGoneFeedStatus(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, '{}', 410);
        $this->h->respond = static function (string $uri): null {
            if (SyncHarness::DESCRIPTOR === $uri) {
                throw new TransportException('Connection refused.');
            }
            return null;
        };
        $result = $this->h->sync()->run($id);
        self::assertSame('recovery-http-transport', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('Connection refused', $result->diagnostics->detail);
        self::assertStringNotContainsString('HTTP 410', $result->diagnostics->detail);
    }

    public function testAdmissionReportsTransportCauseWithoutCreatingASource(): void
    {
        $this->h->respond = static fn(): never => throw new TransportException(
            'Connection refused for "https://publisher.example/private-path?token=do-not-log".',
        );
        $config = [['descriptor' => SyncHarness::DESCRIPTOR,
            'publisher' => SyncHarness::PUBLISHER, 'feed_id' => null]];
        $command = new CommandTester(new SourceLoadCommand(SourceFactory::api($this->h), $config));
        self::assertSame(1, $command->execute([]));
        self::assertStringContainsString('http-transport', $command->getDisplay());
        self::assertStringContainsString('Connection refused', $command->getDisplay());
        self::assertStringNotContainsString('do-not-log', $command->getDisplay());
        self::assertStringNotContainsString('private-path', $command->getDisplay());
        self::assertSame([], $this->h->sources->all());
    }

    /** @return iterable<string, array{?bool}> */
    public static function detailModes(): iterable
    {
        yield 'default' => [null];
        yield 'enabled' => [true];
        yield 'disabled' => [false];
    }

    #[DataProvider('detailModes')]
    public function testAdmissionHonorsTheActualBundleDetailSetting(?bool $detail): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-admission-' . bin2hex(random_bytes(8));
        $config = ['sources' => [['descriptor' => 'http://publisher.example/date/service',
            'publisher' => SyncHarness::PUBLISHER]]];
        if (null !== $detail) {
            $config['diagnostics'] = ['error_detail' => $detail];
        }
        $kernel = new CoreKernel($directory, $config);
        $handler = get_exception_handler();
        try {
            $app = new Application($kernel);
            $command = new CommandTester($app->find('tidkula:source:load'));
            self::assertSame(1, $command->execute([]));
            self::assertStringContainsString('invalid-uri', $command->getDisplay());
            if ($detail ?? true) {
                self::assertStringContainsString('Expected a canonical HTTPS URI', $command->getDisplay());
            } else {
                self::assertSame('Source configuration 1: invalid-uri.', trim($command->getDisplay()));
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

    public function testDiagnosticPointersFollowPropertiesAddedToAnIsolatedSchemaCopy(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-pointer-schema-' . bin2hex(random_bytes(8));
        $files = new Filesystem();
        $files->mkdir([$directory . '/src/Domain/Protocol', $directory . '/resources/date-protocol/schemas']);
        try {
            $files->copy(dirname(__DIR__, 2) . '/src/Domain/Protocol/WireValidator.php', $directory . '/src/Domain/Protocol/WireValidator.php');
            $schema = json_decode((string) file_get_contents(dirname(__DIR__, 2) . '/resources/date-protocol/schemas/date.schema.json'), true, 512, JSON_THROW_ON_ERROR);
            $schema['$defs']['record']['properties']['future~field/name'] = ['type' => 'integer'];
            file_put_contents($directory . '/resources/date-protocol/schemas/date.schema.json', json_encode($schema, JSON_THROW_ON_ERROR));
            $process = new Process([PHP_BINARY, dirname(__DIR__) . '/Support/schema_diagnostics_probe.php', $directory]);
            $process->mustRun();
            $result = json_decode($process->getOutput(), true, 32, JSON_THROW_ON_ERROR);
            self::assertSame('invalid-structure', $result['reason']);
            self::assertStringContainsString('keyword type', $result['location']);
            self::assertStringContainsString('/record/future~0field~1name', $result['location']);
            self::assertStringNotContainsString('private-value', $process->getOutput());
        } finally {
            $files->remove($directory);
        }
    }

    public function testSchemaKeywordsAreNotTreatedAsSafePayloadPropertyNames(): void
    {
        $p = $this->h->publication('39c3-opening');
        $p->extensions = (object) ['urn:test:opaque' => (object) ['properties' => 9007199254740992]];
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $result = $this->h->sync()->run($id);
        self::assertSame('unsafe-number', $result->error);
        self::assertNotNull($result->diagnostics->detail);
        self::assertStringContainsString('/extensions/*/*', $result->diagnostics->detail);
        self::assertStringNotContainsString('/properties', $result->diagnostics->detail);
    }
}
