<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\System\SystemApi;

#[AsCommand(
    name: 'tidkula:search-index',
    description: 'Integrity-check the text index against originals, optionally rebuilding it first.',
)]
/** @internal */
final class SearchIndexCommand extends Command
{
    public function __construct(private readonly SystemApi $setup)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addOption(
            'rebuild',
            null,
            InputOption::VALUE_NONE,
            'Rebuild from retained search_text before checking (explicit maintenance, potentially expensive).',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        try {
            $this->setup->checkSearchIndex((bool) $input->getOption('rebuild'));
        } catch (CoreException $error) {
            throw $error->getPrevious() ?? $error;
        }
        $output->writeln('Search text index integrity check passed.');
        return Command::SUCCESS;
    }
}
