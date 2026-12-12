<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use InvalidArgumentException;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Tidkula\Core\Api\Source\SourceApi;

/** @internal Two small administrative adapters share argument validation. */
final class SourceActionCommand extends Command
{
    public function __construct(private readonly SourceApi $sources, private readonly string $action)
    {
        if (!in_array($action, ['remove', 'rebuild'], true)) {
            throw new InvalidArgumentException('Unknown source action.');
        }
        parent::__construct('tidkula:source:' . $action);
    }

    protected function configure(): void
    {
        $this->setDescription('remove' === $this->action
            ? 'Remove a source while retaining original revision protection.'
            : 'Start a full pending scan while keeping current source membership.');
        $this->addArgument('source-id', InputArgument::REQUIRED, 'The registered source ID.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $value = $input->getArgument('source-id');
        if (!is_string($value) || !ctype_digit($value) || (int) $value < 1) {
            throw new InvalidArgumentException('source-id must be a positive integer.');
        }
        if ('remove' === $this->action) {
            $this->sources->remove((int) $value);
        } else {
            $this->sources->rebuild((int) $value);
        }
        $output->writeln('Source ' . $value . ': ' . $this->action . ' applied.');

        return self::SUCCESS;
    }
}
