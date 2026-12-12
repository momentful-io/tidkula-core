<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

/** @api */
enum Role: string
{
    case Publisher = 'publisher';
    case Index = 'index';
}
