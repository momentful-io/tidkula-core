<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

use DateTimeImmutable;
use Tidkula\Core\Api\Publication\Text;

/** @api Operator status without persistence generations, cursors or visibility frontiers. */
final readonly class SourceStatus
{
    public function __construct(
        public int $id,
        public string $publisher,
        public string $feed,
        public bool $enabled,
        public SourceHealth $health,
        public ?DateTimeImmutable $lastAttempt,
        public ?DateTimeImmutable $lastSuccess,
        public int $consecutiveFailures,
        public ?DateTimeImmutable $retryAt,
        public ?DateTimeImmutable $hiddenSince,
        public ?string $error,
        public Diagnostics $diagnostics = new Diagnostics(),
        public ?Text $name = null,
        public ?Text $displayName = null,
    ) {}
}
