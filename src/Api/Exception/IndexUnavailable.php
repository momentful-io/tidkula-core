<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

use Throwable;
use Tidkula\Core\Api\Source\Diagnostics;

/** @api */
final class IndexUnavailable extends CoreException
{
    public function __construct(
        string $message,
        ?Throwable $previous = null,
        Diagnostics $diagnostics = new Diagnostics(),
    ) {
        parent::__construct($message, previous: $previous, diagnostics: $diagnostics);
    }
}
