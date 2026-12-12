<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
enum TransportState: string
{
    case Updated = 'updated';
    case Deleted = 'deleted';
}
