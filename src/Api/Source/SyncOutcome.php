<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

/** @api */
enum SyncOutcome: string
{
    case Ok = 'ok';
    case Error = 'error';
    case Partial = 'partial';
    case Obsolete = 'obsolete';
    case Skipped = 'skipped';
    case Waiting = 'waiting';
    case Disabled = 'disabled';
}
