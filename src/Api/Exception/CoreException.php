<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

use RuntimeException;
use Throwable;
use Tidkula\Core\Api\Source\Diagnostics;

/** @api One catchable failure boundary. getMessage()/previous are operator diagnostics. */
class CoreException extends RuntimeException
{
    public function __construct(
        string $message,
        public readonly int $status = 503,
        public readonly string $problem = 'temporarily-unavailable',
        public readonly string $publicDetail = 'temporarily unavailable',
        public readonly bool $budget = false,
        ?Throwable $previous = null,
        public readonly Diagnostics $diagnostics = new Diagnostics(),
    ) {
        parent::__construct($message, 0, $previous);
    }
}
