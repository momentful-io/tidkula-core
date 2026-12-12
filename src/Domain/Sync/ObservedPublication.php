<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
final readonly class ObservedPublication
{
    public function __construct(
        public int $id,
        public bool $changed,
    ) {}
}
