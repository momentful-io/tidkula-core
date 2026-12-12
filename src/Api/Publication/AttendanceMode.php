<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
enum AttendanceMode: string
{
    case Offline = 'https://schema.org/OfflineEventAttendanceMode';
    case Online = 'https://schema.org/OnlineEventAttendanceMode';
    case Mixed = 'https://schema.org/MixedEventAttendanceMode';
}
