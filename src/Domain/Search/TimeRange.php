<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use DateTimeImmutable;
use LogicException;
use Tidkula\Core\Api\Publication\TimeKind;

/** @internal */
final readonly class TimeRange
{
    public function __construct(
        public ?TimeKind $kind,
        public ?DateTimeImmutable $startUtc = null,
        public ?DateTimeImmutable $endUtc = null,
        public ?string $startDate = null,
        public ?string $endDate = null,
        public ?string $timezone = null,
    ) {}
    public function dateStart(): string
    {
        return $this->startDate ?? throw new LogicException('A date range needs its start date.');
    }

    public function dateEnd(): string
    {
        return $this->endDate ?? throw new LogicException('A date range needs its end date.');
    }

    public function instantStart(): DateTimeImmutable
    {
        return $this->startUtc ?? throw new LogicException('A timestamp range needs its start instant.');
    }
}
