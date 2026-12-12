<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SyncHarness;

final class SourceRecoveryTest extends TestCase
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

    public function testEpochRecoveryRestartsAtOneWithoutResettingOriginalsOrLocalCounters(): void
    {
        $old = SyncHarness::PUBLISHER . '/feeds/c536d623-7bfd-4a14-98e9-16499b7ce222';
        $new = SyncHarness::PUBLISHER . '/feeds/6d9fd839-9aa4-46ce-a5a2-54324db016dc';
        $this->h->fixture(SyncHarness::DESCRIPTOR, 'epoch-recovery/prior-service.json', 'application/ld+json');
        $this->h->fixture($old, 'epoch-recovery/before-compaction.json');
        $this->h->page($old . '?afterChangeNumber=200', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $before = $this->h->snapshot()['publication'];
        $change = $this->h->change();
        $active = $this->h->source($id)['active_generation'];
        $this->h->set($old . '?afterChangeNumber=200', (string) file_get_contents(DateFixtures::ROOT . '/examples/epoch-recovery/old-feed-gone.json'), 410, 'application/problem+json');
        $this->h->fixture(SyncHarness::DESCRIPTOR, 'epoch-recovery/replacement-service.json', 'application/ld+json');
        $this->h->fixture($new, 'epoch-recovery/replacement-1.json');
        $this->h->fixture($new . '?afterChangeNumber=2', 'epoch-recovery/replacement-2.json');
        $this->h->fixture($new . '?afterChangeNumber=3', 'epoch-recovery/replacement-tail.json');
        $this->h->clock->sleep(3600);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame($active, $this->h->source($id)['active_generation']);
        self::assertSame($new, $this->h->source($id)['pending_next_uri']);
        self::assertSame($before, $this->h->snapshot()['publication']);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($before, $this->h->snapshot()['publication']);
        self::assertSame($change, $this->h->change());
        self::assertSame(2, $this->h->row('39c3-infrastructure')['origin_revision']);
        self::assertSame('withdrawn', $this->h->row('39c3-infrastructure')['origin_status']);
        self::assertSame([1, 2, 3], array_column($this->h->snapshot()['source_item'], 'upstream_modified'));
    }

    public function testMultipleFeedsRequireSelectionAndArrayOrderNeverChangesIt(): void
    {
        $service = $this->service();
        $other = clone $service->feeds[0];
        self::assertInstanceOf(stdClass::class, $other);
        $other->id = $other->url = SyncHarness::PUBLISHER . '/feeds/11111111-1111-4111-8111-111111111111';
        $other->epoch = '11111111-1111-4111-8111-111111111111';
        $service->feeds[] = $other;
        $this->setService($service);
        try {
            $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::fail('An ambiguous automatic feed was admitted.');
        } catch (InvalidDocument $error) {
            self::assertSame('source-configuration', $error->reason);
            self::assertCount(0, $this->h->sources->all());
        }
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER, SyncHarness::FEED);
        $source = $this->h->source($id);
        $service->feeds = array_reverse($service->feeds);
        $this->setService($service);
        $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER, SyncHarness::FEED);
        self::assertSame($source, $this->h->source($id));
        $service->feeds = [$other];
        $this->setService($service);
        $before = $this->h->snapshot();
        try {
            $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER, SyncHarness::FEED);
            self::fail('A missing explicit feed was silently replaced.');
        } catch (InvalidDocument $error) {
            self::assertSame('source-configuration', $error->reason);
            self::assertSame($before, $this->h->snapshot());
        }
    }

    public function testLocalAndUnknownTransportRemovalsRetainAuthorityWithoutInventingWithdrawals(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $target = $this->h->row('39c3-programme');
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=108', [
            (object) ['id' => $target['publication_uri'], 'kind' => 'date-publication', 'modified' => 109, 'state' => 'deleted'],
            (object) ['id' => SyncHarness::PUBLISHER . '/publications/unknown', 'kind' => 'date-publication', 'modified' => 110, 'state' => 'deleted'],
        ]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=110', []);
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame('active', $this->h->row('39c3-programme')['origin_status']);
        self::assertSame(1, $this->h->row('39c3-programme')['origin_revision']);
        self::assertSame('deleted', $this->h->row('39c3-programme')['export_state']);
        self::assertNull($this->h->row('unknown')['origin_revision']);
        self::assertSame('absent', $this->h->row('unknown')['export_state']);
        self::assertNull($this->h->row('unknown')['export_change']);
        self::assertSame(9, $this->h->change());
        self::assertCount(7, $this->h->snapshot()['relation'], 'Deleting a target must not cascade into referring records.');
        $this->h->sources->remove($id);
        self::assertCount(0, $this->h->snapshot()['source_item']);
        self::assertSame('active', $this->h->row('39c3-programme')['origin_status']);
        self::assertSame('source-removed', $this->h->row('39c3-programme')['hidden_reason']);
    }

    public function testGoneFeedRecoveryDoesNotRepeatedlyRequestItsOldUrl(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $before = $this->h->snapshot(false);
        $success = $this->h->source($id)['last_success_at'];
        $tail = SyncHarness::FEED . '?afterChangeNumber=108';
        $this->h->set($tail, '{"descriptor":"https://untrusted.example/service"}', 410, 'application/problem+json');
        $this->h->clock->sleep(3600);
        self::assertSame('partial', $this->h->sync()->run($id)->outcome->value);
        self::assertSame('recovery-pending', $this->h->source($id)['last_error_code']);
        self::assertSame(0, $this->h->source($id)['consecutive_failures']);
        foreach ([1, 2] as $failures) {
            $count = count($this->h->requests);
            $this->h->clock->sleep(3600);
            $result = $this->h->sync()->run($id);
            self::assertSame('recovery-no-replacement', $result->error);
            self::assertNotNull($result->diagnostics->detail);
            self::assertStringContainsString('The descriptor still lists the feed that returned 404/410;'
                . ' waiting for a new feed generation.', $result->diagnostics->detail);
            self::assertSame($result->diagnostics->detail, $this->h->source($id)['last_error_detail']);
            self::assertSame([SyncHarness::DESCRIPTOR], array_slice($this->h->requests, $count));
            self::assertSame($failures, $this->h->source($id)['consecutive_failures']);
            $delay = 60 * 2 ** ($failures - 1);
            self::assertSame(
                WireValidator::storageTime($this->h->clock->now()->modify('+' . $delay . ' seconds')),
                $this->h->source($id)['retry_after_at'],
            );
        }
        self::assertSame($success, $this->h->source($id)['last_success_at']);
        self::assertSame($before, $this->h->snapshot(false));
        self::assertNotContains('https://untrusted.example/service', $this->h->requests);
    }

    public function testRestartingAnIncompleteScanDoesNotDropItsKnownWithdrawal(): void
    {
        $p = $this->h->validator->validate((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/lifecycle/infrastructure-withdrawn.json'));
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame('updated', $this->h->row('39c3-infrastructure')['export_state']);
        self::assertSame(1, $this->h->change());
        $this->h->sources->rebuild($id);
        self::assertSame('updated', $this->h->row('39c3-infrastructure')['export_state']);
        self::assertSame(1, $this->h->change());
        $this->h->page(SyncHarness::FEED, []);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame('deleted', $this->h->row('39c3-infrastructure')['export_state']);
        self::assertSame('withdrawn', $this->h->row('39c3-infrastructure')['origin_status']);
        self::assertSame(2, $this->h->row('39c3-infrastructure')['origin_revision']);
        self::assertSame(2, $this->h->change());
    }

    public function testSourceRemovalAndReadmissionCannotForgetAKnownWithdrawal(): void
    {
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=108', 'ccc-events/lifecycle/withdrawal-page.json');
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=109', 'ccc-events/lifecycle/withdrawal-tail.json');
        $this->h->clock->sleep(3600);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        $marker = $this->h->row('39c3-infrastructure')['publication_json'];
        $this->h->sources->remove($id);
        self::assertSame('deleted', $this->h->row('39c3-infrastructure')['export_state']);
        self::assertSame(2, $this->h->row('39c3-infrastructure')['origin_revision']);
        $this->h->fixture(SyncHarness::FEED . '?afterChangeNumber=108', 'ccc-events/feed/initial-tail.json');
        $new = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($new)->outcome->value);
        self::assertSame(2, $this->h->row('39c3-infrastructure')['origin_revision']);
        self::assertSame('withdrawn', $this->h->row('39c3-infrastructure')['origin_status']);
        self::assertSame('updated', $this->h->row('39c3-infrastructure')['export_state']);
        self::assertSame($marker, $this->h->row('39c3-infrastructure')['publication_json']);
    }

    public function testEscapedContinuationIsCheckpointedVerbatimAndRecognizesTheNormalizedTail(): void
    {
        $next = SyncHarness::FEED . '?afterChangeNumber=%31';
        $effective = SyncHarness::FEED . '?afterChangeNumber=1';
        $this->h->set(SyncHarness::FEED, json_encode(['license' => 'https://license.example/terms', 'next' => $next,
            'items' => [$this->h->updated($this->h->publication('39c3'), 1)]], JSON_THROW_ON_ERROR));
        $this->h->page($effective, []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('partial', $this->h->sync(1)->run($id)->outcome->value);
        self::assertSame($next, $this->h->source($id)['pending_next_uri']);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame($effective, $this->h->source($id)['active_next_uri']);
        self::assertSame([SyncHarness::DESCRIPTOR, SyncHarness::FEED, $effective], $this->h->requests);
    }

    private function service(): stdClass
    {
        return json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'), false, 32, JSON_THROW_ON_ERROR);
    }

    private function setService(stdClass $service): void
    {
        $this->h->set(SyncHarness::DESCRIPTOR, json_encode($service, JSON_THROW_ON_ERROR), type: 'application/ld+json');
    }
}
