<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Search;

use DateInvalidTimeZoneException;
use DateTimeZone;
use PHPUnit\Framework\Attributes\DataProvider;
use PHPUnit\Framework\TestCase;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Search\SearchRequest as Query;

final class SearchRequestTest extends TestCase
{
    public function testEveryLoadableListedZoneStillWorks(): void
    {
        foreach (DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC) as $zone) {
            try {
                new DateTimeZone($zone);
            } catch (DateInvalidTimeZoneException) {
                continue;
            }
            self::assertSame($zone, Query::parse('timezone=' . rawurlencode($zone))->parameters['timezone']);
        }
    }

    /** @return iterable<string, array{string}> */
    public static function invalid(): iterable
    {
        foreach (['id', 'publisher', 'relationPredicate', 'relationTarget'] as $name) {
            foreach (['', 'not-a-uri', 'https://host.example/a b', 'https://host.example/%gg'] as $value) {
                yield $name . '=' . $value => [$name . '=' . rawurlencode($value)];
            }
            yield $name . ' repeated' => [$name . '=https%3A%2F%2Fhost.example%2Fid&' . $name . '=urn:second'];
            yield $name . ' array' => [$name . '%5B%5D=https%3A%2F%2Fhost.example%2Fid'];
            yield $name . ' escaped duplicate' => [$name . '=urn:first&' . rawurlencode($name[0])
                . substr($name, 1) . '=urn:second'];
        }
        foreach (['id=https%3A%2F%2FHost.example%2Fid', 'publisher=http%3A%2F%2Fhost.example%2Fid',
            'id=https%3A%2F%2Fhost.example%3A443%2Fid', 'id=https%3A%2F%2Fhost.example%2Fid%23fragment',
            'relationPredicate=urn:one', 'relationTarget=urn:one', 'from=2026-12-01T00:00:00Z',
            'until=2026-12-02T00:00:00Z', 'dateFrom=2026-12-01', 'dateUntil=2026-12-01',
            'from=2026-12-01T00:00:00Z&dateUntil=2026-12-02',
            'dateFrom=2026-02-30&dateUntil=2026-03-03',
            'from=2026-12-01T00:00:00Z&until=2026-12-01T00:00:00Z',
            'from=2026-12-02T00:00:00Z&until=2026-12-01T00:00:00Z',
            'from=2026-12-01T00:00:00Z&until=2026-12-02T00:00:00Z&dateFrom=2026-12-01&dateUntil=2026-12-02',
            'dateFrom=2026-12-02&dateUntil=2026-12-01', 'dateFrom=2026-12-01&dateUntil=2026-12-01',
            'timezone=%2B01%3A00', 'timezone=Not/AZone',
            'timezone=leapseconds', 'timezone=tzdata.zi', 'timezone=UTC%00',
            'structure=event', 'structure=content-item', 'includeUndated=1', 'includeUnknownLanguage=yes', 'limit=0', 'limit=101',
            'limit=1.5', 'q%5B%5D=text', 'q=one&q=two', 'q=%00', 'q=%FF', 'q=%gg', 'cursor=',
            'lang=de', 'theme=dark', 'contentLanguage=de_AT', 'location=Hamburg', 'eventAttendanceMode=online'] as $raw) {
            yield $raw => [$raw];
        }
        yield 'oversized q' => ['q=' . rawurlencode(str_repeat('雪', 513))];
        yield 'oversized URI' => ['id=' . rawurlencode('https://host.example/' . str_repeat('a', 2049))];
    }

    #[DataProvider('invalid')]
    public function testMalformedRepeatedArrayAndUnsupportedParametersAreRejected(string $raw): void
    {
        try {
            Query::parse($raw);
            self::fail('An invalid search request was accepted.');
        } catch (InvalidQuery $error) {
            self::assertSame(400, $error->status);
        }
    }

    public function testValuesAreDecodedOnceAndCaseAndPercentEscapesArePreserved(): void
    {
        $id = 'https://host.example/Case%2FPath?key=One+Two';
        $query = Query::parse('id=' . rawurlencode($id));
        self::assertSame($id, $query->parameters['id']);
        self::assertSame($query->parameters, Query::parse((string) parse_url(
            $query->url('https://index.example/date/search'),
            PHP_URL_QUERY,
        ))->parameters);
        self::assertSame(512, mb_strlen(Query::parse('q=' . rawurlencode(str_repeat('雪', 512)))->parameters['q']));
    }

    public function testTheRawGuardRejectsOversizedCombinationsOfIndividuallyValidFilters(): void
    {
        $uri = 'https://host.example/' . str_repeat('!', 2048 - strlen('https://host.example/'));
        $raw = http_build_query(['q' => str_repeat('𝄞', 512), 'id' => $uri, 'publisher' => $uri,
            'relationPredicate' => $uri, 'relationTarget' => $uri, 'type' => $uri], '', '&', PHP_QUERY_RFC3986);
        self::assertGreaterThan(32768, strlen($raw));
        $this->expectException(InvalidQuery::class);
        Query::parse($raw);
    }

}
