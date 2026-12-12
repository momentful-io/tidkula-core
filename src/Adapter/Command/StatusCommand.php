<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Domain\Protocol\Responses;

#[AsCommand(
    name: 'tidkula:status',
    description: 'Show durable source progress, completion, failures and retry scheduling.',
)]
/** @internal */
final class StatusCommand extends Command
{
    public function __construct(
        private readonly SourceApi $sources,
        private readonly bool $errorDetail = true,
        private readonly bool $debug = false,
        private readonly Responses $responses = new Responses(),
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $output->writeln($this->responses->sources($this->sources->status(), $this->errorDetail, $this->debug));

        return self::SUCCESS;
    }
}
