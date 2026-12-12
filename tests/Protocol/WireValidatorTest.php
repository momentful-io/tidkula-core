<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Protocol;

use DateTimeImmutable;
use InvalidArgumentException;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Wire;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Tests\Support\DateFixtures;

final class WireValidatorTest extends TestCase
{
    public function testListedButUnloadableZonesAreInvalidDocuments(): void
    {
        foreach (['leapseconds', 'tzdata.zi', "UTC\0"] as $zone) {
            $p = $this->publication();
            $p->record->time = (object) ['kind' => 'start', 'start' => '2026-12-06T10:00:00Z', 'timezone' => $zone];
            try {
                (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR));
                self::fail('An unloadable zone was accepted.');
            } catch (InvalidDocument $error) {
                self::assertSame('invalid-timezone', $error->problem);
            }
        }
    }

    /** @return iterable<string, array{array<string, mixed>}> */
    public static function manifest(): iterable
    {
        $manifest = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/manifest.json'), true, 32, JSON_THROW_ON_ERROR);
        foreach ($manifest['cases'] as $case) {
            yield $case['file'] => [$case];
        }
    }

    /** @param array<string, mixed> $case */
    #[DataProvider('manifest')]
    public function testEveryManifestVerdict(array $case): void
    {
        if (!$case['valid']) {
            $this->expectException(InvalidDocument::class);
        }
        $value = (new WireValidator())->validate(
            (string) file_get_contents(DateFixtures::ROOT . '/' . $case['file']),
            $case['schema'],
            $case['requestUri'] ?? null,
            isset($case['responseAt']) ? new DateTimeImmutable($case['responseAt']) : null,
        );
        self::assertInstanceOf(stdClass::class, $value);
    }

    /** @return iterable<string, array{string}> */
    public static function duplicateOrUnsafeJson(): iterable
    {
        yield 'duplicate null' => ['{"k":null,"k":1}'];
        yield 'escaped duplicate null' => ['{"k":null,"\\u006b":1}'];
        yield 'nested duplicate' => ['{"x":{"a":1,"a":2}}'];
        yield 'unsafe integer' => ['{"x":9007199254740992}'];
        yield 'overflow integer' => ['{"x":99999999999999999999999999}'];
        yield 'nonfinite' => ['{"x":1e9999}'];
        yield 'lone surrogate' => ['{"x":"\\ud800"}'];
        yield 'invalid utf8' => ["{\"x\":\"\xff\"}"];
    }

    #[DataProvider('duplicateOrUnsafeJson')]
    public function testRejectsBadJsonBeforeSchema(string $json): void
    {
        $this->expectException(InvalidDocument::class);
        (new WireValidator())->validate($json);
    }

    public function testEqualMemberValuesAreRejectedBeforeSchemaValidation(): void
    {
        $p = $this->publication();
        $member = '"revision":' . $p->revision;
        foreach (['"revision"', '"\u0072evision"'] as $name) {
            $json = str_replace($member, $member . ',' . $name . ':' . $p->revision, json_encode($p, JSON_THROW_ON_ERROR));
            try {
                (new WireValidator())->validate($json);
                self::fail('Equal duplicate members were accepted.');
            } catch (InvalidDocument $error) {
                self::assertSame('invalid-json', $error->reason);
            }
        }
    }

    public function testInputBudgetMustAcceptTheTransferredPageCapacity(): void
    {
        $this->expectException(InvalidArgumentException::class);
        new WireValidator(maxInputBytes: 2097151);
    }

    /** @return iterable<string, array{string, int, bool}> */
    public static function transferredPageSizes(): iterable
    {
        foreach (['feedResponse', 'submissionRequest'] as $kind) {
            yield $kind . ' below' => [$kind, 2097151, true];
            yield $kind . ' boundary' => [$kind, 2097152, true];
            yield $kind . ' above' => [$kind, 2097153, false];
        }
    }

    #[DataProvider('transferredPageSizes')]
    public function testTransferredPageLimitCannotBeRaisedByTheGeneralInputBudget(string $kind, int $bytes, bool $valid): void
    {
        $p = $this->publication();
        $page = 'feedResponse' === $kind
            ? (object) ['license' => 'https://license.example/terms', 'next' => 'https://publisher.example/feed?afterChangeNumber=1',
                'items' => [(object) ['id' => $p->id, 'kind' => 'date-publication', 'modified' => 1, 'state' => 'updated', 'data' => $p]]]
            : (object) ['profile' => WireValidator::BASE . 'profiles/submission/0.0.1',
                'items' => [(object) ['state' => 'updated', 'data' => $p]]];
        $json = json_encode($page, JSON_THROW_ON_ERROR);
        $json .= str_repeat(' ', $bytes - strlen($json));
        self::assertSame($bytes, strlen($json));
        if (!$valid) {
            $this->expectException(InvalidDocument::class);
            $this->expectExceptionMessage('2 MiB transferred');
        }
        $validator = new WireValidator(maxInputBytes: 4194304);
        $decoded = $validator->validate($json, $kind);
        self::assertSame((new CanonicalJson())->encode($page), (new CanonicalJson())->encode($decoded));
    }

    public function testOptionalExtensionPreservesNullStringsObjectsAndNumbers(): void
    {
        $p = $this->publication();
        $p->extensions = (object) ['urn:test:opaque' => (object) ['null' => null, 'text' => 'null', 'object' => (object) [], 'number' => -0.0]];
        $jcs = new CanonicalJson();
        self::assertSame($jcs->encode($p), $jcs->encode((new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR))));
        $p->requiredExtensions = ['urn:test:opaque'];
        $this->expectException(InvalidDocument::class);
        (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR));
    }

    public function testDepthAtBothPublicationAndWrapperRoots(): void
    {
        $validator = new WireValidator();
        foreach ([false, true] as $tooDeep) {
            $p = $this->publication();
            $extension = 'leaf';
            for ($i = 0; $i < ($tooDeep ? 15 : 14); ++$i) {
                $extension = (object) ['nested' => $extension];
            }
            $p->extensions = (object) ['urn:test:depth' => $extension];
            foreach (['publication', 'feedResponse', 'searchResponse', 'submissionRequest'] as $kind) {
                $value = match ($kind) {
                    'feedResponse' => (object) ['license' => 'https://license.example/terms', 'next' => 'https://publisher.example/feed?afterChangeNumber=1',
                        'items' => [(object) ['id' => $p->id, 'kind' => 'date-publication', 'modified' => 1, 'state' => 'updated', 'data' => $p]]],
                    'searchResponse' => (object) ['@context' => WireValidator::BASE . 'context/0.0.1', 'type' => 'SearchPage', 'id' => 'https://index.example/search',
                        'asOf' => '2026-12-06T12:00:00Z', 'timezone' => 'UTC', 'items' => [$p]],
                    'submissionRequest' => (object) ['profile' => WireValidator::BASE . 'profiles/submission/0.0.1', 'items' => [(object) ['state' => 'updated', 'data' => $p]]],
                    default => $p,
                };
                try {
                    $validator->validate(json_encode($value, JSON_THROW_ON_ERROR), $kind);
                    self::assertFalse($tooDeep, $kind);
                } catch (InvalidDocument $error) {
                    self::assertTrue($tooDeep, $kind . ': ' . $error->getMessage());
                    self::assertSame('depth-limit', $error->reason);
                }
            }
        }
    }

    public function testPublicationCanonicalByteLimitIsInclusive(): void
    {
        $p = $this->publication();
        $p->extensions = (object) ['urn:test:padding' => ''];
        $p->extensions->{'urn:test:padding'} = str_repeat('x', 65536 - strlen((new CanonicalJson())->encode($p)));
        self::assertSame(65536, strlen((new CanonicalJson())->encode($p)));
        self::assertInstanceOf(stdClass::class, (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR)));
        $p->extensions->{'urn:test:padding'} .= 'x';
        $this->expectException(InvalidDocument::class);
        (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR));
    }

    public function testFullPageByteCapacityAndItemLimit(): void
    {
        $jcs = new CanonicalJson();
        $items = [];
        for ($i = 1; $i <= 16; ++$i) {
            $p = $this->publication();
            $p->id .= '-' . $i;
            $p->extensions = (object) ['urn:test:padding' => ''];
            $p->extensions->{'urn:test:padding'} = str_repeat('x', 65536 - strlen($jcs->encode($p)));
            $items[] = (object) ['id' => $p->id, 'kind' => 'date-publication', 'modified' => $i, 'state' => 'updated', 'data' => $p];
        }
        $page = (object) ['license' => 'https://license.example/terms', 'next' => 'https://publisher.example/feed?afterChangeNumber=16', 'items' => $items];
        $overhead = strlen($jcs->encode($page)) - 1048576;
        $last = $page->items[15]->data->extensions;
        $last->{'urn:test:padding'} = substr($last->{'urn:test:padding'}, $overhead);
        self::assertSame(1048576, strlen($jcs->encode($page)));
        self::assertInstanceOf(stdClass::class, (new WireValidator())->validate($jcs->encode($page), 'feedResponse'));
        $indented = json_encode($page, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR);
        $position = strpos($indented, str_repeat('x', 10000));
        self::assertIsInt($position);
        $escaped = substr_replace($indented, str_repeat('\u0078', 10000), $position, 10000);
        self::assertGreaterThan(1048576, strlen($escaped));
        self::assertLessThan(2097152, strlen($escaped));
        self::assertSame($jcs->encode($page), $jcs->encode((new WireValidator())->validate($escaped, 'feedResponse')));
        $last->{'urn:test:padding'} .= 'x';
        try {
            (new WireValidator())->validate($jcs->encode($page), 'feedResponse');
            self::fail('A page above 1 MiB was accepted.');
        } catch (InvalidDocument $error) {
            self::assertSame('size-limit', $error->reason);
        }
        $page->items = [];
        for ($i = 1; $i <= 100; ++$i) {
            $page->items[] = (object) ['id' => 'https://publisher.example/item/' . $i, 'kind' => 'date-publication', 'modified' => $i, 'state' => 'deleted'];
        }
        $page->next = 'https://publisher.example/feed?afterChangeNumber=100';
        self::assertInstanceOf(stdClass::class, (new WireValidator())->validate($jcs->encode($page), 'feedResponse'));
        $page->items[] = (object) ['id' => 'https://publisher.example/item/101', 'kind' => 'date-publication', 'modified' => 101, 'state' => 'deleted'];
        $this->expectException(InvalidDocument::class);
        (new WireValidator())->validate($jcs->encode($page), 'feedResponse');
    }

    public function testUnsafeIntegerCannotHideInExponentOrFractionSpelling(): void
    {
        $p = $this->publication();
        $p->extensions = (object) ['urn:test:integer' => 9007199254740992.0];
        $this->expectException(InvalidDocument::class);
        (new WireValidator())->validate(json_encode($p, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION));
    }

    public function testUtcStorageOrderCoversTheEntireWireYearRange(): void
    {
        $low = WireValidator::storageTime(Wire::timestamp('0001-01-01T00:00:00+23:00'));
        $now = WireValidator::storageTime(Wire::timestamp('2026-12-06T12:00:00Z'));
        $high = WireValidator::storageTime(Wire::timestamp('9999-12-31T23:59:59-23:00'));
        self::assertSame('+000000-12-31T01:00:00Z', $low);
        self::assertSame('+010000-01-01T22:59:59Z', $high);
        self::assertLessThan(0, strcmp($low, $now));
        self::assertGreaterThan(0, strcmp($high, $now));
        self::assertGreaterThan(new DateTimeImmutable($now), new DateTimeImmutable($high));
    }

    /** @return iterable<array{string,string}> */
    public static function publicUrlFields(): iterable
    {
        foreach (['url', 'representation', 'media', 'virtual', 'subject', 'sourceType', 'relation', 'descriptor', 'feed'] as $field) {
            foreach (['https://marker@example.com/path', 'https://marker:secret@example.com/path'] as $url) {
                yield [$field, $url];
            }
        }
    }

    #[DataProvider('publicUrlFields')]
    public function testEveryDefinedPublicUrlRejectsCredentialsWithoutLeakingThem(string $field, string $url): void
    {
        $value = $this->publication();
        $kind = 'publication';
        if ('virtual' === $field) {
            $value = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/valid/online-location.json'), false, 32, JSON_THROW_ON_ERROR);
        }
        if (in_array($field, ['descriptor', 'feed'], true)) {
            $value = json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/ccc-events/publisher-service.json'), false, 32, JSON_THROW_ON_ERROR);
            $kind = 'descriptorResponse';
            if ('descriptor' === $field) {
                $value->url = $url;
            } else {
                $value->feeds[0]->url = $url;
            }
        } else {
            match ($field) {
                'url' => $value->record->url = $url,
                'representation' => $value->record->representations[0]->href = $url,
                'media' => $value->record->media = [(object) ['role' => 'icon', 'url' => $url, 'mediaType' => 'image/png']],
                'virtual' => $value->record->virtualLocation = (object) ['type' => 'VirtualLocation', 'url' => $url],
                'subject' => $value->record->subject = $url,
                'sourceType' => $value->record->sourceType = $url,
                'relation' => $value->record->relations = [(object) ['predicate' => 'https://schema.org/isPartOf', 'target' => $url]],
                default => self::fail('Unknown URL test field.'),
            };
        }
        try {
            (new WireValidator())->validate(json_encode($value, JSON_THROW_ON_ERROR), $kind);
            self::fail('Credential-bearing public URL accepted.');
        } catch (InvalidDocument $error) {
            self::assertSame('invalid-uri', $error->reason);
            self::assertStringNotContainsString('marker', $error->getMessage() . $error->location);
            self::assertStringNotContainsString('secret', $error->getMessage() . $error->location);
        }
    }

    public function testPublicUrlsKeepLegalPathAtSignsFragmentsAndOpaqueText(): void
    {
        $value = $this->publication();
        $value->record->url = 'https://example.com/@handle#chapter';
        $value->record->representations[0]->href = 'https://example.com/path@label#details';
        $value->record->summary = 'https://marker:secret@example.com is arbitrary text';
        $value->extensions = (object) ['urn:test:opaque' => (object) ['url' => 'https://marker:secret@example.com']];
        $parsed = (new WireValidator())->validate(json_encode($value, JSON_THROW_ON_ERROR));
        self::assertSame($value->record->url, $parsed->record->url);
        self::assertSame($value->record->representations[0]->href, $parsed->record->representations[0]->href);
        self::assertSame($value->extensions->{'urn:test:opaque'}->url, $parsed->extensions->{'urn:test:opaque'}->url);
    }

    private function publication(): stdClass
    {
        return json_decode((string) file_get_contents(DateFixtures::ROOT . '/examples/valid/session.json'), false, 32, JSON_THROW_ON_ERROR);
    }
}
