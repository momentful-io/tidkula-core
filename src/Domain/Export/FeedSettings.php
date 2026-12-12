<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

use InvalidArgumentException;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Wire;

/** @internal */
final readonly class FeedSettings
{
    public function __construct(
        public ?string $licenseUri = null,
        public int $pageSize = 100,
        public int $pollInterval = 60,
    ) {
        if ($pageSize < 1 || $pageSize > 100 || $pollInterval < 1 || $pollInterval > 86400) {
            throw new InvalidArgumentException('feed.page_size must be 1..100 and poll_interval 1..86400.');
        }
        if (null !== $licenseUri) {
            try {
                Wire::origin($licenseUri);
            } catch (InvalidDocument $error) {
                throw new InvalidArgumentException(
                    'feed.license_uri must be a canonical public HTTPS terms URI.',
                    previous: $error,
                );
            }
        }
    }
}
