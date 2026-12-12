<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Protocol;

use stdClass;
use Tidkula\Core\Api\Feed\FeedDescriptor;
use Tidkula\Core\Api\Feed\Role;
use Tidkula\Core\Api\Feed\ServiceDescriptor;
use Tidkula\Core\Api\Publication\Publication;
use Tidkula\Core\Domain\Sync\ReceivedFeedItem;
use Tidkula\Core\Domain\Sync\ReceivedFeedResponse;
use Tidkula\Core\Domain\Sync\TransportState;

/** @internal The only wire-to-model boundary. Decoded JSON never leaves this layer. */
final readonly class Documents
{
    public function __construct(
        private WireValidator $validator = new WireValidator(),
        private Originals $originals = new Originals(),
    ) {}

    public function publication(string $json): Publication
    {
        return $this->originals->fromDecoded($this->validator->validate($json));
    }

    public function descriptorResponse(string $json): ServiceDescriptor
    {
        $document = $this->validator->validate($json, 'descriptorResponse');
        return new ServiceDescriptor(
            $document->id,
            TextRules::view($document->name),
            array_values(array_map(Role::from(...), $document->roles)),
            $document->profiles,
            array_values(array_map(static fn(stdClass $feed): FeedDescriptor => new FeedDescriptor(
                $feed->id,
                $feed->url,
                $feed->epoch,
                $feed->profile,
                (int) $feed->minCursor,
                (int) $feed->pollInterval,
            ), $document->feeds ?? [])),
            $document->search ?? null,
            $document->url ?? null,
        );
    }

    public function feedResponse(string $json, string $requestUri): ReceivedFeedResponse
    {
        $document = $this->validator->validate($json, 'feedResponse', $requestUri);
        return new ReceivedFeedResponse(
            $document->license,
            $document->next,
            array_values(array_map(fn(stdClass $i): ReceivedFeedItem => new ReceivedFeedItem(
                $i->id,
                (int) $i->modified,
                TransportState::from($i->state),
                isset($i->data) ? $this->originals->fromDecoded(
                    $i->data,
                ) : null,
            ), $document->items)),
        );
    }

}
