<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

/** @internal Bounded transport selection. Deleted items never load the former payload. */
final readonly class ExportRecord
{
    public function __construct(
        public string $uri,
        public int $change,
        public ExportState $state,
        public ?string $canonicalJson,
    ) {}
}
