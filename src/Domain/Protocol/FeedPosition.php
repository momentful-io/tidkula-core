<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Wire;

/** @internal Full next URLs are persisted; parsed positions are request-local values. */
final readonly class FeedPosition
{
    public function __construct(
        public ?FeedOrdering $ordering = null,
        public int $modified = 0,
        public ?string $id = null,
    ) {}

    public static function fromUri(string $uri): self
    {
        Wire::origin($uri, Wire::MAX_FEED_URL);
        $values = [];
        foreach (explode('&', (string) parse_url($uri, PHP_URL_QUERY)) as $pair) {
            [$key, $value] = array_pad(explode('=', $pair, 2), 2, '');
            $key = rawurldecode($key);
            if (!in_array($key, ['afterChangeNumber', 'afterTimestamp', 'afterId'], true)) {
                continue;
            }
            if (isset($values[$key])) {
                throw new InvalidDocument('invalid-cursor', 'Feed cursor parameters occur at most once.');
            }
            $values[$key] = rawurldecode($value);
        }
        if ([] === $values) {
            return new self();
        }
        if (isset($values['afterChangeNumber'])) {
            if (1 !== count($values)) {
                throw new InvalidDocument('invalid-cursor', 'Feed cursor strategies cannot be mixed.');
            }
            return new self(FeedOrdering::ChangeNumber, self::number($values['afterChangeNumber']));
        }
        if (!isset($values['afterTimestamp'], $values['afterId'])) {
            throw new InvalidDocument('invalid-cursor', 'Timestamp paging needs both timestamp and item ID.');
        }
        Wire::origin($values['afterId']);
        return new self(FeedOrdering::TimestampId, self::number($values['afterTimestamp']), $values['afterId']);
    }

    public function precedes(int $modified, string $id, FeedOrdering $ordering): bool
    {
        return $modified > $this->modified
            || (FeedOrdering::TimestampId === $ordering && $modified === $this->modified
                && strcmp($id, $this->id ?? '') > 0);
    }

    public function matches(int $modified, string $id): bool
    {
        return null !== $this->ordering && $modified === $this->modified
            && (FeedOrdering::ChangeNumber === $this->ordering || $id === $this->id);
    }

    private static function number(string $value): int
    {
        if (!preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/D', $value) || (int) $value > Wire::MAX_INTEGER) {
            throw new InvalidDocument('invalid-cursor', 'Feed timestamps and change numbers use safe integer values.');
        }
        return (int) $value;
    }
}
