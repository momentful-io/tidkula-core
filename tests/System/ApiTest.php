<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\System;

use JsonException;
use PHPUnit\Framework\TestCase;
use ReflectionClass;
use Symfony\Component\Filesystem\Filesystem;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Api\Source\SourceDefinition;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\CoreKernel;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\FixtureServer;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class ApiTest extends TestCase
{
    public function testAnApplicationUsesOneInterfaceForSetupPullSearchAndFreshness(): void
    {
        $directory = sys_get_temp_dir() . '/tidkula-api-' . bin2hex(random_bytes(8));
        $server = new FixtureServer();
        $kernel = new CoreKernel($directory, fixtureBase: $server->baseUri());
        $handler = get_exception_handler();
        try {
            $kernel->boot();
            // These are the real production container's visibility rules.
            self::assertTrue($kernel->getContainer()->has(Core::class));
            self::assertFalse($kernel->getContainer()->has(Database::class));
            $core = $kernel->getContainer()->get(Core::class);
            self::assertInstanceOf(Core::class, $core);
            self::assertTrue($core->system()->setup('https://index.example/date'));
            $id = $core->sources()->load(new SourceDefinition(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER));
            $sync = $core->sources()->sync($id);
            self::assertSame(SyncOutcome::Ok, $sync->outcome);
            self::assertSame(8, $sync->items);
            $result = $core->search()->query(SearchRequest::parse('id=' . rawurlencode(SyncHarness::PUBLISHER . '/publications/39c3-programme')));
            self::assertCount(1, $result->items);
            $publication = $result->items[0];
            self::assertNotNull($publication->record);
            self::assertSame('39C3 Schedule', $publication->record->name->variants['en']);
            self::assertNotNull($publication->record->relations);
            self::assertArrayHasKey(0, $publication->record->relations);
            self::assertSame(SyncHarness::PUBLISHER . '/publications/39c3', $publication->record->relations[0]->target);
            $directoryPage = $core->browse()->page(new BrowseRequest(type: Core::VOCABULARY . 'Schedule'));
            self::assertCount(1, $directoryPage->items);
            self::assertSame('39C3 Schedule', $directoryPage->items[0]->name->variants['en']);
            self::assertNull($directoryPage->items[0]->publication);
            self::assertInstanceOf(BrowseApi::class, $kernel->getContainer()->get(BrowseApi::class));
            $freshness = $core->sources()->list()[0];
            self::assertNull($freshness->error);
            self::assertSame(SyncHarness::PUBLISHER, $freshness->publisher);
            self::assertNotNull($freshness->lastSuccess);
            self::assertSame('2026-12-06T12:00:00Z', $freshness->lastSuccess->format('Y-m-d\TH:i:s\Z'));
            self::assertSame('2026-12-06T12:00:00Z', $result->asOf);
            $wire = json_decode((new Responses())->searchResponse($result));
            self::assertSame($publication->id, $wire->items[0]->id);
            self::assertSame('39C3 Schedule', $wire->items[0]->record->name->en);
            self::assertFalse(isset($wire->next));
        } finally {
            $kernel->shutdown();
            if ($handler !== get_exception_handler()) {
                restore_exception_handler();
            }
            $server->stop();
            (new Filesystem())->remove($directory);
        }
    }

    public function testTypedViewsKeepTextFormsAndOpaqueExtensionsWithoutReconstructingTheOriginal(): void
    {
        $h = new SyncHarness();
        try {
            $json = (string) file_get_contents(DateFixtures::ROOT . '/examples/valid/text-string.json');
            $p = $h->validator->validate($json);
            $p->extensions = (object) ['urn:example:opaque' => (object) ['order' => [3, 1, 2]]];
            $h->page(SyncHarness::FEED, [$h->updated($p, 1)]);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $core = SearchFactory::core($h, SearchFactory::create(
                $h->database,
                new DatabaseSetup($h->database),
                $h->clock,
                'test',
            ));
            self::assertSame(SyncOutcome::Ok, $core->sources()->sync($id)->outcome);
            $result = $core->search()->query(SearchRequest::parse('id=' . rawurlencode($p->id)));
            self::assertCount(1, $result->items);
            $view = $result->items[0];
            self::assertSame($p->record->name, $view->record?->name->value);
            self::assertSame([], $view->record?->name->variants);
            self::assertSame('{"urn:example:opaque":{"order":[3,1,2]}}', $view->extensions?->canonicalJson);
            $stored = $h->database->connection()->fetchOne('SELECT publication_json FROM tidkula_publication WHERE publication_uri=?', [$p->id]);
            self::assertSame($stored, $view->canonicalJson);
            self::assertSame($p->record->name, json_decode((new Responses())->searchResponse($result))->items[0]->record->name);
        } finally {
            $h->close();
        }
    }

    public function testMissingStorageAndInvalidQueriesShareThePublicExceptionBoundary(): void
    {
        $h = new SyncHarness();
        try {
            $core = SearchFactory::core($h, SearchFactory::create(
                $h->database,
                new DatabaseSetup($h->database),
                $h->clock,
                'test',
            ));
            $h->database->connection()->executeStatement('DROP TABLE tidkula_feed_state');
            try {
                $core->search()->query(SearchRequest::parse(''));
                self::fail('Missing storage was accepted.');
            } catch (CoreException $error) {
                self::assertSame(503, $error->status);
                self::assertSame('temporarily unavailable', $error->publicDetail);
            }
            try {
                SearchRequest::parse('q=one&q=two');
                self::fail('Duplicate filter was accepted.');
            } catch (CoreException $error) {
                self::assertSame(400, $error->status);
                self::assertSame('invalid-request', $error->problem);
            }
        } finally {
            $h->close();
        }
    }
    public function testReadonlyOriginalPreservesValuesCanonicalJsonAndSyntaxGuards(): void
    {
        $json = (new CanonicalJson())->encode(json_decode((string) file_get_contents(dirname(__DIR__) . '/Fixtures/date-protocol/examples/ccc-events/publications/39c3.json')));
        $originals = new Originals();
        $p = $originals->stored($json);
        $type = new ReflectionClass($p);
        self::assertTrue($type->isReadOnly());
        self::assertSame($json, $p->canonicalJson);
        self::assertTrue($type->getProperty('canonicalJson')->isReadOnly());
        self::assertSame('https://publisher.example/date/publications/39c3', $p->id);
        self::assertSame($json, $p->canonicalJson);
        self::assertSame('39C3 – Power Cycles', $p->record?->name?->variants['en']);
        self::assertNotNull($p->record);
        self::assertTrue((new ReflectionClass($p->record))->isReadOnly());
        $this->expectException(JsonException::class);
        $originals->stored('{broken');
    }

}
