<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

/** @api */
enum BrowseOrder: string
{
    case Name = 'name';
    case NameDescending = 'name-desc';
    case Date = 'date';
    case Chronological = 'chronological';
}
