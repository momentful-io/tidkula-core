<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use DateTimeZone;
use Psr\Log\LoggerInterface;
use Psr\Log\NullLogger;
use Symfony\Component\Clock\ClockInterface;
use Throwable;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Api\Search\SearchResponse;
use Tidkula\Core\Domain\ApiCall;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;

/** @internal Search workflow. Persistence and its native query plan belong to SearchRepository. */
final readonly class Search implements SearchApi
{
    public function __construct(
        private SearchRepository $repository,
        private ClockInterface $clock,
        private SearchCursor $cursor,
        private Originals $originals = new Originals(),
        private Responses $responses = new Responses(),
        private LoggerInterface $logger = new NullLogger(),
    ) {}

    public function baseUri(): string
    {
        $this->repository->ready();
        return $this->base($this->repository->feed()->url);
    }

    public function query(Query $query): SearchResponse
    {
        return ApiCall::run(
            fn(): SearchResponse => $this->repository->snapshot(
                fn(): SearchResponse => $this->searchResponse($query),
            ),
        );
    }

    private function searchResponse(Query $query): SearchResponse
    {
        $this->repository->ready();
        $feed = $this->repository->feed();
        $base = $this->base($feed->url) . '/search';
        $now = $this->clock->now()->setTimezone(new DateTimeZone('UTC'));
        $key = $this->cursor->decode($query, $feed->epoch, $now);
        if (null !== $key) {
            $uri = $this->repository->anchor($key->id);
            if (null === $uri) {
                throw new InvalidQuery('Search cursor identity is gone; restart.', 410, 'search-cursor-expired');
            }
            $key = new SearchPosition($key->id, $key->sortUndated, $key->sortStart, $uri);
        }
        $id = $query->url($base, $query->parameters['cursor'] ?? null);
        $query->url($base, str_repeat('x', $this->cursor->maximumLength()));
        $zone = $query->parameters['timezone'];
        $asOf = $now->format('Y-m-d\TH:i:s\Z');
        $this->repository->begin(new Temporal($query));
        $items = [];
        $bytes = 0;
        $next = null;
        $more = false;
        try {
            foreach ($this->repository->matchingRows($query, $key, $now) as $row) {
                if (count($items) === (int) $query->parameters['limit']) {
                    $more = true;
                    break;
                }
                $publication = $row;
                $token = $this->cursor->encode(
                    $query,
                    $feed->epoch,
                    new SearchPosition($row->id, $publication->sortUndated, $publication->sortStart),
                    $now,
                );
                $header = $this->responses->searchResponseHeader($id, $asOf, $zone, $query->url($base, $token));
                if (strlen($header) + $bytes + $publication->byteLength + count($items) > 1048576) {
                    $more = true;
                    break;
                }
                // Only a limited page of trusted originals is decoded into readonly views.
                $items[] = $this->originals->stored($publication->canonicalJson);
                $bytes += $publication->byteLength;
                $next = $token;
            }
        } catch (Throwable $error) {
            if ($error instanceof WorkBudgetExceeded || $this->repository->exhausted()) {
                $this->logger->warning(
                    'Search work budget exhausted ({examined}); narrow the query'
                    . ' or raise tidkula_core.search.work_budget.',
                    ['examined' => $this->repository->examined()],
                );
                throw new WorkBudgetExceeded();
            }
            throw $error;
        }
        $next = $more ? $next : null;
        return new SearchResponse($id, $asOf, $zone, $items, null === $next ? null : $query->url($base, $next), $next);
    }

    /** @return list<array{sql: string, parameters: array<string, mixed>}> */
    public function statements(): array
    {
        return $this->repository->statements();
    }

    public function examined(): int
    {
        return $this->repository->examined();
    }

    private function base(string $feed): string
    {
        return substr($feed, 0, (int) strrpos($feed, '/feeds/'));
    }
}
