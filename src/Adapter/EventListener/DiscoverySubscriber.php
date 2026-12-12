<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\EventListener;

use InvalidArgumentException;
use Psr\Log\LoggerInterface;
use Symfony\Component\EventDispatcher\EventSubscriberInterface;
use Symfony\Component\HttpFoundation\JsonResponse;
use Symfony\Component\HttpKernel\Event\ExceptionEvent;
use Symfony\Component\HttpKernel\Event\ResponseEvent;
use Symfony\Component\HttpKernel\KernelEvents;
use Tidkula\Core\Domain\Protocol\WireValidator;

/** @internal Public headers also apply when controller construction or another adapter fails. */
final class DiscoverySubscriber implements EventSubscriberInterface
{
    public function __construct(
        private readonly LoggerInterface $logger,
        private readonly int $unavailableRetryAfterSeconds = 60,
    ) {
        if ($unavailableRetryAfterSeconds < 1) {
            throw new InvalidArgumentException('search.unavailable_retry_after_seconds must be positive.');
        }
    }

    public static function getSubscribedEvents(): array
    {
        return [KernelEvents::RESPONSE => 'response', KernelEvents::EXCEPTION => ['exception', 10]];
    }

    public function response(ResponseEvent $event): void
    {
        if (!$event->getRequest()->attributes->get('_tidkula_discovery', false)) {
            return;
        }
        $headers = $event->getResponse()->headers;
        $headers->set('Cache-Control', 'no-store');
        $headers->set('X-Content-Type-Options', 'nosniff');
        $headers->set('Access-Control-Allow-Origin', '*');
        $headers->set('Access-Control-Expose-Headers', 'Link, Retry-After');
        if (503 === $event->getResponse()->getStatusCode()
            && !$event->getRequest()->attributes->get('_tidkula_search_budget', false)) {
            $headers->set('Retry-After', (string) $this->unavailableRetryAfterSeconds);
        }
    }

    public function exception(ExceptionEvent $event): void
    {
        if (!$event->getRequest()->attributes->get('_tidkula_discovery', false)) {
            return;
        }
        $error = $event->getThrowable();
        $this->logger->error(
            'Public discovery request failed: {reason}',
            ['reason' => $error->getMessage(), 'exception' => $error],
        );
        $event->setResponse(new JsonResponse(
            ['type' => WireValidator::BASE . 'problems/temporarily-unavailable',
                'title' => 'Temporarily unavailable', 'status' => 503,
                'detail' => 'temporarily unavailable'],
            503,
            ['Content-Type' => 'application/problem+json; charset=utf-8'],
        ));
    }
}
