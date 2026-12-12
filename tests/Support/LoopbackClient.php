<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Generator;
use LogicException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\Response\ResponseStream;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\HttpClient\ResponseInterface;
use Symfony\Contracts\HttpClient\ResponseStreamInterface;

/** Test-only HTTPS-identity to local HTTP mapping. Never registered by the bundle. */
final class LoopbackClient implements HttpClientInterface
{
    private HttpClientInterface $client;

    public function __construct(private readonly string $base)
    {
        $this->client = HttpClient::create();
    }

    /** @param array<string, mixed> $options */
    public function request(string $method, string $url, array $options = []): ResponseInterface
    {
        if ('publisher.example' !== parse_url($url, PHP_URL_HOST)) {
            throw new LogicException('Unexpected fixture origin.');
        }
        $path = (string) parse_url($url, PHP_URL_PATH);
        $query = parse_url($url, PHP_URL_QUERY);

        return new MappedResponse($this->client->request($method, $this->base . $path . (is_string($query) ? '?' . $query : ''), $options), $this->base, 'https://publisher.example');
    }

    public function stream(ResponseInterface|iterable $responses, ?float $timeout = null): ResponseStreamInterface
    {
        $mapping = [];
        $native = [];
        foreach ($responses instanceof ResponseInterface ? [$responses] : $responses as $response) {
            if (!$response instanceof MappedResponse) {
                throw new LogicException('Expected a mapped fixture response.');
            }
            $mapping[spl_object_id($response->inner)] = $response;
            $native[] = $response->inner;
        }

        return new ResponseStream((function () use ($native, $mapping, $timeout): Generator {
            foreach ($this->client->stream($native, $timeout) as $response => $chunk) {
                yield $mapping[spl_object_id($response)] => $chunk;
            }
        })());
    }

    /** @param array<string, mixed> $options */
    public function withOptions(array $options): static
    {
        $clone = clone $this;
        $clone->client = $this->client->withOptions($options);

        return $clone;
    }
}
