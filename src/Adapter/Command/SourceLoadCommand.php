<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use InvalidArgumentException;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Formatter\OutputFormatter;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Exception\FetchException;
use Tidkula\Core\Api\Exception\IndexUnavailable;
use Tidkula\Core\Api\Exception\InvalidDocument;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\Source\SourceDefinition;

#[AsCommand(
    name: 'tidkula:source:load',
    description: 'Admit configured direct publishers through their DATE descriptors.',
)]
/** @internal */
final class SourceLoadCommand extends Command
{
    /** @param list<array{descriptor: string, publisher: string, feed_id: ?string}> $configuration */
    public function __construct(
        private readonly SourceApi $sources,
        private readonly array $configuration,
        private readonly bool $errorDetail = true,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $exit = self::SUCCESS;
        foreach ($this->configuration as $index => $source) {
            try {
                $id = $this->sources->load(new SourceDefinition(
                    $source['descriptor'],
                    $source['publisher'],
                    $source['feed_id'],
                ));
                $output->writeln('Publisher ' . $id . ': ' . $source['publisher']);
            } catch (Throwable $error) {
                $output->writeln(OutputFormatter::escape($this->failureMessage($index + 1, $error)));
                $exit = self::FAILURE;
            }
        }
        if ([] === $this->configuration) {
            $output->writeln('No sources configured; existing sources are unchanged.');
        }

        return $exit;
    }

    private function failureMessage(int $position, Throwable $error): string
    {
        $detail = $error instanceof CoreException ? $error->diagnostics->detail : null;
        if (($error::class === CoreException::class || $error instanceof IndexUnavailable)
            && null !== $error->getPrevious()) {
            $error = $error->getPrevious();
        }
        $known = $error instanceof InvalidDocument || $error instanceof FetchException
            || $error instanceof InvalidArgumentException;
        $reason = $known ? ($error instanceof InvalidArgumentException ? 'invalid-configuration' : $error->reason)
            : 'internal-error';
        $message = 'Source configuration ' . $position . ': ' . $reason . '.';
        if (!$known) {
            return $message . ' ' . $error::class
                . ($this->errorDetail && null !== $detail ? ' ' . $detail : '');
        }
        if ($this->errorDetail) {
            $detail ??= $error instanceof FetchException ? $error->detail() : $error->getMessage();
            if ($error instanceof InvalidDocument && null !== $error->location
                && !str_starts_with($detail, $error->location . '; ')) {
                $detail = $error->location . '; ' . $detail;
            }
            $message .= ' ' . mb_strcut($detail, 0, 1024, 'UTF-8');
        }

        return $message;
    }
}
