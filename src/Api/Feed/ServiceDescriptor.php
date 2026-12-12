<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

use Tidkula\Core\Api\Publication\Text;

/** @api */
final readonly class ServiceDescriptor
{
    /**
     * @param list<Role> $roles
     * @param list<string> $profiles
     * @param list<FeedDescriptor> $feeds
     */
    public function __construct(
        public string $id,
        public Text $name,
        public array $roles,
        public array $profiles,
        public array $feeds = [],
        public ?string $search = null,
        public ?string $url = null,
    ) {}
}
