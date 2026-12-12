<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use DateTimeImmutable;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Source\SourceHealth;

/** @internal Complete fencing snapshot; acquisition and visibility state never form an application contract. */
final readonly class SourceState
{
    public function __construct(
        public int $id,
        public string $descriptorUri,
        public string $publisherUri,
        public ?string $configuredFeedId,
        public string $feedId,
        public string $feedUrl,
        public string $feedEpoch,
        public int $feedMinCursor,
        public int $pollInterval,
        public ?string $licenseUri,
        public ?string $activeGeneration,
        public ?string $activeNextUri,
        public ?string $pendingGeneration,
        public ?string $pendingNextUri,
        public bool $enabled,
        public SourceHealth $status,
        public DateTimeImmutable $monitorStartedAt,
        public ?DateTimeImmutable $lastAttemptAt,
        public ?DateTimeImmutable $lastSuccessAt,
        public int $consecutiveFailures,
        public ?DateTimeImmutable $retryAfterAt,
        public ?string $lastErrorCode,
        public ?string $lastErrorDetail,
        public ?string $lastErrorDebug,
        public bool $hideOnFailure,
        public ?int $failureThreshold,
        public ?int $staleAfterSeconds,
        public ?DateTimeImmutable $hiddenSince,
        public ?int $policyDueAt,
        public ?string $visibilityAfterGeneration,
        public ?int $visibilityAfterId,
        public ?Text $name = null,
        public ?DateTimeImmutable $descriptorCheckedAt = null,
        public ?string $publisherUrl = null,
    ) {}
}
