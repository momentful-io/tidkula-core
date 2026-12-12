<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Export;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Console\Tester\CommandTester;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Tidkula\Core\Adapter\Command\MaintenanceCommand;
use Tidkula\Core\Adapter\Command\SetupCommand;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\CoreKernel;

final class FeedHttpTest extends TestCase
{
    public function testActualHostFeedDescriptorCorsErrorsHeadPostRotationAndMaintenanceCommand(): void
    {
        $handler = get_exception_handler();
        $directory = sys_get_temp_dir() . '/tidkula-feed-http-' . bin2hex(random_bytes(6));
        $kernel = new CoreKernel($directory, ['feed' => ['license_uri' => 'https://license.example/terms','page_size' => 2]], 'http://127.0.0.1:9');
        try {
            $kernel->boot();
            $core = $kernel->getContainer()->get(Core::class);
            self::assertInstanceOf(Core::class, $core);
            $core->system()->setup('https://index.example/date');
            $descriptor = $core->feed()->describe();
            self::assertCount(1, $descriptor->feeds);
            $feed = $descriptor->feeds[0];
            $validator = new WireValidator();
            foreach (['GET','HEAD'] as $method) {
                $response = $kernel->handle(Request::create($feed->url, $method, server: ['HTTP_ORIGIN' => 'https://browser.example']));
                self::assertSame(200, $response->getStatusCode());
                self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
                self::assertFalse($response->headers->has('Access-Control-Allow-Credentials'));
                self::assertSame('Link, Retry-After', $response->headers->get('Access-Control-Expose-Headers'));
                self::assertStringContainsString('profiles/rpde/', (string) $response->headers->get('Link'));
                self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                if ('HEAD' === $method) {
                    self::assertSame('', $response->getContent());
                } else {
                    $wire = $validator->validate((string) $response->getContent(), 'feedResponse');
                    self::assertSame($feed->url, $wire->next);
                }
            }
            $db = $kernel->testContainer()->get(Database::class);
            self::assertInstanceOf(Database::class, $db);
            $before = $db->connection()->fetchAllAssociative('SELECT * FROM tidkula_feed_state');
            foreach (['POST' => 405,'PUT' => 405,'OPTIONS' => 405] as $method => $status) {
                $response = $kernel->handle(Request::create($feed->url, $method, content: '{}'));
                self::assertSame($status, $response->getStatusCode());
                self::assertSame('GET, HEAD', $response->headers->get('Allow'));
                self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
            }
            $bad = $kernel->handle(Request::create($feed->url . '?afterChangeNumber=1&afterChangeNumber=2'));
            self::assertSame(400, $bad->getStatusCode());
            self::assertSame('nosniff', $bad->headers->get('X-Content-Type-Options'));
            self::assertSame($before, $db->connection()->fetchAllAssociative('SELECT * FROM tidkula_feed_state'));
            $core->feed()->rotate();
            $gone = $kernel->handle(Request::create($feed->url));
            self::assertSame(410, $gone->getStatusCode());
            self::assertSame('nosniff', $gone->headers->get('X-Content-Type-Options'));
            self::assertStringContainsString('/service', (string) $gone->headers->get('Link'));
            $wire = json_decode((string) $gone->getContent(), false, 512, JSON_THROW_ON_ERROR);
            self::assertSame('https://index.example/date/service', $wire->descriptor);
            self::assertSame('*', $gone->headers->get('Access-Control-Allow-Origin'));
            $new = $core->feed()->describe()->feeds[0];
            self::assertSame([], $core->feed()->read(FeedRequest::parse($new->epoch))->items);
            $command = new CommandTester(new MaintenanceCommand($core->system()));
            self::assertSame(0, $command->execute([]));
            self::assertStringContainsString('reconciled=0 examined=0 purged=0 more=no', $command->getDisplay());
            $setup = $kernel->testContainer()->get(DatabaseSetup::class);
            self::assertInstanceOf(DatabaseSetup::class, $setup);
            $rotate = new CommandTester(new SetupCommand($core->system(), $core->feed()));
            self::assertSame(0, $rotate->execute(['public-base-uri' => 'https://index.example/date','--rotate-feed' => true]));
            self::assertStringContainsString('The feed has a new address. Requests to the old one return status 410.', $rotate->getDisplay());
            self::assertNotSame($new->epoch, $core->feed()->describe()->feeds[0]->epoch);
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }
    public function testPublicMissingTermsFailureContainsNoOperatorDetails(): void
    {
        $handler = get_exception_handler();
        $directory = sys_get_temp_dir() . '/tidkula-feed-terms-' . bin2hex(random_bytes(6));
        $kernel = new CoreKernel($directory, fixtureBase: 'http://127.0.0.1:9');
        try {
            $kernel->boot();
            $core = $kernel->getContainer()->get(Core::class);
            self::assertInstanceOf(Core::class, $core);
            $core->system()->setup('https://index.example/date');
            $database = $kernel->testContainer()->get(Database::class);
            self::assertInstanceOf(Database::class, $database);
            $response = $kernel->handle(Request::create('https://index.example/date/feeds/' . $database->connection()->fetchOne('SELECT epoch FROM tidkula_feed_state')));
            self::assertSame(503, $response->getStatusCode());
            self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
            self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
            self::assertNotNull($response->headers->get('Retry-After'));
            self::assertStringNotContainsString('license_uri', (string) $response->getContent());
            self::assertStringContainsString('temporarily unavailable', (string) $response->getContent());
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }
}
