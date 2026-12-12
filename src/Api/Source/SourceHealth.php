<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

/** @api Administrative source health. */
enum SourceHealth: string
{
    case New = 'new';
    case Ok = 'ok';
    case Partial = 'partial';
    case Error = 'error';
    case Disabled = 'disabled';
}
