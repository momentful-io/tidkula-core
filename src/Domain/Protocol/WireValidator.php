<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use DateInvalidTimeZoneException;
use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use JsonException;
use Opis\JsonSchema\Errors\ValidationError;
use Opis\JsonSchema\Resolvers\SchemaResolver;
use Opis\JsonSchema\SchemaLoader;
use Opis\JsonSchema\Validator;
use RuntimeException;
use Seld\JsonLint\JsonParser;
use stdClass;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Wire;

/** @internal Fixed local schema, followed by one semantic pass. No URI here is fetched. */
final class WireValidator
{
    public const BASE = Wire::BASE;
    private const TRANSFERRED_PAGE_BYTES = 2097152;
    private const SCHEMA = self::BASE . 'schemas/0.0.1/date.schema.json';
    private const DEPTH = ['publication' => 16, 'descriptorResponse' => 16, 'feedResponse' => 19,
        'searchResponse' => 18, 'submissionRequest' => 19, 'submissionResponse' => 16];
    private readonly Validator $schema;
    /** @var array<string|int, true> */
    private readonly array $diagnosticKeys;

    public function __construct(
        private readonly CanonicalJson $canonical = new CanonicalJson(),
        private readonly int $maxInputBytes = 2097152,
    ) {
        if ($maxInputBytes < self::TRANSFERRED_PAGE_BYTES) {
            throw new InvalidArgumentException('The input guard must accept the full 2 MiB DATE transferred capacity.');
        }
        $schemaFile = __DIR__ . '/../../../resources/date-protocol/schemas/date.schema.json';
        $json = file_get_contents($schemaFile);
        if (false === $json) {
            throw new RuntimeException('The bundled DATE schema is missing.');
        }
        $this->diagnosticKeys = $this->propertyNames(json_decode($json, true, flags: JSON_THROW_ON_ERROR));
        $resolver = new SchemaResolver();
        $resolver->registerFile(self::SCHEMA, $schemaFile);
        $this->schema = new Validator(new SchemaLoader(resolver: $resolver));
    }

    /** @return array<string|int, true> */
    private function propertyNames(mixed $node): array
    {
        $names = [];
        if (is_array($node)) {
            foreach ($node as $key => $child) {
                if ('properties' === $key && is_array($child)) {
                    $names += array_fill_keys(array_keys($child), true);
                }
                $names += $this->propertyNames($child);
            }
        }

        return $names;
    }

    /** The optional response cutoff checks public output; feed ingestion permits expired originals. */
    public function validate(
        string $json,
        string $kind = 'publication',
        ?string $requestUri = null,
        ?DateTimeImmutable $responseAt = null,
    ): stdClass {
        if (!isset(self::DEPTH[$kind])) {
            throw new InvalidArgumentException('Unknown DATE document kind.');
        }
        if (in_array($kind, ['feedResponse', 'submissionRequest'], true) && strlen($json) > self::TRANSFERRED_PAGE_BYTES) {
            $this->reject('size-limit', 'DATE page exceeds 2 MiB transferred bytes.');
        }
        $this->guard($json, self::DEPTH[$kind]);
        // JsonLint detects keys with isset(), which misses an earlier null.
        // Replace only unquoted null tokens in its disposable syntax-check copy;
        // decode and canonicalize the untouched input below.
        $lintInput = preg_replace_callback(
            '/"[^"\\\\]*+(?:\\\\.[^"\\\\]*+)*+"|\bnull\b/s',
            static fn(array $match): string => 'null' === $match[0] ? 'true' : $match[0],
            $json,
        );
        if (null === $lintInput || null !== (new JsonParser())->lint($lintInput, JsonParser::DETECT_KEY_CONFLICTS)) {
            $this->reject('invalid-json', 'Invalid JSON syntax or duplicate object keys.');
        }
        try {
            $value = json_decode($json, false, 32, JSON_THROW_ON_ERROR);
        } catch (JsonException) {
            $this->reject('invalid-json', 'Invalid UTF-8 or JSON value.');
        }
        if (!$value instanceof stdClass) {
            $this->reject('invalid-structure', 'Document does not match the bundled DATE schema.');
        }
        $validation = $this->schema->validate($value, self::SCHEMA . '#/$defs/' . $kind);
        if (!$validation->isValid()) {
            throw new InvalidDocument(
                'invalid-structure',
                'Document does not match the bundled DATE schema.',
                $this->schemaLocation($validation->error()),
            );
        }
        $this->numbers($value);
        $this->urls($value);
        $encoded = $this->canonical->encode($value);
        if (in_array($kind, ['feedResponse', 'submissionRequest'], true) && strlen($encoded) > 1048576) {
            $this->reject('size-limit', 'DATE page exceeds 1 MiB canonical bytes.');
        }
        $publications = match ($kind) {
            'publication' => [$value],
            'feedResponse' => array_map(
                static fn(stdClass $item): stdClass => $item->data,
                array_filter($value->items, static fn(stdClass $item): bool => 'updated' === $item->state),
            ),
            'submissionRequest' => array_map(
                static fn(stdClass $item): stdClass => $item->data,
                array_filter($value->items, static fn(stdClass $item): bool => 'updated' === $item->state),
            ),
            'searchResponse' => $value->items,
            default => [],
        };
        if ('searchResponse' === $kind) {
            $responseAt = Wire::timestamp($value->asOf);
            self::zone($value->timezone);
        }
        $seen = [];
        foreach ($publications as $position => $publication) {
            try {
                $this->publication($publication);
                if (isset($seen[$publication->id])) {
                    $this->reject('duplicate-id', 'One document contains the same publication more than once.');
                }
                $seen[$publication->id] = true;
                if ('searchResponse' === $kind && 'active' !== $publication->status) {
                    $this->reject('invalid-search', 'Search contains a withdrawn original.');
                }
                if (null !== $responseAt && 'active' === $publication->status && isset($publication->expires)
                    && Wire::timestamp($publication->expires) <= $responseAt) {
                    $this->reject('expired-output', 'Public response contains expired active data.');
                }
            } catch (InvalidDocument $error) {
                $location = 'publication' === $kind ? 'pointer /'
                    : 'item ' . ($position + 1) . '; pointer /items/' . $position;
                throw new InvalidDocument($error->reason, $error->getMessage(), $location);
            }
        }
        if ('submissionRequest' === $kind) {
            $ids = [];
            foreach ($value->items as $position => $item) {
                $id = 'updated' === $item->state ? $item->data->id : $item->id;
                Wire::origin($id);
                if (isset($ids[$id])) {
                    $this->reject(
                        'duplicate-id',
                        'One submission contains the same ID more than once.',
                        ['items', $position],
                    );
                }
                $ids[$id] = true;
            }
        }
        if ('descriptorResponse' === $kind) {
            $this->descriptorResponse($value);
        } elseif ('feedResponse' === $kind) {
            $this->feedResponse($value, $requestUri);
        }

        return $value;
    }

    private function schemaLocation(?ValidationError $error): string
    {
        if (null === $error) {
            return 'pointer /';
        }
        // Prefer a concrete nested cause over the surrounding $ref/oneOf errors.
        $leaf = $this->schemaLeaf($error);
        $value = $leaf->data()->root();
        $path = [];
        foreach ($leaf->data()->fullPath() as $key) {
            // PHP arrays cast numeric object keys to integers. Recover the JSON
            // container type so a numeric secret key is never treated as an offset.
            $object = $value instanceof stdClass;
            $path[] = $object ? (string) $key : $key;
            $value = $object ? ($value->{(string) $key} ?? null)
                : (is_array($value) ? ($value[$key] ?? null) : null);
        }

        return 'keyword ' . $leaf->keyword() . '; ' . $this->dataLocation($path);
    }

    /** @param list<string|int> $path */
    private function dataLocation(array $path): string
    {
        $item = 'items' === ($path[0] ?? null) && is_int($path[1] ?? null)
            ? 'item ' . ($path[1] + 1) . '; ' : '';
        // Arbitrary object keys may themselves be payload/credentials. Only schema
        // property names and array offsets are safe to include in a diagnostic.
        $parts = array_map(fn(string|int $part): string => is_int($part) ? (string) $part
            : (isset($this->diagnosticKeys[$part]) ? str_replace(['~', '/'], ['~0', '~1'], $part) : '*'), $path);

        return $item . 'pointer /' . implode('/', $parts);
    }

    private function schemaLeaf(ValidationError $error): ValidationError
    {
        $leaf = $error;
        foreach ($error->subErrors() as $child) {
            $candidate = $this->schemaLeaf($child);
            if (count($candidate->data()->fullPath()) >= count($leaf->data()->fullPath())) {
                $leaf = $candidate;
            }
        }

        return $leaf;
    }

    public static function storageTime(DateTimeImmutable $value): string
    {
        $utc = $value->setTimezone(new DateTimeZone('UTC'));

        // Fixed-width ISO expanded years also sort correctly when a valid
        // year-9999 wire offset normalizes into UTC year 10000 (or year 0).
        return '+' . str_pad($utc->format('Y'), 6, '0', STR_PAD_LEFT) . $utc->format('-m-d\TH:i:s\Z');
    }


    private function guard(string $json, int $limit): void
    {
        if (strlen($json) > $this->maxInputBytes) {
            $this->reject('size-limit', 'Raw JSON exceeds the configured response guard.');
        }
        $depth = 0;
        $quoted = false;
        for ($i = 0, $length = strlen($json); $i < $length; ++$i) {
            $char = $json[$i];
            if ($quoted && '\\' === $char) {
                ++$i;
            } elseif ('"' === $char) {
                $quoted = !$quoted;
            } elseif (!$quoted && ('{' === $char || '[' === $char)) {
                if (++$depth > $limit) {
                    $this->reject('depth-limit', 'DATE document exceeds its container depth bound.');
                }
            } elseif (!$quoted && ('}' === $char || ']' === $char)) {
                --$depth;
            }
        }
    }

    private function publication(stdClass $publication): void
    {
        if (Wire::origin($publication->id) !== Wire::origin($publication->publisher)) {
            $this->reject('provenance', 'Publication and original publisher must share an origin.');
        }
        $updated = Wire::timestamp($publication->updated);
        if (isset($publication->expires) && Wire::timestamp($publication->expires) <= $updated) {
            $this->reject('invalid-expiry', 'Expiry must be strictly after updated.');
        }
        $json = $this->canonical->encode($publication);
        if (strlen($json) > 65536) {
            $this->reject('size-limit', 'Publication exceeds 64 KiB canonical bytes.');
        }
        $this->guard($json, 16);
        if ([] !== ($publication->requiredExtensions ?? [])) {
            // This implementation supports core semantics only. Optional opaque
            // extension values survive unchanged; required ones stop the page.
            $this->reject('unsupported-extension', 'Required extension is unsupported.');
        }
        if ('withdrawn' === $publication->status) {
            return;
        }
        $record = $publication->record;
        if ($record->name instanceof stdClass && isset($record->defaultLanguage)
            && !isset($record->name->{$record->defaultLanguage})) {
            $this->reject('invalid-language', 'Default language must exist in the name map.');
        }
        if (isset($record->virtualLocation)) {
            $link = parse_url($record->virtualLocation->url);
            if (false === $link || 'https' !== ($link['scheme'] ?? null) || !isset($link['host'])
                || isset($link['user']) || isset($link['pass'])) {
                $this->reject('invalid-uri', 'Virtual participation needs a public HTTPS URL without credentials.');
            }
        }
        if (isset($record->time)) {
            $time = $record->time;
            $zone = isset($time->timezone) ? self::zone($time->timezone) : null;
            if ('date' === $time->kind) {
                foreach ([$time->start, $time->end] as $date) {
                    if (!preg_match('/\A([0-9]{4})-([0-9]{2})-([0-9]{2})\z/D', $date, $parts)
                        || !checkdate((int) $parts[2], (int) $parts[3], (int) $parts[1])) {
                        $this->reject('invalid-time', 'Invalid civil date.');
                    }
                }
                if ($time->end <= $time->start) {
                    $this->reject('invalid-time', 'Date end must be later than start.');
                }
            } else {
                $start = Wire::timestamp($time->at ?? $time->start);
                if (isset($time->end) && Wire::timestamp($time->end) <= $start) {
                    $this->reject('invalid-time', 'Interval end must be later than start.');
                }
                if (null !== $zone) {
                    foreach (['start', 'end'] as $field) {
                        if (isset($time->{$field})) {
                            $instant = Wire::timestamp($time->{$field});
                            if ($instant->getOffset() !== $instant->setTimezone($zone)->getOffset()) {
                                $this->reject('invalid-timezone', 'Concrete offset disagrees with the IANA zone.');
                            }
                        }
                    }
                }
            }
        }
        if ('entry' === $record->structure && !array_filter(
            $record->representations,
            static fn(stdClass $representation): bool => 'collection' !== $representation->scope,
        )) {
            foreach ($record->representations as $representation) {
                if (!isset($representation->selector)) {
                    $this->reject('missing-selector', 'Collection-only Entry representations require selectors.');
                }
            }
        }
    }

    private function descriptorResponse(stdClass $value): void
    {
        $origin = Wire::origin($value->id);
        foreach (['core'] as $profile) {
            if (!in_array(self::BASE . 'profiles/' . $profile . '/0.0.1', $value->profiles, true)) {
                $this->reject('unsupported-profile', 'Descriptor requires the core profile.');
            }
        }
        $hasFeeds = [] !== ($value->feeds ?? []);
        $publisher = in_array('publisher', $value->roles, true);
        $rpde = in_array(self::BASE . 'profiles/rpde/0.0.1', $value->profiles, true);
        if (($publisher && !$hasFeeds) || $hasFeeds !== $rpde) {
            $this->reject('invalid-descriptor', 'The RPDE profile accompanies feeds; a Publisher must offer a feed.');
        }
        foreach (['search', 'submission'] as $profile) {
            $advertised = in_array(self::BASE . 'profiles/' . $profile . '/0.0.1', $value->profiles, true);
            if (isset($value->{$profile}) !== $advertised) {
                $this->reject('invalid-descriptor', 'Endpoint and advertised profile disagree.');
            }
        }
        if (isset($value->url)) {
            $home = parse_url($value->url);
            if (false === $home || 'https' !== ($home['scheme'] ?? null) || !isset($home['host'])
                || isset($home['user']) || isset($home['pass'])) {
                $this->reject('invalid-descriptor', 'The public service home URL cannot contain credentials.');
            }
        }
        $ids = [];
        foreach ($value->feeds ?? [] as $feed) {
            Wire::origin($feed->id);
            if (Wire::origin($feed->url) !== $origin || isset($ids[$feed->id])) {
                $this->reject(
                    'invalid-descriptor',
                    'Feed origins must match the service; feed identities must be unique.',
                );
            }
            $ids[$feed->id] = true;
        }
        foreach ($value->coverage ?? [] as $coverage) {
            if (Wire::timestamp($coverage->until) <= Wire::timestamp($coverage->from)) {
                $this->reject('invalid-coverage', 'Coverage until must be after from.');
            }
        }
    }

    private function feedResponse(stdClass $page, ?string $requestUri): void
    {
        $requested = null === $requestUri ? new FeedPosition() : FeedPosition::fromUri($requestUri);
        $continuation = FeedPosition::fromUri($page->next);
        if ([] === $page->items) {
            if (null !== $requestUri && $page->next !== $requestUri) {
                $this->reject('invalid-page', 'An empty terminal page must point to its exact request URI.');
            }
            return;
        }
        $ordering = $requested->ordering ?? $continuation->ordering;
        if (null === $ordering || (null !== $requested->ordering && $ordering !== $continuation->ordering)) {
            $this->reject('invalid-page', 'A nonempty page must continue its cursor strategy.');
        }
        $previous = $requested;
        $ids = [];
        foreach ($page->items as $position => $item) {
            try {
                Wire::origin($item->id);
            } catch (InvalidDocument $error) {
                throw new InvalidDocument(
                    $error->reason,
                    $error->getMessage(),
                    $this->dataLocation(['items', $position, 'id']),
                );
            }
            if (!$previous->precedes((int) $item->modified, $item->id, $ordering) || isset($ids[$item->id])) {
                $this->reject(
                    'invalid-page',
                    'Feed positions must increase, with one item per ID.',
                    ['items', $position],
                );
            }
            if ('updated' === $item->state && $item->id !== $item->data->id) {
                $this->reject('provenance', 'Transport and original IDs differ.', ['items', $position, 'id']);
            }
            $previous = new FeedPosition($ordering, (int) $item->modified, $item->id);
            $ids[$item->id] = true;
        }
        if (!$continuation->matches($previous->modified, $previous->id ?? '')) {
            $this->reject('invalid-page', 'Continuation position must match the last returned item.');
        }
    }

    private static function zone(string $name): DateTimeZone
    {
        if (!in_array($name, timezone_identifiers_list(DateTimeZone::ALL_WITH_BC), true)) {
            throw new InvalidDocument('invalid-timezone', 'Unknown IANA timezone.');
        }
        try {
            $zone = new DateTimeZone($name);
        } catch (DateInvalidTimeZoneException) {
            throw new InvalidDocument('invalid-timezone', 'Unknown IANA timezone.');
        }

        return $zone;
    }

    /** Check defined URL/URI members without inspecting free text or opaque extensions. */
    private function urls(mixed $value, ?string $property = null): void
    {
        $links = ['id', 'publisher', 'url', 'href', 'subject', 'sourceType', 'license', 'profile',
            'predicate', 'target', 'next', 'search', 'submission', 'eventStatus',
            'eventAttendanceMode', 'contentTypes', 'topics', 'profiles', 'requiredExtensions'];
        if (is_string($value) && in_array($property, $links, true)) {
            $parts = parse_url($value);
            if (is_array($parts) && (isset($parts['user']) || isset($parts['pass']))) {
                $this->reject('invalid-uri', 'Public URLs cannot contain credentials.');
            }
        } elseif (is_array($value)) {
            foreach ($value as $item) {
                $this->urls($item, $property);
            }
        } elseif ($value instanceof stdClass) {
            foreach (get_object_vars($value) as $key => $child) {
                if (!in_array($key, ['name', 'summary', 'alt', 'extensions'], true)) {
                    $this->urls($child, $key);
                }
            }
        }
    }

    /** @param list<string|int> $path */
    private function numbers(mixed $value, array $path = []): void
    {
        if ((is_int($value) && abs($value) > CanonicalJson::MAX_INTEGER)
            || (is_float($value) && (!is_finite($value)
                || (floor($value) === $value && abs($value) > CanonicalJson::MAX_INTEGER)))) {
            $this->reject(
                'unsafe-number',
                'DATE numbers must be finite and integer values must be interoperable.',
                $path,
            );
        }
        if (is_array($value) || $value instanceof stdClass) {
            foreach ($value instanceof stdClass ? get_object_vars($value) : $value as $key => $child) {
                $key = $value instanceof stdClass ? (string) $key : $key;
                $this->numbers($child, [...$path, $key]);
            }
        }
    }

    /** @param list<string|int>|null $path */
    private function reject(string $reason, string $message, ?array $path = null): never
    {
        throw new InvalidDocument($reason, $message, null === $path ? null : $this->dataLocation($path));
    }
}
