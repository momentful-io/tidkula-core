<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\System;

use DateTimeImmutable;
use InvalidArgumentException;
use Tidkula\Core\Domain\Protocol\WireValidator;

/** @internal Exact cleanup exceptions never affect visibility or original revision ordering. */
final readonly class Retention
{
    /** @var array<string, true> */
    public array $ids;
    /** @var array<string, true> */
    public array $publishers;
    /** @var array<string, true> */
    public array $types;
    /** @param list<string> $ids
     * @param list<string> $publishers
     * @param list<string> $types */
    public function __construct(public ?int $days = 0, array $ids = [], array $publishers = [], array $types = [])
    {
        if (null !== $days && $days < 0) {
            throw new InvalidArgumentException('expiry.expired_payload_retention_days must be nonnegative or null.');
        }
        foreach ([$ids, $publishers, $types] as $list) {
            foreach ($list as $uri) {
                if ('' === $uri || strlen($uri) > 2048 || preg_match('/[\x00-\x20\x7f]/', $uri)
                    || !preg_match('/\A[A-Za-z][A-Za-z0-9+.-]*:/', $uri)) {
                    throw new InvalidArgumentException('Expiry keep lists require nonempty absolute URI values.');
                }
            }
        }
        $this->ids = array_fill_keys($ids, true);
        $this->publishers = array_fill_keys($publishers, true);
        $this->types = array_fill_keys($types, true);
    }
    public function cutoff(DateTimeImmutable $now): ?string
    {
        // A duration beyond DATE's complete finite year range cannot expire a valid payload.
        if (null === $this->days || $this->days > 3660000) {
            return null;
        }
        return WireValidator::storageTime($now->modify('-' . $this->days . ' days'));
    }
}
