<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Adapter\Command;

use DateTimeZone;
use InvalidArgumentException;
use Symfony\Component\Clock\Clock;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Input\InputOption;
use Symfony\Component\Console\Output\OutputInterface;
use Tidkula\Core\Api\System\CleanupPosition;
use Tidkula\Core\Api\System\SystemApi;

#[AsCommand(name: 'tidkula:maintenance', description: 'Run one bounded local visibility/expired-payload cleanup step.')]
/** @internal */
final class MaintenanceCommand extends Command
{
    public function __construct(private readonly SystemApi $core, private readonly ClockInterface $clock = new Clock())
    {
        parent::__construct();
    }
    protected function configure(): void
    {
        $this->addOption(
            'after-expiry',
            null,
            InputOption::VALUE_REQUIRED,
            'Resume at the returned stored UTC deadline.',
        );
        $this->addOption(
            'after-id',
            null,
            InputOption::VALUE_REQUIRED,
            'Resume after the returned publication row ID.',
        );
    }
    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $expiry = $input->getOption('after-expiry');
        $id = $input->getOption('after-id');
        if ((null === $expiry) !== (null === $id) || (null !== $id && (!ctype_digit($id) || (int) $id < 1))) {
            throw new InvalidArgumentException('Use both --after-expiry and a positive --after-id.');
        }
        $result = $this->core->maintain(null === $expiry ? null : new CleanupPosition($expiry, (int) $id));
        $time = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
        $output->writeln(sprintf(
            'time=%s reconciled=%d examined=%d purged=%d more=%s',
            $time,
            $result->reconciled,
            $result->examined,
            $result->purged,
            $result->more ? 'yes' : 'no',
        ));
        if (null !== $result->next) {
            $output->writeln(
                'time=' . $time . ' Continue: --after-expiry=' . $result->next->expiresAt . ' --after-id=' . $result->next->id,
            );
        }
        return Command::SUCCESS;
    }
}
