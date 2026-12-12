<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Export;

use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Domain\Protocol\TextRules;

/** @internal The service name exists independently of feed export being enabled. */
final readonly class ServiceSettings
{
    public Text $name;
    public function __construct(mixed $name = 'Tidkula')
    {
        $this->name = TextRules::configuredName($name);
    }
}
