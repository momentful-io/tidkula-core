<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Controller;

use Psr\Log\LoggerInterface;
use Symfony\Component\HttpFoundation\Request as HttpRequest;
use Symfony\Component\HttpFoundation\Response;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\FeedGone;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Feed\FeedRequest;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Search\SearchRequest;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;

/** @internal Host-imported protocol adapters; the public PHP boundary is Core. */
final readonly class DiscoveryController
{
    public function __construct(
        private SearchApi $search,
        private FeedApi $feed,
        private Responses $responses,
        private CanonicalJson $canonical,
        private LoggerInterface $logger,
    ) {}

    public function descriptorResponse(HttpRequest $request): Response
    {
        return $this->respond($request, fn(): string => $this->responses->descriptorResponse(
            $this->feed->describe(),
        ), 'core');
    }

    public function searchResponse(HttpRequest $request): Response
    {
        return $this->respond($request, fn(): string => $this->responses->searchResponse($this->search->query(
            SearchRequest::parse($request->server->get('QUERY_STRING', '')),
        )));
    }

    public function feedResponse(HttpRequest $request, string $epoch): Response
    {
        return $this->respond($request, fn(): string => $this->responses->feedResponse($this->feed->read(
            FeedRequest::parse($epoch, $request->server->get('QUERY_STRING', '')),
        )), 'rpde', 'application/json');
    }

    /** @param callable(): string $read */
    private function respond(
        HttpRequest $request,
        callable $read,
        string $profile = 'search',
        string $mediaType = 'application/ld+json',
    ): Response {
        try {
            if (!$request->isMethod('GET') && !$request->isMethod('HEAD')) {
                $response = $this->problem(405, 'invalid-request', 'Only GET and HEAD are supported.');
                $response->headers->set('Allow', 'GET, HEAD');
            } else {
                $response = new Response($read(), headers: ['Content-Type' => $mediaType . '; charset=utf-8',
                    'Link' => '<' . WireValidator::BASE . 'profiles/' . $profile . '/0.0.1>; rel="profile"']);
            }
        } catch (CoreException $error) {
            if ($error->budget) {
                $request->attributes->set('_tidkula_search_budget', true);
            } elseif ($error->status >= 500) {
                $this->logger->error(
                    'Public discovery index access failed: {reason}',
                    ['reason' => $error->getMessage(), 'exception' => $error],
                );
            }
            $response = $this->problem($error->status, $error->problem, $error->publicDetail);
            if ($error instanceof FeedGone) {
                $response->setContent($this->canonical->encode((object) [
                    'type' => WireValidator::BASE . 'problems/resync-required', 'title' => 'Gone',
                    'status' => 410, 'detail' => $error->publicDetail, 'descriptor' => $error->descriptor]));
                $response->headers->set('Link', '<' . $error->descriptor . '>; rel="service-desc"');
            }
        }
        return $response;
    }

    private function problem(int $status, string $suffix, string $detail): Response
    {
        return new Response(
            $this->canonical->encode((object) ['type' => WireValidator::BASE . 'problems/' . $suffix,
                'title' => Response::$statusTexts[$status], 'status' => $status, 'detail' => $detail]),
            $status,
            ['Content-Type' => 'application/problem+json; charset=utf-8'],
        );
    }
}
