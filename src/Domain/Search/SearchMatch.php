<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

/** @internal Only the trusted original and keyset/byte metadata cross the bounded search read boundary. */
final readonly class SearchMatch
{
    public function __construct(
        public int $id,
        public string $canonicalJson,
        public int $byteLength,
        public int $sortUndated,
        public int $sortStart,
    ) {}
}
