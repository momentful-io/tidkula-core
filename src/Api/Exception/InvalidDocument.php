<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

/** @api */
final class InvalidDocument extends CoreException
{
    public function __construct(
        public readonly string $reason,
        string $message,
        public readonly ?string $location = null,
    ) {
        parent::__construct($message, 'revision-conflict' === $reason ? 409 : 422, $reason);
    }
}
