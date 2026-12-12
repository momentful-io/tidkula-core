<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Publication;

/** @api */
final readonly class Representation
{
    public function __construct(
        public string $href,
        public string $mediaType,
        public RepresentationScope $scope,
        public ?string $profile = null,
        public ?string $language = null,
        public ?OpaqueJson $selector = null,
    ) {}
}
