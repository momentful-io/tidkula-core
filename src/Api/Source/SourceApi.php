<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Source;

/** @api Source admission, synchronization and administrative status. Failures extend CoreException. */
interface SourceApi
{
    /** @return list<SourceInfo> */
    public function list(): array;
    /** @return list<SourceStatus> */
    public function status(): array;
    public function load(SourceDefinition $source): int;
    public function sync(int $sourceId): SyncResult;
    public function rebuild(int $sourceId): void;
    public function remove(int $sourceId): void;
}
