<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Search;

use DateTimeImmutable;
use InvalidArgumentException;
use JsonException;
use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Search\SearchRequest as Query;

/** @internal Stateless signed keyset: local identity, filter hash and internal row id, never a URI. */
final class SearchCursor
{
    public function __construct(private readonly string $secret, private readonly int $lifetime)
    {
        if ('' === $secret || $lifetime < 1) {
            throw new InvalidArgumentException('Search needs a secret and positive cursor lifetime.');
        }
    }

    public function encode(Query $query, string $identity, SearchPosition $row, DateTimeImmutable $now): string
    {
        return $this->sign([1, $this->filterHash($query), $identity, (int) $row->id,
            (int) $row->sortUndated, (int) $row->sortStart, $now->getTimestamp()]);
    }

    public function decode(Query $query, string $identity, DateTimeImmutable $now): ?SearchPosition
    {
        if (!isset($query->parameters['cursor'])) {
            return null;
        }
        $token = $query->parameters['cursor'];
        if (!preg_match('/\A([a-zA-Z0-9_-]+)\.([a-f0-9]{64})\z/D', $token, $parts)
            || !hash_equals(hash_hmac('sha256', $parts[1], $this->secret), $parts[2])) {
            throw new InvalidQuery('Invalid search cursor.');
        }
        try {
            $values = json_decode(
                (string) base64_decode(strtr($parts[1], '-_', '+/'), true),
                true,
                flags: JSON_THROW_ON_ERROR,
            );
        } catch (JsonException) {
            throw new InvalidQuery('Invalid search cursor.');
        }
        if (!is_array($values) || !array_is_list($values) || count($values) !== 7 || $values[0] !== 1
            || $values[1] !== $this->filterHash($query) || !is_string($values[2])
            || !is_int($values[3]) || $values[3] < 1 || !in_array($values[4], [0, 1], true)
            || !is_int($values[5])
            || (1 === $values[4] && 0 !== $values[5]) || !is_int($values[6])
            || $values[6] < -62135596800 || $values[6] > 253402300799 || $values[6] > $now->getTimestamp()) {
            throw new InvalidQuery('Search cursor does not match these filters.');
        }
        if ($values[2] !== $identity || $now->getTimestamp() - $values[6] >= $this->lifetime) {
            throw new InvalidQuery('Search cursor expired; restart the search.', 410, 'search-cursor-expired');
        }
        return new SearchPosition($values[3], $values[4], $values[5]);
    }

    public function maximumLength(): int
    {
        return strlen($this->sign([1, str_repeat('f', 64), str_repeat('f', 36), PHP_INT_MAX,
            1, PHP_INT_MIN, 253402300799]));
    }

    private function filterHash(Query $query): string
    {
        return hash('sha256', json_encode($query->filters(), JSON_THROW_ON_ERROR));
    }

    /** @param list<int|string> $value */
    private function sign(array $value): string
    {
        $payload = rtrim(strtr(base64_encode(json_encode($value, JSON_THROW_ON_ERROR)), '+/', '-_'), '=');
        return $payload . '.' . hash_hmac('sha256', $payload, $this->secret);
    }
}
