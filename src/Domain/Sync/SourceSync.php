<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Domain\Sync;

use DateTimeImmutable;
use DateTimeZone;
use InvalidArgumentException;
use Random\Randomizer;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Contracts\HttpClient\Exception\TransportExceptionInterface;
use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Source\Diagnostics;
use Tidkula\Core\Api\Source\SyncOutcome;
use Tidkula\Core\Api\Source\SyncResult;
use Tidkula\Core\Api\Wire;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\HttpClient\HttpResponse;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** @internal Direct Publisher feed retrieval. HTTP and preparation always precede the write lock. */
final class SourceSync
{
    private readonly Randomizer $random;

    public function __construct(
        private readonly SourceRepository $repository,
        private readonly Sources $sources,
        private readonly Projection $publications,
        private readonly Documents $documents,
        private readonly BoundedHttpClient $http,
        private readonly ClockInterface $clock,
        private readonly int $maxPages = 100,
        private readonly float $maxSeconds = 60,
        private readonly int $retryDelaySeconds = 60,
        private readonly int $maxRetryDelaySeconds = 86400,
        ?Randomizer $random = null,
        private readonly bool $errorDetail = true,
        private readonly bool $debug = false,
        private readonly int $descriptorRefreshSeconds = 259200,
    ) {
        if ($maxPages < 1 || !is_finite($maxSeconds) || $maxSeconds <= 0
            || $retryDelaySeconds < 1 || $maxRetryDelaySeconds < $retryDelaySeconds || $descriptorRefreshSeconds < 1) {
            throw new InvalidArgumentException('Sync budgets and retry bounds must be positive and ordered.');
        }
        $this->random = $random ?? new Randomizer();
    }

    public function run(int $id): SyncResult
    {
        $source = $this->sources->get($id);
        if (null === $source) {
            return $this->result(SyncOutcome::Skipped);
        }
        if (!$source->enabled) {
            return $this->result(SyncOutcome::Disabled);
        }
        $attempt = $this->clock->now();
        $source = $this->repository->configurePolicy($source, $attempt);
        if (null === $source) {
            return $this->result(SyncOutcome::Obsolete);
        }
        if (null !== $source->retryAfterAt && $source->retryAfterAt > $attempt) {
            return $this->result(SyncOutcome::Waiting);
        }
        $started = hrtime(true);
        $requests = 0;
        $pages = 0;
        $items = 0;
        $status = 0;
        $retryAfter = null;
        $recovering = str_starts_with($source->lastErrorCode ?? '', 'recovery-');
        $attempted = false;
        try {
            $this->http->beginRun();
            if ($recovering && $this->remaining($started) > 0) {
                $attempted = true;
                $response = $this->http->get(
                    $source->descriptorUri,
                    'application/ld+json',
                    $this->remaining($started),
                );
                $status = $response->status;
                $retryAfter = $response->retryAfter;
                $replacement = $this->recover($source, $response);
                if (null === $replacement) {
                    return $this->result(SyncOutcome::Obsolete);
                }
                $epoch = $source->feedEpoch;
                $source = $replacement;
                if ($source->feedEpoch === $epoch) {
                    $message = 'The descriptor still lists the feed that returned 404/410;'
                        . ' waiting for a new feed generation.';
                    throw new FetchException('no-replacement', message: $message);
                }
                $recovering = false;
            }
            $checked = $source->descriptorCheckedAt ?? $source->monitorStartedAt;
            if (!$recovering && $attempt->getTimestamp() - $checked->getTimestamp() >= $this->descriptorRefreshSeconds
                && $this->remaining($started) > 0) {
                $attempted = true;
                $response = $this->http->get($source->descriptorUri, 'application/ld+json', $this->remaining($started));
                $status = $response->status;
                $retryAfter = $response->retryAfter;
                $replacement = $this->recover($source, $response);
                if (null === $replacement) {
                    return $this->result(SyncOutcome::Obsolete);
                }
                $source = $replacement;
            }
            while ($requests < $this->maxPages && $this->remaining($started) > 0) {
                $request = $source->pendingNextUri ?? $source->activeNextUri ?? $source->feedUrl;
                ++$requests;
                $attempted = true;
                $status = 0;
                $retryAfter = null;
                $response = $this->http->get($request, remainingSeconds: $this->remaining($started));
                $status = $response->status;
                $retryAfter = $response->retryAfter;
                if (in_array($status, [404, 410], true)) {
                    // Recover only through the configured trusted descriptor;
                    // an error body's arbitrary descriptor URL is never fetched.
                    $recovering = true;
                    $feedStatus = $status;
                    if ($this->remaining($started) <= 0) {
                        return $this->partial(
                            $source,
                            $attempt,
                            $pages,
                            $items,
                            'recovery-pending',
                            true,
                            $feedStatus,
                            'Feed returned ' . $feedStatus . '; descriptor recovery waits for the next run.',
                        );
                    }
                    $status = 0;
                    $retryAfter = null;
                    $response = $this->http->get(
                        $source->descriptorUri,
                        'application/ld+json',
                        $this->remaining($started),
                    );
                    $status = $response->status;
                    $retryAfter = $response->retryAfter;
                    $replacement = $this->recover($source, $response);
                    if (null === $replacement) {
                        return $this->result(SyncOutcome::Obsolete, $pages, $items);
                    }
                    $changed = $replacement->feedEpoch !== $source->feedEpoch;
                    $source = $replacement;
                    if (!$changed) {
                        return $this->partial(
                            $source,
                            $attempt,
                            $pages,
                            $items,
                            'recovery-pending',
                            true,
                            $feedStatus,
                            'Feed returned ' . $feedStatus . '; the descriptor still lists it;'
                            . ' waiting for a new feed generation.',
                        );
                    }
                    $recovering = false;
                    continue;
                }
                if (304 === $status) {
                    return $this->partial($source, $attempt, $pages, $items, 'unexpected-304', true, $status);
                }
                if (200 !== $status) {
                    throw new FetchException('http-' . $status);
                }
                $page = $this->documents->feedResponse($response->body, $response->requestUri);
                if (Wire::origin($page->next, Wire::MAX_FEED_URL) !== Wire::origin($source->publisherUri)) {
                    throw new InvalidDocument('provenance', 'Continuation leaves the admitted publisher origin.');
                }
                $prepared = [];
                foreach ($page->items as $position => $item) {
                    if (Wire::origin($item->id) !== Wire::origin($source->publisherUri)
                        || ('updated' === $item->state->value && $item->data?->publisher !== $source->publisherUri)) {
                        throw new InvalidDocument(
                            'provenance',
                            'Feed contains an original outside the configured direct publisher.',
                            'item ' . ($position + 1) . '; pointer /items/' . $position,
                        );
                    }
                    $prepared[] = 'updated' === $item->state->value
                        ? $this->publications->prepare($item->data ?? throw new InvalidDocument(
                            'invalid-publication',
                            'Missing original.',
                        )) : null;
                }
                $applied = $this->repository->applyPage($source, $page, $prepared, $attempt, $this->clock->now());
                if (null === $applied) {
                    return $this->result(SyncOutcome::Obsolete, $pages, $items);
                }
                $source = $applied;
                ++$pages;
                $items += count($page->items);
                if ([] === $page->items) {
                    return $this->result(SyncOutcome::Ok, $pages, $items);
                }
            }
            return !$attempted ? $this->result(SyncOutcome::Partial, $pages, $items)
                : $this->partial($source, $attempt, $pages, $items);
        } catch (InvalidDocument|FetchException $error) {
            return $this->failure(
                $source,
                $attempt,
                $pages,
                $items,
                ($recovering ? 'recovery-' : '') . $error->reason,
                $status,
                $retryAfter,
                $error,
            );
        } catch (Throwable $error) {
            // Preserve the request-context fence for unexpected failures too.
            // A broken database must not mask the original exception or stop the command's loop.
            try {
                $this->failure($source, $attempt, $pages, $items, 'internal-error', $status, null, $error);
            } catch (Throwable) {
            }
            throw $error;
        }
    }

    public function diagnostics(Throwable $error, int $status = 0): Diagnostics
    {
        $known = $error instanceof InvalidDocument || $error instanceof FetchException;
        // Arbitrary library exception messages can contain SQL values, URLs or headers.
        $message = $error instanceof CoreException && null !== $error->diagnostics->detail
            ? $error->diagnostics->detail
            : ($known ? ($error instanceof FetchException ? $error->detail() : $error->getMessage())
                : 'Unexpected internal failure; untrusted message redacted.');
        $location = $error instanceof InvalidDocument ? $error->location : null;
        $detail = ($status > 0 ? 'HTTP ' . $status . '; ' : '')
            . (null !== $location ? $location . '; ' : '') . $message;
        $debug = null;
        if ($this->debug) {
            $debug = $error::class . ': ' . $detail . "\n" . $error->getFile() . ':' . $error->getLine();
            $previous = $error->getPrevious();
            if ($previous instanceof TransportExceptionInterface) {
                $debug .= "\nCaused by " . $previous::class;
            }
            foreach (array_slice($error->getTrace(), 0, 24) as $frame) {
                $debug .= "\n" . ($frame['file'] ?? '[internal]') . ':' . ($frame['line'] ?? 0)
                    . ' ' . ($frame['class'] ?? '') . ($frame['type'] ?? '') . $frame['function'] . '()';
            }
            $debug = mb_strcut($debug, 0, 16384, 'UTF-8');
        }

        return new Diagnostics($this->errorDetail ? mb_strcut($detail, 0, 1024, 'UTF-8') : null, $debug);
    }

    private function recover(SourceState $captured, HttpResponse $response): ?SourceState
    {
        if (200 !== $response->status) {
            throw new FetchException('descriptor-http-' . $response->status);
        }

        return $this->sources->recover($captured, $this->documents->descriptorResponse($response->body));
    }

    private function partial(
        SourceState $captured,
        DateTimeImmutable $attempt,
        int $pages,
        int $items,
        ?string $reason = null,
        bool $wait = false,
        int $status = 0,
        ?string $message = null,
    ): SyncResult {
        $diagnostics = null === $reason ? new Diagnostics()
            : $this->diagnostics(new FetchException($reason, message: $message), $status);
        $applied = $this->repository->partial($captured, $attempt, $reason, $wait, $diagnostics, $this->clock->now());

        return $this->result(
            $applied ? SyncOutcome::Partial : SyncOutcome::Obsolete,
            $pages,
            $items,
            $applied ? $reason : null,
            $applied ? $diagnostics : null,
        );
    }

    private function failure(
        SourceState $captured,
        DateTimeImmutable $attempt,
        int $pages,
        int $items,
        string $reason,
        int $status,
        ?string $retryAfter,
        Throwable $error,
    ): SyncResult {
        $diagnostics = $this->diagnostics($error, $status);
        $failures = $captured->consecutiveFailures + 1;
        $now = $this->clock->now();
        $power = 2 ** min(10, $failures - 1);
        $delay = min($this->maxRetryDelaySeconds, $this->retryDelaySeconds * $power);
        $requested = $this->retryDelay($retryAfter, $now);
        if (503 === $status) {
            $delay = max($this->random->getInt(3600, 7200), $requested);
        } elseif (429 === $status) {
            $base = max($this->retryDelaySeconds, $requested, $captured->pollInterval);
            $delay = max($requested, min($this->maxRetryDelaySeconds, $base * $power));
        }
        $delay = max($delay, $captured->pollInterval);
        $applied = $this->repository->failure(
            $captured,
            $attempt,
            $reason,
            $failures,
            (int) $delay,
            $diagnostics,
            $now,
        );

        return $this->result(
            $applied ? SyncOutcome::Error : SyncOutcome::Obsolete,
            $pages,
            $items,
            $applied ? $reason : null,
            $applied ? $diagnostics : null,
        );
    }

    private function retryDelay(?string $value, DateTimeImmutable $now): int
    {
        if (null === $value) {
            return 0;
        }
        if (ctype_digit($value)) {
            // Delta seconds larger than a DATE year range are not useful dates.
            return (int) min((float) $value, 315576000000);
        }
        $time = DateTimeImmutable::createFromFormat('!D, d M Y H:i:s \G\M\T', $value, new DateTimeZone('UTC'));

        return false === $time ? 0 : max(0, $time->getTimestamp() - $now->getTimestamp());
    }

    /** @phpstan-impure */
    private function remaining(int $started): float
    {
        return $this->maxSeconds - (hrtime(true) - $started) / 1e9;
    }

    private function result(
        SyncOutcome $outcome,
        int $pages = 0,
        int $items = 0,
        ?string $error = null,
        ?Diagnostics $diagnostics = null,
    ): SyncResult {
        return new SyncResult($outcome, $pages, $items, $error, $diagnostics ?? new Diagnostics());
    }
}
