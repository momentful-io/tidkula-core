<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Protocol;

use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SearchFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class PublicationPreservationTest extends TestCase
{
    public function testRemovingOrWithdrawingARelationTargetDoesNotChangeTheReferringPublication(): void
    {
        foreach (['deleted', 'withdrawn'] as $removal) {
            $h = new SyncHarness();
            try {
                $parent = $h->publication('39c3-programme');
                $child = $h->publication('39c3-opening');
                $h->page(SyncHarness::FEED, [$h->updated($parent, 1), $h->updated($child, 2)]);
                $h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
                $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
                self::assertSame('ok', $h->sync()->run($id)->outcome->value);
                $before = $h->row('39c3-opening');
                if ('deleted' === $removal) {
                    $item = (object) ['id' => $parent->id, 'kind' => 'date-publication', 'modified' => 3, 'state' => 'deleted'];
                } else {
                    $parent->revision = 2;
                    $parent->status = 'withdrawn';
                    unset($parent->record);
                    $item = $h->updated($parent, 3);
                }
                $h->page(SyncHarness::FEED . '?afterChangeNumber=2', [$item]);
                $h->page(SyncHarness::FEED . '?afterChangeNumber=3', []);
                $h->clock->modify('+1 hour');
                self::assertSame('ok', $h->sync()->run($id)->outcome->value);
                self::assertSame($before, $h->row('39c3-opening'));
                self::assertSame($parent->id, $h->database->connection()->fetchOne(
                    'SELECT target FROM tidkula_relation WHERE publication_id=?',
                    [$before['id']],
                ));
                $search = SearchFactory::create($h->database, new DatabaseSetup($h->database), $h->clock, 'relations');
                self::assertCount(1, $search->query(SearchRequest::parse('id=' . rawurlencode($child->id)))->items);
                self::assertSame([], $search->query(SearchRequest::parse('id=' . rawurlencode($parent->id)))->items);
            } finally {
                $h->close();
            }
        }
    }

    public function testOpaqueOptionalDataAndExternalReferencesRoundTripWithoutAnyDereference(): void
    {
        $h = new SyncHarness();
        try {
            $p = $h->validator->validate((string) file_get_contents(DateFixtures::ROOT . '/examples/valid/optional-extension.json'));
            $p->extensions->{'urn:test:opaque'} = (object) ['empty' => (object) [], 'value' => null, 'list' => [1, '雪', false]];
            $p->record->relations = [(object) ['predicate' => 'urn:test:unknown', 'target' => 'https://missing.example/target']];
            $p->record->representations[0]->href = 'https://files.example/unavailable.ics';
            $h->page(SyncHarness::FEED, [$h->updated($p, 1)]);
            $h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame('ok', $h->sync()->run($id)->outcome->value);
            $row = $h->database->connection()->fetchAssociative('SELECT * FROM tidkula_publication WHERE publication_uri = ?', [$p->id]);
            self::assertIsArray($row);
            self::assertSame((new CanonicalJson())->encode($p), $row['publication_json']);
            self::assertSame(['en'], json_decode($row['publication_json'], false, 32, JSON_THROW_ON_ERROR)->record->contentLanguages);
            self::assertStringContainsString('konferenzraum 1', $row['search_text']);
            self::assertSame('https://missing.example/target', $h->snapshot()['relation'][0]['target']);
            self::assertSame([SyncHarness::DESCRIPTOR, SyncHarness::FEED, SyncHarness::FEED . '?afterChangeNumber=1'], $h->requests);
        } finally {
            $h->close();
        }
    }

    public function testSameOriginDoesNotAuthorizeADifferentOriginalPublisher(): void
    {
        $h = new SyncHarness();
        try {
            $valid = $h->publication('39c3');
            $foreign = $h->publication('40c3');
            $foreign->publisher = 'https://publisher.example/another-authority';
            $h->page(SyncHarness::FEED, [$h->updated($valid, 1), $h->updated($foreign, 2)]);
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame('provenance', $h->sync()->run($id)->error);
            self::assertCount(0, $h->snapshot()['publication']);
            self::assertCount(0, $h->snapshot()['source_item']);
            self::assertSame(0, $h->change());
            self::assertSame(SyncHarness::FEED, $h->source($id)['pending_next_uri']);
        } finally {
            $h->close();
        }
    }
}
