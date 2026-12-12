<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Protocol;

use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\TextRules;
use Tidkula\Core\Tests\Support\DateFixtures;
use Tidkula\Core\Tests\Support\SyncHarness;

final class PublicationMetadataTest extends TestCase
{
    private SyncHarness $h;

    protected function setUp(): void
    {
        $this->h = new SyncHarness();
    }

    protected function tearDown(): void
    {
        $this->h->close();
    }

    /** @return iterable<array{string}> */
    public static function textForms(): iterable
    {
        yield ['text-string'];
        yield ['text-mixed'];
        yield ['offline-location'];
        yield ['online-location'];
        yield ['hybrid-location'];
    }

    #[DataProvider('textForms')]
    public function testTextFormsRoundTripAndContributeAllSuppliedSearchText(string $fixture): void
    {
        $p = $this->fixture($fixture);
        $id = $this->ingest($p);
        $row = $this->row($p->id);
        $jcs = (new CanonicalJson())->encode($p);
        self::assertSame($jcs, $row['publication_json']);
        self::assertSame(hash('sha256', $jcs), $row['origin_hash']);
        foreach ([$p->record->name, $p->record->summary,
            $p->record->location->name ?? new stdClass(),
            $p->record->virtualLocation->name ?? new stdClass()] as $text) {
            foreach (TextRules::languages($text) as $value) {
                self::assertStringContainsString(mb_convert_case($value, MB_CASE_FOLD, 'UTF-8'), $row['search_text']);
            }
        }
        $stored = json_decode($row['publication_json'], false, 32, JSON_THROW_ON_ERROR);
        self::assertSame(is_string($p->record->name), is_string($stored->record->name));
        self::assertSame($this->h->validator->validate($row['publication_json'])->id, $p->id);
        self::assertSame([SyncHarness::DESCRIPTOR, SyncHarness::FEED,
            SyncHarness::FEED . '?afterChangeNumber=1'], $this->h->requests);
        self::assertSame('ok', $this->h->source($id)['status']);
    }

    public function testStringLanguageStaysUndDespiteDefaultLanguageAndMixedFields(): void
    {
        $p = $this->fixture('text-string');
        self::assertSame('de', $p->record->defaultLanguage);
        self::assertSame(['und' => $p->record->name], TextRules::languages($p->record->name));
        self::assertSame(['und' => $p->record->summary], TextRules::languages($p->record->summary));
        self::assertSame(['und' => $p->record->location->name], TextRules::languages($p->record->location->name));
        self::assertSame(['und' => $p->record->media[0]->alt], TextRules::languages($p->record->media[0]->alt));
        $mixed = $this->fixture('text-mixed');
        self::assertSame(
            ['en' => 'Explicit English', 'und' => 'Explicit unknown language'],
            TextRules::languages($mixed->record->name),
        );
        self::assertSame(['de' => 'Gemeindehaus'], TextRules::languages($mixed->record->location->name));
    }

    public function testEquivalentDerivedTextDoesNotMakeDifferentOriginalFormsTheSameRevision(): void
    {
        $p = $this->fixture('text-string');
        unset($p->record->defaultLanguage);
        $id = $this->ingest($p);
        $before = $this->h->snapshot(false);
        self::assertInstanceOf(stdClass::class, $p->record);
        $different = clone $p;
        $different->record = clone $p->record;
        $different->record->name = (object) ['und' => $p->record->name];
        self::assertSame(TextRules::languages($p->record->name), TextRules::languages($different->record->name));
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($different, 2)]);
        $this->h->clock->modify('+1 day');
        self::assertSame('revision-conflict', $this->h->sync()->run($id)->error);
        self::assertSame($before, $this->h->snapshot(false));
        $different->revision = 2;
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', [$this->h->updated($different, 2)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=2', []);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
        self::assertSame((new CanonicalJson())->encode($different), $this->row($p->id)['publication_json']);
        self::assertSame(2, $this->h->change());
    }

    /** @return iterable<string, array{string, string}> */
    public static function duplicateTextFields(): iterable
    {
        foreach (['name', 'summary', 'location', 'alt'] as $field) {
            yield $field . ' language' => [$field, '{"en":"first","en":"second"}'];
            yield $field . ' und' => [$field, '{"und":"first","und":"second"}'];
            yield $field . ' escaped null' => [$field, '{"und":null,"\\u0075nd":"second"}'];
        }
    }

    #[DataProvider('duplicateTextFields')]
    public function testDuplicateLanguageKeysAreRejectedFromActualInputBeforeDecoding(string $field, string $map): void
    {
        $p = $this->fixture('text-string');
        match ($field) {
            'name', 'summary' => $p->record->{$field} = 'RAW_DUPLICATE',
            'location' => $p->record->location->name = 'RAW_DUPLICATE',
            'alt' => $p->record->media[0]->alt = 'RAW_DUPLICATE',
            default => throw new InvalidArgumentException('Unknown test text field.'),
        };
        $raw = str_replace('"RAW_DUPLICATE"', $map, json_encode($p, JSON_THROW_ON_ERROR));
        try {
            $this->h->validator->validate($raw);
            self::fail('A parser discarded a duplicate language key.');
        } catch (InvalidDocument $error) {
            self::assertSame('invalid-json', $error->reason);
        }
    }

    /** @return iterable<array{string, int}> */
    public static function stringLimits(): iterable
    {
        yield ['name', 256];
        yield ['summary', 2000];
        yield ['location', 256];
        yield ['alt', 256];
    }

    #[DataProvider('stringLimits')]
    public function testStringAndLanguageMapValuesKeepTheSameInclusiveLimits(string $field, int $limit): void
    {
        foreach ([false, true] as $map) {
            foreach ([0, 1] as $extra) {
                $p = $this->fixture('text-string');
                $text = str_repeat('雪', $limit + $extra);
                $value = $map ? (object) ['de' => $text] : $text;
                match ($field) {
                    'name', 'summary' => $p->record->{$field} = $value,
                    'location' => $p->record->location->name = $value,
                    'alt' => $p->record->media[0]->alt = $value,
                    default => throw new InvalidArgumentException('Unknown test text field.'),
                };
                try {
                    $this->h->validator->validate(json_encode($p, JSON_THROW_ON_ERROR));
                    self::assertSame(0, $extra);
                } catch (InvalidDocument $error) {
                    self::assertSame(1, $extra);
                    self::assertSame('invalid-structure', $error->reason);
                }
            }
        }
    }

    public function testFlatLocationProjectionSupportsInternationalAddressesAndZeroCoordinates(): void
    {
        $p = $this->fixture('hybrid-location');
        $id = $this->ingest($p);
        self::assertSame(['JP', '東京都', '100-0005', '千代田区', 35.68, 139.76], $this->location($p->id));
        $p->revision = 2;
        $p->record->location = (object) ['address' => (object) ['addressRegion' => 'Québec',
            'postalCode' => '00123', 'addressLocality' => 'Montréal'],
            'geo' => (object) ['latitude' => 0, 'longitude' => -123.1207]];
        $this->update($id, $p, 2);
        self::assertSame([null, 'Québec', '00123', 'Montréal', 0.0, -123.1207], $this->location($p->id));
        self::assertSame('text', $this->h->database->connection()->fetchOne(
            'SELECT typeof(location_postal_code) FROM tidkula_publication WHERE publication_uri = ?',
            [$p->id],
        ));
        $p->revision = 3;
        $p->record->eventAttendanceMode = 'https://schema.org/OnlineEventAttendanceMode';
        unset($p->record->location);
        $this->update($id, $p, 3);
        self::assertSame(array_fill(0, 6, null), $this->location($p->id));
        self::assertSame((new CanonicalJson())->encode($p), $this->row($p->id)['publication_json']);
    }

    public function testDuplicateLanguageKeyRejectsTheEntireFeedResponseWithoutCommittingEarlierItems(): void
    {
        $p = $this->fixture('text-string');
        $other = $this->fixture('online-location');
        $other->record->name = 'RAW_DUPLICATE';
        $page = ['license' => 'https://license.example/terms',
            'next' => SyncHarness::FEED . '?afterChangeNumber=2',
            'items' => [$this->h->updated($p, 1), $this->h->updated($other, 2)]];
        $body = str_replace(
            '"RAW_DUPLICATE"',
            '{"und":null,"\\u0075nd":"duplicate"}',
            json_encode($page, JSON_THROW_ON_ERROR),
        );
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        $this->h->set(SyncHarness::FEED, $body);
        self::assertSame('invalid-json', $this->h->sync()->run($id)->error);
        self::assertSame([], $this->h->snapshot()['publication']);
        self::assertSame([], $this->h->snapshot()['source_item']);
        self::assertSame(0, $this->h->change());
        self::assertSame(SyncHarness::FEED, $this->h->source($id)['pending_next_uri']);
    }

    /** @return iterable<array{string}> */
    public static function sparseLocations(): iterable
    {
        yield ['address-only'];
        yield ['coordinates-only'];
        yield ['online-location'];
    }

    #[DataProvider('sparseLocations')]
    public function testUnknownPhysicalValuesStayNullRatherThanBeingInferred(string $fixture): void
    {
        $p = $this->fixture($fixture);
        $this->ingest($p);
        $source = $p->record->location ?? new stdClass();
        self::assertSame([$source->address->addressCountry ?? null, $source->address->addressRegion ?? null,
            $source->address->postalCode ?? null, $source->address->addressLocality ?? null,
            isset($source->geo) ? (float) $source->geo->latitude : null,
            isset($source->geo) ? (float) $source->geo->longitude : null], $this->location($p->id));
    }

    public function testExpiryKeepsPrivateProjectionAndWithdrawalClearsItWithoutStaleResurrection(): void
    {
        $p = $this->fixture('hybrid-location');
        $p->expires = '2026-12-07T12:00:00Z';
        $id = $this->ingest($p);
        $location = $this->location($p->id);
        $this->h->clock->modify('+1 day');
        $this->h->database->immediate(fn() => $this->h->store->reconcile(
            $this->h->sources->publicationIds($id),
            $this->h->clock->now(),
        ));
        self::assertSame('expired', $this->row($p->id)['hidden_reason']);
        self::assertSame('deleted', $this->row($p->id)['export_state']);
        self::assertSame($location, $this->location($p->id), 'Private retention keeps its derived fields until cleanup.');
        $withdrawn = clone $p;
        $withdrawn->revision = 2;
        $withdrawn->status = 'withdrawn';
        unset($withdrawn->record, $withdrawn->expires);
        $this->update($id, $withdrawn, 2);
        self::assertSame(array_fill(0, 6, null), $this->location($p->id));
        self::assertNull($this->row($p->id)['search_text']);
        self::assertSame((new CanonicalJson())->encode($withdrawn), $this->row($p->id)['publication_json']);
        $this->update($id, $p, 3);
        self::assertSame('withdrawn', $this->row($p->id)['origin_status']);
        self::assertSame(array_fill(0, 6, null), $this->location($p->id));
    }

    private function fixture(string $name): stdClass
    {
        return $this->h->validator->validate((string) file_get_contents(DateFixtures::ROOT . '/examples/valid/' . $name . '.json'));
    }

    private function ingest(stdClass $p): int
    {
        $this->h->page(SyncHarness::FEED, [$this->h->updated($p, 1)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=1', []);
        $id = $this->h->sources->load(SyncHarness::DESCRIPTOR, SyncHarness::PUBLISHER);
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);

        return $id;
    }

    private function update(int $id, stdClass $p, int $number): void
    {
        $request = $this->h->source($id)['active_next_uri'];
        $this->h->page($request, [$this->h->updated($p, $number)]);
        $this->h->page(SyncHarness::FEED . '?afterChangeNumber=' . $number, []);
        $this->h->clock->modify('+1 day');
        self::assertSame('ok', $this->h->sync()->run($id)->outcome->value);
    }

    /** @return array<string, mixed> */
    private function row(string $uri): array
    {
        return $this->h->database->connection()->fetchAssociative(
            'SELECT * FROM tidkula_publication WHERE publication_uri = ?',
            [$uri],
        ) ?: [];
    }

    /** @return list<mixed> */
    private function location(string $uri): array
    {
        // Public-query preparation uses these scalars, without parsing publication_json.
        return $this->h->database->connection()->fetchNumeric(
            'SELECT location_country_code, location_region, location_postal_code, location_locality,'
            . ' location_latitude, location_longitude FROM tidkula_publication WHERE publication_uri = ?',
            [$uri],
        ) ?: [];
    }
}
