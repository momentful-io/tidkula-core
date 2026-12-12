<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum TimeKind: string
{
    case Interval = 'interval';
    case Instant = 'instant';
    case Start = 'start';
    case Date = 'date';
}
