<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use Psr\Log\LoggerInterface;
use Symfony\Component\Clock\ClockInterface;
use Throwable;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Browse\BrowsePage;
use Tidkula\Core\Api\Browse\BrowseRequest;
use Tidkula\Core\Api\Browse\PageWindow;
use Tidkula\Core\Api\Browse\PublisherPage;
use Tidkula\Core\Api\Exception\WorkBudgetExceeded;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Api\Source\SourceInfo;
use Tidkula\Core\Domain\ApiCall;
use Tidkula\Core\Infrastructure\Persistence\BrowseRepository;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;

/** @internal The same read snapshot, schema guard and work counter as DATE search. */
final readonly class Browse implements BrowseApi
{
    public function __construct(
        private BrowseRepository $repository,
        private SearchRepository $search,
        private ClockInterface $clock,
        private LoggerInterface $logger,
    ) {}
    public function page(BrowseRequest $request): BrowsePage
    {
        return $this->read(fn(): BrowsePage => $this->repository->page($request, $this->clock->now()));
    }
    public function publishers(PageWindow $window = new PageWindow(), bool $descending = false): PublisherPage
    {
        return $this->read(fn(): PublisherPage => $this->repository->publishers($window, $descending, $this->clock->now()));
    }
    public function publisher(string $id): ?SourceInfo
    {
        SearchRequest::parse('publisher=' . rawurlencode($id));
        return $this->read(fn(): ?SourceInfo => $this->repository->publisher($id, $this->clock->now()));
    }
    /** @template T
     * @param callable(): T $operation
     * @return T */
    private function read(callable $operation): mixed
    {
        return ApiCall::run(fn(): mixed => $this->search->snapshot(function () use ($operation): mixed {
            $this->search->ready();
            $this->search->begin(new Temporal(SearchRequest::parse('')));
            try {
                return $operation();
            } catch (Throwable $error) {
                if ($error instanceof WorkBudgetExceeded || $this->search->exhausted()) {
                    $this->logger->warning('Browse work budget exhausted; narrow the query.', ['examined' => $this->search->examined()]);
                    throw new WorkBudgetExceeded();
                }
                throw $error;
            }
        }));
    }
    /** @return list<array{sql: string, parameters: array<string, mixed>}> */
    public function statements(): array
    {
        return $this->repository->statements();
    }
}
