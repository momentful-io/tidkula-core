<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain;

use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\IndexUnavailable;

/** @internal Shared by the topic APIs; preserves one catchable public failure boundary. */
final class ApiCall
{
    /** @template T
     * @param callable(): T $operation
     * @return T */
    public static function run(callable $operation): mixed
    {
        try {
            return $operation();
        } catch (CoreException $error) {
            throw $error;
        } catch (Throwable $error) {
            throw new IndexUnavailable($error->getMessage(), previous: $error);
        }
    }
}
