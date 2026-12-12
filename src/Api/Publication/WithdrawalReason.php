<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum WithdrawalReason: string
{
    case Deleted = 'deleted';
    case Unpublished = 'unpublished';
    case Expired = 'expired';
    case Other = 'other';
}
