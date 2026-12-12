<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

/** @api */
final class InvalidQuery extends CoreException
{
    public function __construct(
        string $message = 'Invalid search parameters.',
        int $status = 400,
        string $problem = 'invalid-request',
    ) {
        parent::__construct($message, $status, $problem, $message);
    }
}
