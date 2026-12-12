<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Symfony\Contracts\HttpClient\ResponseInterface;

/** Reverse the loopback transport mapping in response metadata, including URL normalization. */
final class MappedResponse implements ResponseInterface
{
    public function __construct(public readonly ResponseInterface $inner, private readonly string $loopback, private readonly string $origin) {}

    public function getStatusCode(): int
    {
        return $this->inner->getStatusCode();
    }

    public function getHeaders(bool $throw = true): array
    {
        return $this->inner->getHeaders($throw);
    }

    public function getContent(bool $throw = true): string
    {
        return $this->inner->getContent($throw);
    }

    /** @return array<array-key, mixed> */
    public function toArray(bool $throw = true): array
    {
        return $this->inner->toArray($throw);
    }

    public function cancel(): void
    {
        $this->inner->cancel();
    }

    public function getInfo(?string $type = null): mixed
    {
        $info = $this->inner->getInfo($type);
        if (null === $type) {
            $info['url'] = $this->origin . substr($info['url'], strlen($this->loopback));
        } elseif ('url' === $type) {
            $info = $this->origin . substr($info, strlen($this->loopback));
        }

        return $info;
    }
}
