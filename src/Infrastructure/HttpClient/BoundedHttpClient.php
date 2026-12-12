<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Infrastructure\HttpClient;

use InvalidArgumentException;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Symfony\Contracts\Service\ResetInterface;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Api\Wire;

/** @internal Injected HTTP boundary. The bundle supplies Symfony's NoPrivateNetworkHttpClient. */
final class BoundedHttpClient
{
    /** Symfony 8.2's 30 private/special ranges, fixed across supported Symfony versions. */
    public const BLOCKED_SUBNETS = [
        '127.0.0.0/8', '10.0.0.0/8', '192.168.0.0/16', '192.0.0.0/24', '192.0.2.0/24',
        '198.51.100.0/24', '203.0.113.0/24', '172.16.0.0/12', '169.254.0.0/16', '192.88.99.0/24',
        '198.18.0.0/15', '0.0.0.0/8', '240.0.0.0/4', '100.64.0.0/10', '224.0.0.0/4',
        '::1/128', 'fc00::/7', 'fe80::/10', 'fec0::/10', '::ffff:0:0/96', '::/128', '::/96',
        '100::/64', '2002::/16', '2001::/32', '2001:db8::/32', '2001:0002::/48',
        '64:ff9b::/96', '64:ff9b:1::/48', 'ff00::/8',
    ];

    public function __construct(
        private readonly HttpClientInterface $client,
        private readonly float $timeoutSeconds = 10,
        private readonly int $maxResponseBytes = 2097152,
    ) {
        if (!is_finite($timeoutSeconds) || $timeoutSeconds <= 0 || $maxResponseBytes < 2097152) {
            throw new InvalidArgumentException(
                'HTTP timeout must be positive and the byte guard must accept a 2 MiB DATE body.',
            );
        }
    }

    /** Start one admission or source run; subsequent pages share Symfony's checked DNS pin. */
    public function beginRun(): void
    {
        if ($this->client instanceof ResetInterface) {
            $this->client->reset();
        }
    }

    public function get(string $uri, string $accept = 'application/json', ?float $remainingSeconds = null): HttpResponse
    {
        Wire::origin($uri, Wire::MAX_FEED_URL);
        $timeout = min($this->timeoutSeconds, $remainingSeconds ?? $this->timeoutSeconds);
        if ($timeout <= 0) {
            throw new FetchException('time-budget');
        }
        $limit = $this->maxResponseBytes;
        $response = null;
        try {
            $response = $this->client->request('GET', $uri, [
                'headers' => ['Accept' => $accept],
                'timeout' => $timeout, 'max_duration' => $timeout,
                'max_redirects' => 0, 'proxy' => '', 'no_proxy' => '*',
                'verify_peer' => true, 'verify_host' => true,
                'on_progress' => static function (int $received, int $size) use ($limit): void {
                    if ($received > $limit || $size > $limit) {
                        throw new FetchException('response-size');
                    }
                },
            ]);
            $status = $response->getStatusCode();
            $headers = $response->getHeaders(false);
            if ((int) ($headers['content-length'][0] ?? 0) > $limit) {
                throw new FetchException('response-size');
            }
            if (200 === $status && strtolower(trim(explode(';', $headers['content-type'][0] ?? '')[0])) !== $accept) {
                throw new FetchException('media-type');
            }
            $body = '';
            foreach ($this->client->stream($response, $timeout) as $chunk) {
                if ($chunk->isTimeout()) {
                    throw new FetchException('http-timeout');
                }
                $body .= $chunk->getContent();
                if (strlen($body) > $limit) {
                    throw new FetchException('response-size');
                }
            }

            $effectiveUri = $response->getInfo('url');
            if (!is_string($effectiveUri) || Wire::origin($effectiveUri, Wire::MAX_FEED_URL) !== Wire::origin(
                $uri,
                Wire::MAX_FEED_URL,
            )) {
                throw new FetchException('response-uri');
            }

            return new HttpResponse($status, $body, $headers['retry-after'][0] ?? null, $effectiveUri);
        } catch (TransportExceptionInterface $error) {
            throw new FetchException('http-transport', previous: $error);
        } finally {
            $response?->cancel();
        }
    }
}
