<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Exception;

/** @api */
final class WorkBudgetExceeded extends CoreException
{
    public function __construct()
    {
        parent::__construct(
            'Search work budget exceeded. Narrow the query or raise tidkula_core.search.work_budget.',
            publicDetail: 'narrow the query',
            budget: true,
        );
    }
}
