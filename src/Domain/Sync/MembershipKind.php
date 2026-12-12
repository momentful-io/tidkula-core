<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

/** @internal */
enum MembershipKind: string
{
    case Type = 'type';
    case Language = 'language';
    case LanguageBase = 'language-base';
}
