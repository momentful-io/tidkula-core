<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

/** @api */
final class FeedGone extends CoreException
{
    public function __construct(public readonly string $descriptor)
    {
        parent::__construct(
            'The requested feed generation is obsolete.',
            410,
            'resync-required',
            'Restart from the current service descriptor.',
        );
    }
}
