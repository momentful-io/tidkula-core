<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum RepresentationScope: string
{
    case Occurrence = 'occurrence';
    case Item = 'item';
    case Collection = 'collection';
}
