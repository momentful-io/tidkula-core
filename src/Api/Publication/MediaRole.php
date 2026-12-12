<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum MediaRole: string
{
    case Icon = 'icon';
    case Thumbnail = 'thumbnail';
    case Banner = 'banner';
}
