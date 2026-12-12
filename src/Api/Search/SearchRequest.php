<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Search;

use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeZone;
use Opis\JsonSchema\Formats\UriFormats;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Wire;

/** Parse actual query bytes: HttpFoundation's normalized query can discard duplicates. */
/** @api */
final readonly class SearchRequest
{
    public const MAX_URL_CHARACTERS = 8000;
    public const MAX_CURSOR_BYTES = 2048;
    private const NAMES = ['q', 'id', 'publisher', 'relationPredicate', 'relationTarget', 'from', 'until',
        'dateFrom', 'dateUntil', 'timezone', 'structure', 'type', 'contentLanguage',
        'includeUnknownLanguage', 'includeUndated', 'limit', 'cursor'];

    /** @param array<string, string> $parameters */
    private function __construct(public readonly array $parameters) {}

    public static function parse(string $raw): self
    {
        if (strlen($raw) > self::MAX_URL_CHARACTERS) {
            throw new InvalidQuery('The composed search URL exceeds the DATE URL bound.');
        }
        if (!mb_check_encoding($raw, 'UTF-8')) {
            throw new InvalidQuery();
        }
        $values = [];
        $seen = [];
        foreach ('' === $raw ? [] : explode('&', $raw) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            if (preg_match('/%(?![0-9a-f]{2})/i', $pair)) {
                throw new InvalidQuery();
            }
            $key = urldecode($key);
            $value = urldecode($value);
            if (isset($seen[$key]) || !mb_check_encoding($value, 'UTF-8') || str_contains($value, "\0")) {
                throw new InvalidQuery('Search parameters must be single UTF-8 values.');
            }
            $seen[$key] = true;
            if (!in_array($key, self::NAMES, true)) {
                throw new InvalidQuery('Unknown search parameter.');
            }
            $values[$key] = $value;
        }
        $values += ['timezone' => 'UTC', 'limit' => '20', 'includeUnknownLanguage' => 'false',
            'includeUndated' => 'false'];
        self::validate($values);
        ksort($values, SORT_STRING);

        return new self($values);
    }

    /** @param array<string, string> $values */
    private static function validate(array $values): void
    {
        foreach (['id', 'publisher', 'relationPredicate', 'relationTarget', 'type'] as $name) {
            if (isset($values[$name])) {
                self::uri($values[$name]);
            }
        }
        try {
            foreach (['id', 'publisher'] as $name) {
                if (isset($values[$name])) {
                    Wire::origin($values[$name]);
                }
            }
            foreach (['from', 'until'] as $name) {
                if (isset($values[$name])) {
                    Wire::timestamp($values[$name]);
                }
            }
        } catch (InvalidDocument) {
            throw new InvalidQuery('Invalid identity URI or timestamp.');
        }
        foreach (['dateFrom', 'dateUntil'] as $name) {
            if (isset($values[$name])) {
                self::date($values[$name]);
            }
        }
        foreach ([['from', 'until'], ['dateFrom', 'dateUntil'], ['relationPredicate', 'relationTarget']] as $pair) {
            if (isset($values[$pair[0]]) !== isset($values[$pair[1]])) {
                throw new InvalidQuery('Both members of a time or relation pair are required.');
            }
        }
        if ((isset($values['from']) && isset($values['dateFrom']))
            || (isset($values['from'])
                && Wire::timestamp($values['from']) >= Wire::timestamp($values['until']))
            || (isset($values['dateFrom']) && $values['dateFrom'] >= $values['dateUntil'])) {
            throw new InvalidQuery('Use one nonempty time window with an exclusive upper boundary.');
        }
        if (!in_array($values['timezone'], DateTimeZone::listIdentifiers(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidQuery('Use an IANA timezone.');
        }
        try {
            new DateTimeZone($values['timezone']);
        } catch (DateInvalidTimeZoneException) {
            throw new InvalidQuery('Use an IANA timezone.');
        }
        if (isset($values['structure']) && !in_array($values['structure'], ['collection', 'entry'], true)) {
            throw new InvalidQuery('Invalid structure.');
        }
        if (isset($values['contentLanguage']) && (strlen($values['contentLanguage']) > 128
            || !preg_match('/\A[a-z0-9]+(?:-[a-z0-9]+)*\z/D', $values['contentLanguage']))) {
            throw new InvalidQuery('Invalid content language.');
        }
        foreach (['includeUnknownLanguage', 'includeUndated'] as $name) {
            if (!in_array($values[$name], ['true', 'false'], true)) {
                throw new InvalidQuery('Boolean parameters use true or false.');
            }
        }
        if (!ctype_digit($values['limit']) || (int) $values['limit'] < 1 || (int) $values['limit'] > 100
            || strlen($values['limit']) > 3 || mb_strlen($values['q'] ?? '', 'UTF-8') > 512
            || (isset($values['cursor']) && ('' === $values['cursor']
                || strlen($values['cursor']) > self::MAX_CURSOR_BYTES))) {
            throw new InvalidQuery('Search length, page size or cursor is outside its bounds.');
        }
    }

    private static function uri(string $value): void
    {
        if (strlen($value) > 2048 || !UriFormats::uri($value)) {
            throw new InvalidQuery('Use a nonempty absolute URI.');
        }
    }

    private static function date(string $value): void
    {
        $date = DateTimeImmutable::createFromFormat('!Y-m-d', $value, new DateTimeZone('UTC'));
        if (!preg_match('/\A(?!0000)[0-9]{4}-[0-9]{2}-[0-9]{2}\z/D', $value)
            || false === $date || $date->format('Y-m-d') !== $value) {
            throw new InvalidQuery('Use a valid DATE civil date.');
        }
    }

    /** @return array<string, string> */
    public function filters(): array
    {
        return array_diff_key($this->parameters, ['cursor' => true]);
    }

    public function url(string $endpoint, ?string $cursor = null): string
    {
        if (null !== $cursor && strlen($cursor) > self::MAX_CURSOR_BYTES) {
            throw new InvalidQuery('The search cursor exceeds its DATE byte bound.');
        }
        $url = $endpoint . '?' . http_build_query(
            $this->filters() + (null === $cursor ? [] : ['cursor' => $cursor]),
            '',
            '&',
            PHP_QUERY_RFC3986,
        );
        if (strlen($url) > self::MAX_URL_CHARACTERS) {
            throw new InvalidQuery('The composed search URL exceeds the DATE URL bound.');
        }

        return $url;
    }
}
