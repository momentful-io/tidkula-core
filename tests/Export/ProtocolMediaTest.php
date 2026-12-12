<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Export;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Symfony\Component\HttpFoundation\Request;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\CoreKernel;

final class ProtocolMediaTest extends TestCase
{
    public function testEveryPublicRouteHasItsMediaTypeAndCapabilitiesFollowConfiguredFeedTerms(): void
    {
        foreach ([null,'https://license.example/terms'] as $license) {
            $directory = sys_get_temp_dir() . '/tidkula-media-' . bin2hex(random_bytes(6));
            $handler = get_exception_handler();
            $kernel = new CoreKernel($directory, ['feed' => ['license_uri' => $license]], 'http://127.0.0.1:9');
            try {
                $kernel->boot();
                $core = $kernel->getContainer()->get(Core::class);
                self::assertInstanceOf(Core::class, $core);
                $core->system()->setup('https://index.example/date');
                $descriptor = $core->feed()->describe();
                $response = $kernel->handle(Request::create('https://index.example/date/service'));
                $wire = (new WireValidator())->validate((string) $response->getContent(), 'descriptorResponse');
                self::assertSame(['index'], $wire->roles);
                self::assertSame('https://index.example/date/search', $wire->search);
                self::assertFalse(isset($wire->submission));
                if (null === $license) {
                    self::assertFalse(isset($wire->feeds));
                } else {
                    self::assertCount(1, $wire->feeds);
                }
                $routes = ['https://index.example/date/service' => 'application/ld+json','https://index.example/date/search' => 'application/ld+json'];
                if (null !== $license) {
                    $routes[$descriptor->feeds[0]->url] = 'application/json';
                }
                foreach ($routes as $url => $media) {
                    foreach (['GET','HEAD'] as $method) {
                        $response = $kernel->handle(Request::create($url, $method));
                        self::assertSame(200, $response->getStatusCode());
                        self::assertSame($media . '; charset=utf-8', $response->headers->get('Content-Type'));
                        self::assertSame('nosniff', $response->headers->get('X-Content-Type-Options'));
                        self::assertSame('*', $response->headers->get('Access-Control-Allow-Origin'));
                        self::assertStringContainsString('no-store', (string) $response->headers->get('Cache-Control'));
                        if ($media === 'application/json') {
                            self::assertStringContainsString('profiles/rpde/', (string) $response->headers->get('Link'));
                        }
                        if ($method === 'HEAD') {
                            self::assertSame('', $response->getContent());
                        }
                    }
                    $error = $kernel->handle(Request::create($url, 'POST'));
                    self::assertSame(405, $error->getStatusCode());
                    self::assertSame('application/problem+json; charset=utf-8', $error->headers->get('Content-Type'));
                    self::assertSame('nosniff', $error->headers->get('X-Content-Type-Options'));
                    self::assertSame('*', $error->headers->get('Access-Control-Allow-Origin'));
                    self::assertStringContainsString('no-store', (string) $error->headers->get('Cache-Control'));
                }
            } finally {
                $kernel->shutdown();
                if ($handler !== get_exception_handler()) {
                    restore_exception_handler();
                }(new Filesystem())->remove($directory);
            }
        }
    }
}
