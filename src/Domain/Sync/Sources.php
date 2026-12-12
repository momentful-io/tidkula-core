<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use InvalidArgumentException;
use Symfony\Component\Clock\ClockInterface;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Feed\FeedDescriptor;
use Tidkula\Core\Api\Feed\Role;
use Tidkula\Core\Api\Feed\ServiceDescriptor;
use Tidkula\Core\Api\Wire;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Protocol\FeedPosition;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** @internal Explicit admission and administration. All persistence belongs to its repository. */
final readonly class Sources
{
    public function __construct(
        private SourceRepository $repository,
        private BoundedHttpClient $http,
        private Documents $documents,
        private ClockInterface $clock,
    ) {}

    public function load(string $descriptor, string $publisher, ?string $feedId = null): int
    {
        if (Wire::origin($descriptor) !== Wire::origin($publisher)) {
            throw new InvalidArgumentException('A direct source descriptor must share the expected publisher origin.');
        }
        if (null !== $feedId) {
            Wire::origin($feedId);
        }
        $captured = $this->repository->byDescriptor($descriptor);
        if (null !== $captured && $captured->publisherUri !== $publisher) {
            throw new InvalidArgumentException('An admitted descriptor cannot be rebound to another publisher.');
        }
        $this->http->beginRun();
        $response = $this->http->get($descriptor, 'application/ld+json');
        if (200 !== $response->status) {
            throw new FetchException('http-' . $response->status);
        }
        $service = $this->documents->descriptorResponse($response->body);
        $feed = $this->select($service, $publisher, $feedId);
        return $this->repository->admit(
            $captured,
            $descriptor,
            $publisher,
            $feedId,
            $feed,
            $this->clock->now(),
            $service->name,
            $service->url,
        );
    }

    public function recover(SourceState $captured, ServiceDescriptor $service): ?SourceState
    {
        return $this->repository->recover(
            $captured,
            $this->select($service, $captured->publisherUri, $captured->configuredFeedId),
            $service->name,
            $this->clock->now(),
            $service->url,
        );
    }

    public function get(int $id): ?SourceState
    {
        return $this->repository->get($id);
    }

    public function rebuild(int $id): void
    {
        $this->repository->rebuild($id, $this->clock->now());
    }

    public function remove(int $id): void
    {
        $this->repository->remove($id, $this->clock->now());
    }

    /** @return list<SourceState> */
    public function all(): array
    {
        return $this->repository->all();
    }

    /** @return array<int, bool> */
    public function publicationIds(int $sourceId): array
    {
        return $this->repository->publicationIds($sourceId);
    }

    private function select(ServiceDescriptor $service, string $publisher, ?string $selected): FeedDescriptor
    {
        if ($service->id !== $publisher || !in_array(Role::Publisher, $service->roles, true)) {
            throw new InvalidDocument('provenance', 'The descriptor must identify the configured original publisher.');
        }
        $feeds = array_values(array_filter(
            $service->feeds,
            static fn(FeedDescriptor $feed): bool => WireValidator::BASE . 'profiles/rpde/0.0.1' === $feed->profile
                && 0 === $feed->minCursor && 0 === FeedPosition::fromUri($feed->url)->modified
                && (null === $selected || $feed->id === $selected),
        ));
        if (1 !== count($feeds)) {
            throw new InvalidDocument(
                'source-configuration',
                'Select exactly one admissible feed; an explicit selection must still be advertised.',
            );
        }
        return $feeds[0];
    }
}
