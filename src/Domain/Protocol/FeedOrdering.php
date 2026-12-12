<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

/** @internal The two DATE feed orderings; local export uses change numbers. */
enum FeedOrdering
{
    case ChangeNumber;
    case TimestampId;
}
