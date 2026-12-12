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
use Symfony\Component\Console\Input\InputArgument;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Throwable;
use Tidkula\Core\Api\Exception\CoreException;
use Tidkula\Core\Api\Source\Diagnostics;
use Tidkula\Core\Api\Source\SourceApi;

#[AsCommand(
    name: 'tidkula:sync',
    description: 'Retrieve eligible sources to their terminal page or the configured run budget.',
)]
/** @internal */
final class SyncCommand extends Command
{
    public function __construct(private readonly SourceApi $sources, private readonly ClockInterface $clock = new Clock())
    {
        parent::__construct();
    }

    protected function configure(): void
    {
        $this->addArgument('source-id', InputArgument::OPTIONAL, 'One registered source ID; defaults to all sources.');
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        $selected = $input->getArgument('source-id');
        if (null !== $selected && (!is_string($selected) || !ctype_digit($selected) || (int) $selected < 1)) {
            throw new InvalidArgumentException('source-id must be a positive integer.');
        }
        $ids = null === $selected ? array_column($this->sources->status(), 'id') : [(int) $selected];
        $exit = self::SUCCESS;
        foreach ($ids as $id) {
            try {
                $sync = $this->sources->sync((int) $id);
                $result = ['outcome' => $sync->outcome->value, 'pages' => $sync->pages, 'items' => $sync->items,
                    'error' => $sync->error, 'last_error_detail' => $sync->diagnostics->detail,
                    'last_error_debug' => $sync->diagnostics->debug];
            } catch (Throwable $error) {
                $diagnostics = $error instanceof CoreException ? $error->diagnostics : new Diagnostics();
                $cause = $error instanceof CoreException ? ($error->getPrevious() ?? $error) : $error;
                $result = ['outcome' => 'error', 'error' => 'internal-error', 'exception' => $cause::class,
                    'last_error_detail' => $diagnostics->detail, 'last_error_debug' => $diagnostics->debug];
            }
            $time = $this->clock->now()->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d\TH:i:s\Z');
            $output->writeln(json_encode(['time' => $time, 'source' => (int) $id] + $result, JSON_THROW_ON_ERROR));
            if ('error' === $result['outcome']) {
                $exit = self::FAILURE;
            }
        }

        return $exit;
    }
}
