<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

use Tidkula\Core\Api\Wire;

/** @api */
final readonly class SourceDefinition
{
    public function __construct(
        public string $descriptor,
        public string $publisher,
        public ?string $feedId = null,
    ) {
        Wire::origin($descriptor);
        Wire::origin($publisher);
        if (null !== $feedId) {
            Wire::origin($feedId);
        }
    }
}
