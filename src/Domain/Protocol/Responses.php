<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use Tidkula\Core\Api\Feed\FeedDescriptor;
use Tidkula\Core\Api\Feed\FeedItem;
use Tidkula\Core\Api\Feed\FeedResponse;
use Tidkula\Core\Api\Feed\Role;
use Tidkula\Core\Api\Feed\ServiceDescriptor;
use Tidkula\Core\Api\Search\SearchResponse;
use Tidkula\Core\Api\Source\SourceStatus;

/** @internal Explicit wire serialization; never reconstruct an original from derived fields. */
final readonly class Responses
{
    public function __construct(private CanonicalJson $canonical = new CanonicalJson()) {}

    public function searchResponse(SearchResponse $page): string
    {
        $header = $this->searchResponseHeader($page->id, $page->asOf, $page->timezone, $page->next);
        $items = implode(',', array_map(static fn($document): string => $document->canonicalJson, $page->items));
        return str_replace('"items":[]', '"items":[' . $items . ']', $header);
    }

    public function searchResponseHeader(string $id, string $asOf, string $timezone, ?string $next): string
    {
        // Fixed ASCII envelope keys already follow JCS order; values still use the single canonicalizer.
        return '{"@context":"' . WireValidator::BASE . 'context/0.0.1","asOf":'
            . $this->canonical->encode($asOf) . ',"id":' . $this->canonical->encode($id) . ',"items":[]'
            . (null === $next ? '' : ',"next":' . $this->canonical->encode($next))
            . ',"timezone":' . $this->canonical->encode($timezone) . ',"type":"SearchPage"}';
    }

    public function descriptorResponse(ServiceDescriptor $service): string
    {
        $document = (object) ['@context' => WireValidator::BASE . 'context/0.0.1', 'type' => 'Service',
            'id' => $service->id, 'protocolVersion' => '0.0.1',
            'name' => $service->name->value ?? (object) $service->name->variants,
            'roles' => array_map(static fn(Role $role): string => $role->value, $service->roles),
            'profiles' => $service->profiles];
        if (null !== $service->url) {
            $document->url = $service->url;
        }
        if ([] !== $service->feeds) {
            $document->feeds = array_map(static fn(FeedDescriptor $feed): object => (object) ['id' => $feed->id,
                'url' => $feed->url, 'epoch' => $feed->epoch, 'profile' => $feed->profile,
                'minCursor' => $feed->minCursor, 'pollInterval' => $feed->pollInterval], $service->feeds);
        }
        if (null !== $service->search) {
            $document->search = $service->search;
        }
        return $this->canonical->encode($document);
    }

    public function feedResponse(FeedResponse $page): string
    {
        return '{"items":[' . implode(',', array_map($this->feedItem(...), $page->items))
            . '],"license":' . $this->canonical->encode($page->license)
            . ',"next":' . $this->canonical->encode($page->next) . '}';
    }

    public function feedItem(FeedItem $item): string
    {
        return '{' . (null === $item->data ? '' : '"data":' . $item->data->canonicalJson . ',')
            . '"id":' . $this->canonical->encode($item->id) . ',"kind":"date-publication","modified":'
            . $item->modified . ',"state":"' . (null === $item->data ? 'deleted' : 'updated') . '"}';
    }

    /** @param list<SourceStatus> $sources */
    public function sources(array $sources, bool $detail, bool $debug): string
    {
        return json_encode(
            array_map(fn(SourceStatus $source): object => $this->source(
                $source,
                $detail,
                $debug,
            ), $sources),
            JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR,
        );
    }

    private function source(SourceStatus $source, bool $detail, bool $debug): object
    {
        return (object) [
            'id' => $source->id,
            'publisher_uri' => $source->publisher,
            'publisher_name' => null === $source->name ? null
                : ($source->name->value ?? (object) $source->name->variants),
            'display_name' => null === $source->displayName ? null
                : ($source->displayName->value ?? (object) $source->displayName->variants),
            'feed_url' => $source->feed,
            'enabled' => (int) $source->enabled,
            'status' => $source->health->value,
            'last_attempt_at' => null === $source->lastAttempt ? null : WireValidator::storageTime(
                $source->lastAttempt,
            ),
            'last_success_at' => null === $source->lastSuccess ? null : WireValidator::storageTime(
                $source->lastSuccess,
            ),
            'consecutive_failures' => $source->consecutiveFailures,
            'retry_after_at' => null === $source->retryAt ? null : WireValidator::storageTime($source->retryAt),
            'hidden_since' => null === $source->hiddenSince ? null : WireValidator::storageTime($source->hiddenSince),
            'last_error_code' => $source->error,
            'last_error_detail' => $detail ? $source->diagnostics->detail : null,
            'last_error_debug' => $debug ? $source->diagnostics->debug : null,
        ];
    }
}
