<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\Persistence;

use DateTimeImmutable;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Source\Diagnostics;
use Tidkula\Core\Api\Source\SourceHealth;
use Tidkula\Core\Api\Source\SourceStatus;
use Tidkula\Core\Domain\Protocol\TextRules;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\TimeRange;
use Tidkula\Core\Domain\Sync\PublicationProjection;
use Tidkula\Core\Domain\Sync\SourceState;

/** @internal DBAL values are converted here; rows never leave persistence. */
final class Rows
{
    public static function instant(?string $value): ?DateTimeImmutable
    {
        return null === $value ? null : new DateTimeImmutable($value);
    }

    public static function text(?string $json): ?Text
    {
        return null === $json ? null : TextRules::view(json_decode($json, false, 16, JSON_THROW_ON_ERROR));
    }

    /** @param array<string, mixed> $row */
    public static function source(array $row): SourceState
    {
        return new SourceState(
            (int) $row['id'],
            $row['descriptor_uri'],
            $row['publisher_uri'],
            $row['configured_feed_id'],
            $row['feed_id'],
            $row['feed_url'],
            $row['feed_epoch'],
            (int) $row['feed_min_cursor'],
            (int) $row['poll_interval'],
            $row['license_uri'],
            $row['active_generation'],
            $row['active_next_uri'],
            $row['pending_generation'],
            $row['pending_next_uri'],
            (bool) $row['enabled'],
            SourceHealth::from($row['status']),
            new DateTimeImmutable($row['monitor_started_at']),
            self::instant($row['last_attempt_at']),
            self::instant($row['last_success_at']),
            (int) $row['consecutive_failures'],
            self::instant($row['retry_after_at']),
            $row['last_error_code'],
            $row['last_error_detail'],
            $row['last_error_debug'],
            (bool) $row['hide_on_failure'],
            null === $row['failure_threshold'] ? null : (int) $row['failure_threshold'],
            null === $row['stale_after_seconds'] ? null : (int) $row['stale_after_seconds'],
            self::instant($row['hidden_since']),
            null === $row['policy_due_at'] ? null : (int) $row['policy_due_at'],
            $row['visibility_after_generation'],
            null === $row['visibility_after_id'] ? null : (int) $row['visibility_after_id'],
            self::text($row['publisher_name']),
            self::instant($row['descriptor_checked_at']),
            $row['publisher_url'],
        );
    }

    /** @param array<string, mixed> $row */
    public static function status(array $row, bool $detail, bool $debug): SourceStatus
    {
        return new SourceStatus(
            (int) $row['id'],
            $row['publisher_uri'],
            $row['feed_url'],
            (bool) $row['enabled'],
            SourceHealth::from($row['status']),
            self::instant($row['last_attempt_at']),
            self::instant($row['last_success_at']),
            (int) $row['consecutive_failures'],
            self::instant($row['retry_after_at']),
            self::instant($row['hidden_since']),
            $row['last_error_code'],
            new Diagnostics($detail ? $row['last_error_detail'] : null, $debug ? $row['last_error_debug'] : null),
            self::text($row['publisher_name']),
        );
    }

    /** @param array<string, mixed> $row */
    public static function time(array $row): TimeRange
    {
        return new TimeRange(
            null === $row['time_kind'] ? null : TimeKind::from($row['time_kind']),
            self::instant($row['start_utc']),
            self::instant(
                $row['end_utc'],
            ),
            $row['start_date'],
            $row['end_date'],
            $row['timezone'],
        );
    }

    /** @return array<string, mixed> */
    public static function projection(PublicationProjection $projection): array
    {
        return [
            'publisher_uri' => $projection->publisherUri,
            'publication_uri' => $projection->publicationUri,
            'origin_revision' => $projection->revision,
            'origin_hash' => $projection->hash,
            'origin_status' => $projection->status?->value,
            'publication_json' => $projection->canonicalJson,
            'origin_updated_at' => null === $projection->updatedAt ? null : WireValidator::storageTime(
                $projection->updatedAt,
            ),
            'expires_at' => null === $projection->expiresAt ? null : WireValidator::storageTime(
                $projection->expiresAt,
            ),
            'structure' => $projection->structure?->value,
            'search_text' => $projection->searchText,
            'sort_name' => $projection->sortName,
            'location_text' => $projection->locationText,
            'publication_bytes' => $projection->byteLength,
            'sort_undated' => $projection->sortUndated,
            'sort_start' => $projection->sortStart,
            'time_kind' => $projection->time->kind?->value,
            'start_utc' => null === $projection->time->startUtc ? null : WireValidator::storageTime(
                $projection->time->startUtc,
            ),
            'end_utc' => null === $projection->time->endUtc ? null : WireValidator::storageTime(
                $projection->time->endUtc,
            ),
            'start_date' => $projection->time->startDate,
            'end_date' => $projection->time->endDate,
            'timezone' => $projection->time->timezone,
            'location_country_code' => $projection->location->countryCode,
            'location_region' => $projection->location->region,
            'location_postal_code' => $projection->location->postalCode,
            'location_locality' => $projection->location->locality,
            'location_latitude' => $projection->location->latitude,
            'location_longitude' => $projection->location->longitude,
        ];
    }
}
