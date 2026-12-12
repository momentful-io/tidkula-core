<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use RuntimeException;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\Process\Process;

/** Local HTTP boundary for tests, never registered as a Core service. */
final class FixtureServer
{
    private Process $process;
    private string $baseUri;

    public function __construct(string $scenario = 'initial', ?string $router = null)
    {
        $socket = stream_socket_server('tcp://127.0.0.1:0', $errno, $error);
        if (false === $socket) {
            throw new RuntimeException('Cannot reserve a local fixture port: ' . $error);
        }
        $address = stream_socket_get_name($socket, false);
        fclose($socket);
        if (false === $address) {
            throw new RuntimeException('Cannot read the fixture port.');
        }
        $this->baseUri = 'http://' . $address;
        $router ??= __DIR__ . '/../Fixtures/server/router.php';
        $root = dirname($router);
        $this->process = new Process([PHP_BINARY, '-S', $address, '-t', $root, $router], env: ['TIDKULA_FIXTURE_SCENARIO' => $scenario]);
        $this->process->setTimeout(10);
        $this->process->start();
        if (!$this->process->waitUntil(static fn(string $type, string $output): bool => str_contains($output, 'Development Server'))) {
            throw new RuntimeException('Fixture server did not start: ' . $this->process->getErrorOutput());
        }
    }

    public function baseUri(): string
    {
        return $this->baseUri;
    }

    /** @return array{status: int, type: string, body: string} */
    public function get(string $path): array
    {
        if (!str_starts_with($path, '/') || str_starts_with($path, '//')) {
            throw new RuntimeException('Fixture requests must use a local absolute path.');
        }
        $client = HttpClient::create(['timeout' => 1, 'max_duration' => 2, 'max_redirects' => 0, 'no_proxy' => '*']);
        $response = $client->request('GET', $this->baseUri . $path);
        $status = $response->getStatusCode();
        $body = '';
        foreach ($client->stream($response) as $chunk) {
            $body .= $chunk->getContent();
            if (strlen($body) > 2097152) {
                $response->cancel();
                throw new RuntimeException('Fixture response exceeds the test byte budget.');
            }
        }

        return ['status' => $status, 'type' => $response->getHeaders(false)['content-type'][0], 'body' => $body];
    }

    public function stop(): void
    {
        $this->process->stop(0);
    }
}
