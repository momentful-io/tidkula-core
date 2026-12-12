<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\TestCase;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\Source\SourceDefinition;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\ExportFactory;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class PublisherNameTest extends TestCase
{
    public function testTheDescriptorNameAndLocalOverrideRemainSeparateFromOriginalPublications(): void
    {
        $h = new SyncHarness();
        try {
            $api = SourceFactory::api($h, configuration: [[
                'publisher' => SyncHarness::PUBLISHER, 'display_name' => 'Local <calendar>',
            ]]);
            $id = $api->load(new SourceDefinition(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER));
            $api->sync($id);
            $before = $h->snapshot(false);
            $info = $api->list()[0];
            self::assertSame(['de' => 'CCC-Veranstaltungen', 'en' => 'CCC Events publisher'], $info->name?->variants);
            self::assertSame('Local <calendar>', $info->displayName?->value);
            $status = $api->status()[0];
            self::assertEquals($info->name, $status->name);
            self::assertSame('Local <calendar>', $status->displayName?->value);
            foreach (['activeGeneration', 'pendingNextUri', 'policyDueAt', 'visibilityAfterId'] as $private) {
                self::assertFalse(property_exists($status, $private));
            }
            $service = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
            $service->name = 'Renamed publisher';
            $h->set(SyncHarness::DESCRIPTOR, json_encode($service, JSON_THROW_ON_ERROR), type: 'application/ld+json');
            self::assertSame($id, $api->load(new SourceDefinition(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER)));
            self::assertSame('Renamed publisher', $api->list()[0]->name?->value);
            self::assertSame('Local <calendar>', $api->list()[0]->displayName?->value);
            self::assertSame('Renamed publisher', SourceFactory::api($h)->list()[0]->displayName?->value);
            self::assertSame($before, $h->snapshot(false));
            self::assertSame(8, $h->change());
            $wire = json_decode((new Responses())->sources($api->status(), true, false), true);
            self::assertSame('Renamed publisher', $wire[0]['publisher_name']);
            self::assertSame('Local <calendar>', $wire[0]['display_name']);
            self::assertSame('Tidkula', ExportFactory::feed($h)->describe()->name->value);
        } finally {
            $h->close();
        }
    }

    public function testTheHostConfiguresItsOwnDescriptorNameWithoutEnablingExport(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-service-name-' . bin2hex(random_bytes(6));
        $handler = get_exception_handler();
        $kernel = new CoreKernel($directory, ['service' => ['name' => ['en' => 'Local index', 'de' => 'Lokaler Index']]]);
        try {
            $kernel->boot();
            $core = $kernel->getContainer()->get(Core::class);
            self::assertInstanceOf(Core::class, $core);
            $core->system()->setup('https://index.example/date');
            $feed = $kernel->getContainer()->get(FeedApi::class);
            self::assertInstanceOf(FeedApi::class, $feed);
            $descriptor = $feed->describe();
            self::assertSame(['en' => 'Local index', 'de' => 'Lokaler Index'], $descriptor->name->variants);
            self::assertSame([], $descriptor->feeds);
            $wire = (new Responses())->descriptorResponse($descriptor);
            (new WireValidator())->validate($wire, 'descriptorResponse');
            self::assertEquals((object) ['en' => 'Local index', 'de' => 'Lokaler Index'], json_decode($wire)->name);
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            (new Filesystem())->remove($directory);
        }
    }

    public function testThePublicSourceContractHasNoDiagnosticUtilityAndCarriesFailureDiagnostics(): void
    {
        self::assertFalse(method_exists(SourceApi::class, 'diagnose'));
        $h = new SyncHarness();
        try {
            $api = SourceFactory::api($h);
            $h->set(SyncHarness::DESCRIPTOR, '{}', 503);
            try {
                $api->load(new SourceDefinition(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER));
                self::fail('Failed admission was accepted.');
            } catch (CoreException $error) {
                self::assertNotNull($error->diagnostics->detail);
                self::assertStringContainsString('http-503', $error->diagnostics->detail);
                self::assertNull($error->diagnostics->debug);
                self::assertNotNull($error->getPrevious());
            }
            self::assertSame([], $h->snapshot()['source']);
        } finally {
            $h->close();
        }
    }
}
