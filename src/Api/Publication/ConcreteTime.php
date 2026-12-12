<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

use LogicException;

/** @api */
final readonly class ConcreteTime
{
    public function __construct(
        public TimeKind $kind,
        public ?string $start = null,
        public ?string $end = null,
        public ?string $at = null,
        public ?string $timezone = null,
    ) {}
    public function startValue(): string
    {
        return $this->at ?? $this->start ?? throw new LogicException('Concrete timestamp has no start.');
    }
}
