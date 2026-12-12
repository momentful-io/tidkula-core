<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use Tidkula\Core\Api\Publication\Publication;
use Tidkula\Core\Api\Publication\PublicationStatus;
use Tidkula\Core\Api\Publication\Text;
use Tidkula\Core\Api\Publication\TimeKind;
use Tidkula\Core\Api\Wire;
use Tidkula\Core\Domain\Search\NameKey;
use Tidkula\Core\Domain\Search\Temporal;
use Tidkula\Core\Domain\Search\TimeRange;

/** @internal Pure preparation before acquiring the writer lock. Originals stay authoritative. */
final readonly class Projection
{
    public function prepare(Publication $publication): PreparedPublication
    {
        $record = $publication->record;
        $time = $record?->time;
        $kind = $time?->kind;
        $range = new TimeRange(
            $kind,
            null === $kind || TimeKind::Date === $kind ? null
                : Wire::timestamp($time->startValue()),
            null === $kind || TimeKind::Date === $kind || null === $time->end ? null
                : Wire::timestamp($time->end),
            null !== $time && TimeKind::Date === $kind ? $time->start : null,
            null !== $time && TimeKind::Date === $kind ? $time->end : null,
            $time?->timezone,
        );
        $text = null;
        if (PublicationStatus::Active === $publication->status && null !== $record) {
            $parts = [...$this->values($record->name), ...$this->values($record->summary), ...($record->keywords ?? []),
                ...$this->values($record->location?->name), ...$this->values($record->virtualLocation?->name)];
            $text = mb_convert_case(implode(' ', $parts), MB_CASE_FOLD, 'UTF-8');
        }
        $address = $record?->location?->address;
        $coordinates = $record?->location?->geo;
        $projection = new PublicationProjection(
            $publication->publisher,
            $publication->id,
            $publication->revision,
            hash('sha256', $publication->canonicalJson),
            $publication->status,
            $publication->canonicalJson,
            Wire::timestamp($publication->updated),
            null === $publication->expires ? null : Wire::timestamp($publication->expires),
            $record?->structure,
            $text,
            strlen($publication->canonicalJson),
            null === $kind ? 1 : 0,
            Temporal::orderStart($range),
            $range,
            new LocationProjection(
                $address?->addressCountry,
                $address?->addressRegion,
                $address?->postalCode,
                $address?->addressLocality,
                $coordinates?->latitude,
                $coordinates?->longitude,
            ),
            null === $record ? null : NameKey::text($record->name, $record->defaultLanguage),
            null === $record?->location ? null : mb_convert_case(implode(" ", [
                ...$this->values($record->location->name), $address->addressLocality ?? "",
                $address->addressRegion ?? "", $address->postalCode ?? "", $address->addressCountry ?? "",
            ]), MB_CASE_FOLD, "UTF-8"),
        );
        $memberships = [];
        foreach ($record->contentTypes ?? [] as $type) {
            $memberships['type' . "\0" . $type] = new Membership(MembershipKind::Type, $type);
        }
        foreach ($record->contentLanguages ?? [] as $language) {
            foreach (array_unique([$language, explode('-', $language, 2)[0]]) as $value) {
                $kind = $value === $language ? 'language' : 'language-base';
                $memberships[$kind . "\0" . $value] = new Membership(MembershipKind::from($kind), $value);
            }
        }
        ksort($memberships, SORT_STRING);
        return new PreparedPublication($projection, $record->relations ?? [], array_values($memberships));
    }

    /** @return list<string> */
    private function values(?Text $text): array
    {
        return null === $text ? [] : (null === $text->value ? array_values($text->variants) : [$text->value]);
    }
}
