<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\Console\Style\SymfonyStyle;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\System\SystemApi;

#[AsCommand(name: 'tidkula:setup', description: 'Explicitly create the Core SQLite index and its feed identity.')]
/** @internal */
final class SetupCommand extends Command
{
    public function __construct(private readonly SystemApi $setup, private readonly FeedApi $feed)
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument(
            'public-base-uri',
            InputArgument::REQUIRED,
            'Canonical HTTPS base, for example https://index.example/date',
        );
        $this->addOption(
            'rotate-feed',
            null,
            InputOption::VALUE_NONE,
            'Replace the public feed generation after database restore/replacement.',
        );
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $created = $this->setup->setup($input->getArgument('public-base-uri'));
        if ($input->getOption('rotate-feed')) {
            $this->feed->rotate();
        }
        (new SymfonyStyle($input, $output))->success($input->getOption('rotate-feed')
            ? 'The feed has a new address. Requests to the old one return status 410.'
            : ($created ? 'SQLite index created.'
                : 'SQLite index already set up; feed identity and progress preserved.'));

        return Command::SUCCESS;
    }
}
