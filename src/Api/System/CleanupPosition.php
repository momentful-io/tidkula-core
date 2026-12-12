<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\System;

use InvalidArgumentException;

/** @api Resume one bounded cleanup pass; restart from null after policy changes. */
final readonly class CleanupPosition
{
    public function __construct(public string $expiresAt, public int $id)
    {
        if ($id < 1 || !preg_match('/\A\+[0-9]{6}-[0-9]{2}-[0-9]{2}T[0-9]{2}:[0-9]{2}:[0-9]{2}Z\z/D', $expiresAt)) {
            throw new InvalidArgumentException('Cleanup position requires a stored UTC deadline and positive row ID.');
        }
    }
}
