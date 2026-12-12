<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Sync;

use DateTimeImmutable;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SourceFactory;
use Tidkula\Core\Tests\Support\SyncHarness;

final class DescriptorRefreshTest extends TestCase
{
    public function testTheThreeDayClockIsIndependentOfFrequentSuccessfulSyncs(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($id)->outcome);
            $before = $h->source($id);
            $content = $h->snapshot(false);
            $h->clock->modify('+259199 seconds');
            $h->requests = [];
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($id)->outcome);
            self::assertSame([$before['active_next_uri']], $h->requests);
            self::assertSame($before['descriptor_checked_at'], $h->source($id)['descriptor_checked_at']);
            $h->clock->modify('+1 second');
            $h->requests = [];
            self::assertSame(SyncOutcome::Waiting, $h->sync()->run($id)->outcome);
            $h->clock->modify('+60 seconds');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($id)->outcome);
            self::assertSame([SyncHarness::DESCRIPTOR, $before['active_next_uri']], $h->requests);
            self::assertNotSame($before['descriptor_checked_at'], $h->source($id)['descriptor_checked_at']);
            self::assertSame($before['active_generation'], $h->source($id)['active_generation']);
            self::assertSame($before['active_next_uri'], $h->source($id)['active_next_uri']);
            self::assertSame($content, $h->snapshot(false));
        } finally {
            $h->close();
        }
    }

    public function testDueRefreshAppliesNameAndPollingWithoutRestartingTheFeed(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $before = $h->source($id);
            $content = $h->snapshot(false);
            $service = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
            $service->name = 'Renamed publisher';
            $service->feeds[0]->pollInterval = 600;
            $h->set(SyncHarness::DESCRIPTOR, json_encode($service, JSON_THROW_ON_ERROR), type: 'application/ld+json');
            $h->clock->modify('+3 days');
            self::assertSame(SyncOutcome::Ok, $h->sync()->run($id)->outcome);
            self::assertSame('Renamed publisher', SourceFactory::api($h)->list()[0]->name?->value);
            self::assertSame(600, $h->source($id)['poll_interval']);
            self::assertSame(
                $h->clock->now()->getTimestamp() + 600,
                (new DateTimeImmutable($h->source($id)['retry_after_at']))->getTimestamp(),
            );
            self::assertSame($before['active_generation'], $h->source($id)['active_generation']);
            self::assertSame($before['active_next_uri'], $h->source($id)['active_next_uri']);
            self::assertSame($content, $h->snapshot(false));
        } finally {
            $h->close();
        }
    }

    public function testRemovingAnExplicitlySelectedFeedPreservesPathsAndReportsOneFailure(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER, SyncHarness::FEED);
            $h->sync()->run($id);
            $before = $h->source($id);
            $content = $h->snapshot(false);
            $service = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'));
            $service->feeds[0]->epoch = 'b50fd936-2ac0-42e5-b01d-b790c5cfa631';
            $service->feeds[0]->id = $service->feeds[0]->url = SyncHarness::PUBLISHER . '/feeds/' . $service->feeds[0]->epoch;
            $h->set(SyncHarness::DESCRIPTOR, json_encode($service, JSON_THROW_ON_ERROR), type: 'application/ld+json');
            $h->clock->modify('+3 days');
            $h->requests = [];
            $result = $h->sync()->run($id);
            self::assertSame(SyncOutcome::Error, $result->outcome);
            self::assertSame('source-configuration', $result->error);
            self::assertSame([SyncHarness::DESCRIPTOR], $h->requests);
            self::assertSame(1, $h->source($id)['consecutive_failures']);
            foreach (['active_generation', 'active_next_uri', 'descriptor_checked_at', 'last_success_at'] as $field) {
                self::assertSame($before[$field], $h->source($id)[$field]);
            }
            self::assertSame($content, $h->snapshot(false));
        } finally {
            $h->close();
        }
    }

    public function testARefreshResponseCannotOverwriteANewerSourceContext(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $h->clock->modify('+3 days');
            $h->respond = function (string $uri) use ($h, $id) {
                if (SyncHarness::DESCRIPTOR === $uri) {
                    $h->sources->rebuild($id);
                }
                return null;
            };
            $before = $h->source($id);
            self::assertSame(SyncOutcome::Obsolete, $h->sync()->run($id)->outcome);
            self::assertNotNull($h->source($id)['pending_generation']);
            self::assertSame($before['descriptor_checked_at'], $h->source($id)['descriptor_checked_at']);
            self::assertSame(0, $h->source($id)['consecutive_failures']);
        } finally {
            $h->close();
        }
    }

    public function testACustomIntervalAndFailedRefreshRespectRetryAndDoNotClaimCompletion(): void
    {
        $h = new SyncHarness();
        try {
            $id = $h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
            $h->sync()->run($id);
            $before = $h->source($id);
            $content = $h->snapshot(false);
            $h->clock->modify('+1 hour');
            $h->set(SyncHarness::DESCRIPTOR, '{}', 503, 'application/ld+json');
            $h->requests = [];
            $result = $h->sync(descriptorRefreshSeconds: 3600)->run($id);
            self::assertSame(SyncOutcome::Error, $result->outcome);
            self::assertSame('descriptor-http-503', $result->error);
            self::assertSame([SyncHarness::DESCRIPTOR], $h->requests);
            self::assertSame(1, $h->source($id)['consecutive_failures']);
            self::assertSame($before['descriptor_checked_at'], $h->source($id)['descriptor_checked_at']);
            self::assertSame($before['last_success_at'], $h->source($id)['last_success_at']);
            self::assertSame($content, $h->snapshot(false));
            $h->requests = [];
            self::assertSame(SyncOutcome::Waiting, $h->sync(descriptorRefreshSeconds: 3600)->run($id)->outcome);
            self::assertSame([], $h->requests);
        } finally {
            $h->close();
        }
    }
}
