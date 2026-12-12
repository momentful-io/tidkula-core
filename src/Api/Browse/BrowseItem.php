<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

use Tidkula\Core\Api\Publication\ConcreteTime;
use Tidkula\Core\Api\Publication\Publication;
use Tidkula\Core\Api\Publication\Text;

/** @api Directory rows decode selected metadata, never the full Publication. */
final readonly class BrowseItem
{
    public function __construct(
        public string $id,
        public Text $name,
        public ?string $defaultLanguage,
        public ?Publication $publication = null,
        public ?string $eventStatus = null,
        public ?ConcreteTime $time = null,
    ) {}
}
