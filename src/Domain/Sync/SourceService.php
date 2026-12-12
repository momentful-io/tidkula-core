<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\Source\SourceDefinition;
use Tidkula\Core\Api\Source\SourceInfo;
use Tidkula\Core\Api\Source\SourceStatus;
use Tidkula\Core\Api\Source\SyncResult;
use Tidkula\Core\Domain\Protocol\TextRules;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** @internal Groups existing admission and sync workflows without a circular dependency. */
final readonly class SourceService implements SourceApi
{
    /** @var array<string, Text> */
    private array $displayNames;

    /** @param list<array<string,mixed>> $configuration */
    public function __construct(
        private Sources $sources,
        private SourceSync $sync,
        private SourceRepository $repository,
        private bool $errorDetail = true,
        private bool $debug = false,
        array $configuration = [],
    ) {
        $names = [];
        foreach ($configuration as $source) {
            if (null !== ($source['display_name'] ?? null)) {
                $names[$source['publisher']] = TextRules::configuredName($source['display_name']);
            }
        }
        $this->displayNames = $names;
    }
    public function list(): array
    {
        return $this->operation(fn(): array => array_map(fn(SourceInfo $source): SourceInfo => new SourceInfo(
            $source->id,
            $source->publisher,
            $source->enabled,
            $source->lastAttempt,
            $source->lastSuccess,
            $source->consecutiveFailures,
            $source->error,
            $source->name,
            $this->displayNames[$source->publisher] ?? $source->name ?? new Text($source->publisher),
            $source->url,
        ), $this->repository->info()));
    }
    public function status(): array
    {
        return $this->operation(fn(): array => array_map(fn(SourceStatus $source): SourceStatus => new SourceStatus(
            $source->id,
            $source->publisher,
            $source->feed,
            $source->enabled,
            $source->health,
            $source->lastAttempt,
            $source->lastSuccess,
            $source->consecutiveFailures,
            $source->retryAt,
            $source->hiddenSince,
            $source->error,
            $source->diagnostics,
            $source->name,
            $this->displayNames[$source->publisher] ?? $source->name ?? new Text($source->publisher),
        ), $this->repository->status($this->errorDetail, $this->debug)));
    }
    public function load(SourceDefinition $source): int
    {
        return $this->operation(fn(): int => $this->sources->load(
            $source->descriptor,
            $source->publisher,
            $source->feedId,
        ));
    }
    public function sync(int $sourceId): SyncResult
    {
        return $this->operation(fn(): SyncResult => $this->sync->run($sourceId));
    }
    public function rebuild(int $sourceId): void
    {
        $this->operation(function () use ($sourceId): void {
            $this->sources->rebuild($sourceId);
        });
    }
    public function remove(int $sourceId): void
    {
        $this->operation(function () use ($sourceId): void {
            $this->sources->remove($sourceId);
        });
    }
    /** @template T
     * @param callable(): T $operation
     * @return T */
    private function operation(callable $operation): mixed
    {
        try {
            $this->repository->ready();
            return $operation();
        } catch (Throwable $error) {
            $diagnostics = $this->sync->diagnostics($error);
            if ($error instanceof CoreException) {
                throw new CoreException(
                    $error->getMessage(),
                    $error->status,
                    $error->problem,
                    $error->publicDetail,
                    $error->budget,
                    $error,
                    $diagnostics,
                );
            }
            throw new IndexUnavailable($error->getMessage(), previous: $error, diagnostics: $diagnostics);
        }
    }
}
