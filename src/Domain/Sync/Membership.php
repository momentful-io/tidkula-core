<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
final readonly class Membership
{
    public function __construct(
        public MembershipKind $kind,
        public string $value,
    ) {}
}
