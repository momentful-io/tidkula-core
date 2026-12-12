<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Browse;

use DateTimeImmutable;
use DateTimeZone;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Search\SearchRequest;

/** @api Local discovery, independent of the public DATE search profile. Dates are inclusive civil dates. */
final readonly class BrowseRequest
{
    /** @param list<string> $excludedTypes */
    public function __construct(
        public PageWindow $window = new PageWindow(),
        public BrowseOrder $order = BrowseOrder::Name,
        public ?Structure $structure = null,
        public ?string $type = null,
        public array $excludedTypes = [],
        public ?string $publisher = null,
        public string $q = '',
        public string $location = '',
        public ?string $from = null,
        public ?string $to = null,
        public string $timezone = 'UTC',
        public bool $hidePast = false,
        public int $pastAfterDays = 1,
        public ?string $partOf = null,
        public bool $includePublications = false,
    ) {
        if ($pastAfterDays < 0 || $pastAfterDays > 365000 || mb_strlen($location, 'UTF-8') > 512
            || !mb_check_encoding($location, 'UTF-8') || count($excludedTypes) > 32
            || ($includePublications && $window->perPage > 100)) {
            throw new InvalidQuery('Invalid browse parameters.');
        }
        // Reuse public URI/text validation, without changing DATE parameters or ordering.
        $filters = ['q' => $q, 'timezone' => $timezone];
        foreach (['type' => $type, 'publisher' => $publisher] as $key => $value) {
            if (null !== $value) {
                $filters[$key] = $value;
            }
        }
        if (null !== $partOf) {
            $filters += ['relationPredicate' => 'https://schema.org/isPartOf', 'relationTarget' => $partOf];
        }
        SearchRequest::parse(http_build_query($filters, '', '&', PHP_QUERY_RFC3986));
        foreach ($excludedTypes as $excluded) {
            SearchRequest::parse('type=' . rawurlencode($excluded));
        }
        foreach ([$from, $to] as $date) {
            if (null === $date) {
                continue;
            }
            $parsed = DateTimeImmutable::createFromFormat('!Y-m-d', $date, new DateTimeZone($timezone));
            if (false === $parsed || $parsed->format('Y-m-d') !== $date) {
                throw new InvalidQuery('Invalid date.');
            }
        }
        if (null !== $from && null !== $to && $from > $to) {
            throw new InvalidQuery('Invalid date range.');
        }
    }
}
