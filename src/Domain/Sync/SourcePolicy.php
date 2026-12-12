<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use InvalidArgumentException;

/** @internal Validated administrator policy; no universal failure/age threshold. */
final readonly class SourcePolicy
{
    public function __construct(
        public bool $hideUnreachable = false,
        public ?int $failureThreshold = null,
        public ?int $staleAfterSeconds = null,
    ) {
        if ((null !== $failureThreshold && $failureThreshold < 1)
            || (null !== $staleAfterSeconds && $staleAfterSeconds < 1)
            || ($hideUnreachable && (null === $failureThreshold || null === $staleAfterSeconds))) {
            throw new InvalidArgumentException(
                'source_policy requires positive failure_threshold and stale_after_seconds when enabled.',
            );
        }
    }
    public function deadline(SourceState $source): ?int
    {
        if (!$this->hideUnreachable || $source->consecutiveFailures < $this->failureThreshold
            || null !== $source->hiddenSince) {
            return null;
        }
        $start = ($source->lastSuccessAt ?? $source->monitorStartedAt)->getTimestamp();
        $seconds = $this->staleAfterSeconds ?? 0;
        return $start > PHP_INT_MAX - $seconds ? PHP_INT_MAX : $start + $seconds;
    }
}
