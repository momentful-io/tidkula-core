<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use DateTimeImmutable;
use DateTimeZone;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Search\SearchRequest as Query;
use Tidkula\Core\Api\Wire;

/** @internal Concrete windows only; local civil days are never assumed to be 24 elapsed hours. */
final class Temporal
{
    private readonly DateTimeZone $zone;
    private readonly ?DateTimeImmutable $from;
    private readonly ?DateTimeImmutable $until;

    public function __construct(private readonly Query $query)
    {
        $parameters = $query->parameters;
        $this->zone = new DateTimeZone($parameters['timezone']);
        if (isset($parameters['from'])) {
            $this->from = Wire::timestamp($parameters['from']);
            $this->until = Wire::timestamp($parameters['until']);
        } elseif (isset($parameters['dateFrom'])) {
            $this->from = self::boundary($parameters['dateFrom'], $this->zone);
            $this->until = self::boundary($parameters['dateUntil'], $this->zone);
        } else {
            $this->from = $this->until = null;
        }
    }

    /** Fixed ingestion sort, independent of the request zone.
 */
    public static function orderStart(TimeRange $row): int
    {
        if (null === $row->kind?->value) {
            return 0;
        }
        return TimeKind::Date === $row->kind
            ? self::boundary($row->dateStart(), new DateTimeZone($row->timezone ?? 'UTC'))->getTimestamp()
            : $row->instantStart()->getTimestamp();
    }

    public function start(TimeRange $row): ?DateTimeImmutable
    {
        return TimeKind::Date === $row->kind
            ? self::boundary($row->dateStart(), $this->recordZone($row))
            : $row->startUtc;
    }

    public function matches(TimeRange $row): bool
    {
        if (null === $this->from) {
            return true;
        }
        if (null === $row->kind?->value) {
            return 'true' === $this->query->parameters['includeUndated'];
        }
        $start = $this->start($row);
        if (TimeKind::Date === $row->kind) {
            $end = self::boundary($row->dateEnd(), $this->recordZone($row));
            if ($end <= $start) {
                return false; // A completely skipped civil day contributes no interval.
            }
            if (isset($this->query->parameters['dateFrom'])) {
                return $row->startDate < $this->query->parameters['dateUntil']
                    && $row->endDate > $this->query->parameters['dateFrom'];
            }
        } else {
            $end = $row->endUtc;
        }
        if ($this->from >= $this->until) {
            return false; // A skipped query date can have an empty elapsed-time window.
        }

        return in_array($row->kind, [TimeKind::Date, TimeKind::Interval], true)
            ? $start < $this->until && $end > $this->from
            : $start >= $this->from && $start < $this->until;
    }

    public function from(): ?DateTimeImmutable
    {
        return $this->from;
    }
    public function until(): ?DateTimeImmutable
    {
        return $this->until;
    }
    public function includesUndated(): bool
    {
        return 'true' === $this->query->parameters['includeUndated'];
    }

    private function recordZone(TimeRange $row): DateTimeZone
    {
        return null === $row->timezone ? $this->zone : new DateTimeZone($row->timezone);
    }

    /** First real instant of a date, including midnight gaps/overlaps and dateline jumps. */
    public static function boundary(string $date, DateTimeZone $zone): DateTimeImmutable
    {
        $nominal = new DateTimeImmutable($date . 'T00:00:00Z');
        $midnight = $nominal->getTimestamp();
        $transitions = $zone->getTransitions($midnight - 259200, $midnight + 259200);
        if (!isset($transitions[0])) {
            // Legacy IANA identifiers such as CET can be fixed-offset PHP zones.
            return new DateTimeImmutable($date . 'T00:00:00', $zone);
        }
        $first = null;
        foreach ($transitions as $index => $transition) {
            $start = max($transition['ts'], $midnight - $transition['offset']);
            $end = min(
                $transitions[$index + 1]['ts'] ?? $midnight + 259200,
                $midnight + 86400 - $transition['offset'],
            );
            if ($start < $end && (null === $first || $start < $first)) {
                $first = $start;
            }
        }
        // A missing date has the next date's boundary, so [missing,next) is empty.
        return null === $first ? self::boundary($nominal->modify('+1 day')->format('X-m-d'), $zone)
            : new DateTimeImmutable('@' . $first);
    }
}
