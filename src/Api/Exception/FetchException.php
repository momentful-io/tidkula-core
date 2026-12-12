<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;

/** @api */
final class FetchException extends CoreException
{
    public function __construct(
        public readonly string $reason,
        ?Throwable $previous = null,
        ?string $message = null,
    ) {
        parent::__construct($message ?? 'DATE request failed: ' . $reason . '.', previous: $previous);
    }

    public function detail(): string
    {
        $previous = $this->getPrevious();
        if (!$previous instanceof TransportExceptionInterface) {
            return $this->getMessage();
        }
        // Even a credential-free authority can have secrets in its path/query.
        // Keep Symfony's cause, but omit request URLs from operator diagnostics.
        $cause = mb_scrub($previous->getMessage(), 'UTF-8');
        $cause = preg_replace('~https?://[^\s"<>]+~iu', '[request URL]', $cause) ?? '';
        $cause = preg_replace('/[\x00-\x1f\x7f]+/u', ' ', $cause) ?? '';

        return $this->getMessage() . ' ' . trim($cause);
    }
}
