<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

/** @internal */
enum ExportState: string
{
    case Absent = 'absent';
    case Updated = 'updated';
    case Deleted = 'deleted';
}
