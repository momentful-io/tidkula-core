<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Record
{
    /**
     * @param list<string> $contentTypes
     * @param list<Representation> $representations
     * @param list<string>|null $contentLanguages
     * @param list<string>|null $keywords
     * @param list<string>|null $topics
     * @param list<Media>|null $media
     * @param list<Relation>|null $relations
     */
    public function __construct(
        public Structure $structure,
        public array $contentTypes,
        public Text $name,
        public string $url,
        public array $representations,
        public ?string $subject = null,
        public ?string $sourceType = null,
        public ?Text $summary = null,
        public ?string $defaultLanguage = null,
        public ?array $contentLanguages = null,
        public ?ConcreteTime $time = null,
        public ?Location $location = null,
        public ?array $keywords = null,
        public ?array $topics = null,
        public ?array $media = null,
        public ?string $eventStatus = null,
        public ?AttendanceMode $eventAttendanceMode = null,
        public ?VirtualLocation $virtualLocation = null,
        public ?string $license = null,
        public ?array $relations = null,
        public ?OpaqueJson $extensions = null,
    ) {}
}
