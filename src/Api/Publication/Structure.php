<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum Structure: string
{
    case Collection = 'collection';
    case Entry = 'entry';
}
