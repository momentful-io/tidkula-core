<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use Tidkula\Core\Api\Publication\Relation;

/** @internal */
final readonly class PreparedPublication
{
    /**
     * @param list<Relation> $relations
     * @param list<Membership> $memberships
     */
    public function __construct(
        public PublicationProjection $projection,
        public array $relations,
        public array $memberships,
    ) {}
}
