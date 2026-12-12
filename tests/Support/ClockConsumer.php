<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Psr\Clock\ClockInterface as PsrClockInterface;
use Symfony\Component\Clock\ClockInterface;

final readonly class ClockConsumer
{
    public function __construct(public ClockInterface $clock, public PsrClockInterface $psrClock) {}
}
