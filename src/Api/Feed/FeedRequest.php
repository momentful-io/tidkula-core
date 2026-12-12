<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Api\Feed;

use Tidkula\Core\Api\Exception\InvalidQuery;
use Tidkula\Core\Api\Wire;

/** @api Parsed single-valued local change-number export continuation; preserves the terminal request spelling. */
final readonly class FeedRequest
{
    private function __construct(public string $epoch, public string $query, public int $after) {}
    public static function parse(string $epoch, string $query = ''): self
    {
        $after = 0;
        if ('' !== $query) {
            if (strlen($query) > 2048 || preg_match('/%(?![0-9A-Fa-f]{2})/', $query)) {
                throw new InvalidQuery('Invalid feed cursor.');
            }
            $parts = explode('&', $query);
            [$key, $value] = array_pad(explode('=', $parts[0], 2), 2, '');
            $value = urldecode($value);
            if (1 !== count($parts) || 'afterChangeNumber' !== urldecode($key)
                || !preg_match('/\A(?:0|[1-9][0-9]{0,15})\z/D', $value)
                || (int) $value > Wire::MAX_INTEGER) {
                throw new InvalidQuery('Invalid feed cursor.');
            }
            $after = (int) $value;
        }
        return new self($epoch, $query, $after);
    }
}
