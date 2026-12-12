<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\HttpClient;

/** @internal */
final readonly class HttpResponse
{
    public function __construct(
        public int $status,
        public string $body,
        public ?string $retryAfter,
        public string $requestUri,
    ) {}
}
