<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

use DateTimeImmutable;
use Tidkula\Core\Api\Publication\Text;

/** @api */
final readonly class SourceInfo
{
    public function __construct(
        public int $id,
        public string $publisher,
        public bool $enabled,
        public ?DateTimeImmutable $lastAttempt,
        public ?DateTimeImmutable $lastSuccess,
        public int $consecutiveFailures,
        public ?string $error,
        public ?Text $name = null,
        public ?Text $displayName = null,
        public ?string $url = null,
    ) {}
}
