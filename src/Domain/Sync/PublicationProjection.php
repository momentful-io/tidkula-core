<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use DateTimeImmutable;
use Tidkula\Core\Api\Publication\PublicationStatus;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Domain\Search\TimeRange;

/** @internal */
final readonly class PublicationProjection
{
    public function __construct(
        public string $publisherUri,
        public string $publicationUri,
        public ?int $revision = null,
        public ?string $hash = null,
        public ?PublicationStatus $status = null,
        public ?string $canonicalJson = null,
        public ?DateTimeImmutable $updatedAt = null,
        public ?DateTimeImmutable $expiresAt = null,
        public ?Structure $structure = null,
        public ?string $searchText = null,
        public int $byteLength = 0,
        public int $sortUndated = 1,
        public int $sortStart = 0,
        public TimeRange $time = new TimeRange(null),
        public LocationProjection $location = new LocationProjection(),
        public ?string $sortName = null,
        public ?string $locationText = null,
    ) {}
}
