<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use JsonException;
use stdClass;
use Tidkula\Core\Api\Publication\Address;
use Tidkula\Core\Api\Publication\AttendanceMode;
use Tidkula\Core\Api\Publication\ConcreteTime;
use Tidkula\Core\Api\Publication\Geo;
use Tidkula\Core\Api\Publication\Location;
use Tidkula\Core\Api\Publication\Media;
use Tidkula\Core\Api\Publication\MediaRole;
use Tidkula\Core\Api\Publication\OpaqueJson;
use Tidkula\Core\Api\Publication\Publication;
use Tidkula\Core\Api\Publication\PublicationStatus;
use Tidkula\Core\Api\Publication\Record;
use Tidkula\Core\Api\Publication\Relation;
use Tidkula\Core\Api\Publication\Representation;
use Tidkula\Core\Api\Publication\RepresentationScope;
use Tidkula\Core\Api\Publication\Structure;
use Tidkula\Core\Api\Publication\Text as TextValue;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Publication\VirtualLocation;
use Tidkula\Core\Api\Publication\WithdrawalReason;

/** @internal Pure typed views of complete original JSON, without a validation-service dependency. */
final readonly class Originals
{
    public function __construct(private CanonicalJson $canonical = new CanonicalJson()) {}

    /** Stored originals have already passed validation. Keep the original value forms. */
    public function stored(string $json): Publication
    {
        if (!str_starts_with($json, '{')) {
            throw new JsonException('Stored canonical Publication is not a valid JSON object.');
        }
        return $this->fromDecoded(json_decode($json, false, 32, JSON_THROW_ON_ERROR), $json);
    }

    public function fromDecoded(stdClass $publication, ?string $json = null): Publication
    {
        return new Publication(
            $publication->id,
            $publication->publisher,
            (int) $publication->revision,
            $publication->updated,
            PublicationStatus::from($publication->status),
            $json ?? $this->canonical->encode($publication),
            isset($publication->record) ? $this->record(
                $publication->record,
            ) : null,
            $publication->expires ?? null,
            isset($publication->reason) ? WithdrawalReason::from(
                $publication->reason,
            ) : null,
            $this->opaque($publication->extensions ?? null),
            $publication->requiredExtensions ?? null,
        );
    }

    private function record(stdClass $record): Record
    {
        return new Record(
            Structure::from($record->structure),
            $record->contentTypes,
            $this->text(
                $record->name,
            ),
            $record->url,
            array_values(array_map(fn(
                stdClass $value,
            ): Representation => new Representation(
                $value->href,
                $value->mediaType,
                RepresentationScope::from($value->scope),
                $value->profile ?? null,
                $value->language ?? null,
                $this->opaque($value->selector ?? null),
            ), $record->representations)),
            $record->subject ?? null,
            $record->sourceType ?? null,
            isset($record->summary) ? $this->text($record->summary) : null,
            $record->defaultLanguage ?? null,
            $record->contentLanguages ?? null,
            isset($record->time) ? $this->time($record->time) : null,
            isset($record->location) ? $this->location(
                $record->location,
            ) : null,
            $record->keywords ?? null,
            $record->topics ?? null,
            isset($record->media) ? array_values(array_map(fn(stdClass $value): Media => new Media(
                MediaRole::from(
                    $value->role,
                ),
                $value->url,
                $value->mediaType,
                isset($value->width) ? (int) $value->width : null,
                isset($value->height) ? (int) $value->height : null,
                isset($value->alt) ? $this->text(
                    $value->alt,
                ) : null,
            ), $record->media)) : null,
            $record->eventStatus ?? null,
            isset($record->eventAttendanceMode) ? AttendanceMode::from(
                $record->eventAttendanceMode,
            ) : null,
            isset($record->virtualLocation) ? new VirtualLocation(
                $record->virtualLocation->url,
                isset($record->virtualLocation->name) ? $this->text($record->virtualLocation->name) : null,
            ) : null,
            $record->license ?? null,
            isset($record->relations) ? array_values(array_map(static fn(
                stdClass $value,
            ): Relation
                => new Relation($value->predicate, $value->target), $record->relations)) : null,
            $this->opaque(
                $record->extensions ?? null,
            ),
        );
    }

    private function text(string|stdClass $value): TextValue
    {
        return is_string($value) ? new TextValue($value) : new TextValue(null, get_object_vars($value));
    }

    private function time(stdClass $time): ConcreteTime
    {
        return new ConcreteTime(
            TimeKind::from($time->kind),
            $time->start ?? null,
            $time->end ?? null,
            $time->at ?? null,
            $time->timezone ?? null,
        );
    }

    private function location(stdClass $location): Location
    {
        $address = $location->address ?? null;
        return new Location(
            isset($location->name) ? $this->text($location->name) : null,
            null === $address ? null : new Address(
                $address->streetAddress ?? null,
                $address->postalCode ?? null,
                $address->addressLocality ?? null,
                $address->addressRegion ?? null,
                $address->addressCountry ?? null,
            ),
            isset($location->geo) ? new Geo((float) $location->geo->latitude, (float) $location->geo->longitude) : null,
        );
    }

    private function opaque(mixed $value): ?OpaqueJson
    {
        return null === $value ? null : new OpaqueJson($this->canonical->encode($value));
    }
}
