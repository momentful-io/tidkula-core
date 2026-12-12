<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

use InvalidArgumentException;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\Exception\FeedGone;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Feed\FeedDescriptor;
use Tidkula\Core\Api\Feed\FeedItem;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Feed\FeedResponse;
use Tidkula\Core\Api\Feed\Role;
use Tidkula\Core\Api\Feed\ServiceDescriptor;
use Tidkula\Core\Domain\ApiCall;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\Persistence\FeedRepository;
use Tidkula\Core\Infrastructure\Persistence\MaintenanceRepository;

/** @internal Local bounded preparation, then committed response selection at one clock cutoff. */
final readonly class Feed implements FeedApi
{
    public function __construct(
        private FeedRepository $repository,
        private MaintenanceRepository $maintenance,
        private ClockInterface $clock,
        private FeedSettings $settings = new FeedSettings(),
        private int $reconciliationBatch = 100,
        private Originals $originals = new Originals(),
        private Responses $responses = new Responses(),
        private ServiceSettings $service = new ServiceSettings(),
    ) {
        if ($reconciliationBatch < 1) {
            throw new InvalidArgumentException('expiry.feed_reconciliation_batch must be positive.');
        }
    }
    public function describe(): ServiceDescriptor
    {
        return ApiCall::run(function (): ServiceDescriptor {
            $feed = $this->repository->identity();
            $base = substr($feed->url, 0, -strlen('/feeds/' . $feed->epoch));
            $exporting = null !== $this->settings->licenseUri;
            return new ServiceDescriptor(
                $base,
                $this->service->name,
                [Role::Index],
                [WireValidator::BASE . 'profiles/core/0.0.1',
                    ...($exporting ? [WireValidator::BASE . 'profiles/rpde/0.0.1'] : []),
                    WireValidator::BASE . 'profiles/search/0.0.1'],
                $exporting ? [$this->descriptor()] : [],
                $base . '/search',
            );
        });
    }

    public function rotate(): void
    {
        ApiCall::run(function (): void {
            $this->repository->rotate();
        });
    }

    private function descriptor(): FeedDescriptor
    {
        $identity = $this->repository->identity();
        return new FeedDescriptor(
            $identity->id,
            $identity->url,
            $identity->epoch,
            WireValidator::BASE . 'profiles/rpde/0.0.1',
            0,
            $this->settings->pollInterval,
        );
    }
    /** @phpstan-impure */
    public function read(FeedRequest $request): FeedResponse
    {
        return ApiCall::run(fn(): FeedResponse => $this->feedResponse($request));
    }

    private function feedResponse(FeedRequest $request): FeedResponse
    {
        $identity = $this->repository->identity();
        $this->checkEpoch($identity, $request);
        $current = $identity->url . ('' === $request->query ? '' : '?' . $request->query);
        if (strlen($current) > 2048) {
            throw new InvalidQuery('Feed request URI is too long.');
        }
        $license = $this->settings->licenseUri ?? throw new IndexUnavailable(
            'Set feed.license_uri to the actual public feed terms before exporting.',
        );
        $this->maintenance->prepare($this->clock->now(), $this->reconciliationBatch);
        return $this->repository->snapshot(function () use ($request, $current, $license): FeedResponse {
            $identity = $this->repository->identity(); // Establish the committed snapshot before the selection cutoff.
            $this->checkEpoch($identity, $request);
            $now = $this->clock->now();
            if ($this->maintenance->pending($now)) {
                throw new IndexUnavailable('Bounded feed reconciliation has further due work.');
            }
            $rows = $this->repository->rows($request->after, $this->settings->pageSize, $now);
            $items = [];
            $next = $current;
            $bytes = 0;
            $seen = false;
            foreach ($rows as $row) {
                $seen = true;
                $original = null === $row->canonicalJson ? null : $this->originals->stored($row->canonicalJson);
                $item = new FeedItem($row->uri, $row->change, $original);
                $candidateNext = $identity->url . '?afterChangeNumber=' . $row->change;
                $itemBytes = strlen($this->responses->feedItem($item));
                $headerBytes = strlen($this->responses->feedResponse(new FeedResponse($license, $candidateNext, [])));
                if ($headerBytes + $bytes + $itemBytes + count($items) > 1048576) {
                    break;
                }
                $items[] = $item;
                $bytes += $itemBytes;
                $next = $candidateNext;
            }
            if ($seen && [] === $items) {
                throw new IndexUnavailable('A feed item cannot fit the DATE page capacity.');
            }
            return new FeedResponse($license, $next, $items);
        });
    }
    private function checkEpoch(FeedIdentity $identity, FeedRequest $request): void
    {
        if ($identity->epoch !== $request->epoch) {
            throw new FeedGone(substr($identity->url, 0, -strlen('/feeds/' . $identity->epoch)) . '/service');
        }
    }
}
