<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use RuntimeException;
use Symfony\Component\Clock\ClockInterface;
use Symfony\Component\Console\Attribute\AsCommand;
use Symfony\Component\Console\Command\Command;
use Symfony\Component\Console\Input\InputInterface;
use Symfony\Component\Console\Output\OutputInterface;
use Symfony\Component\HttpClient\MockHttpClient;
use Symfony\Component\HttpClient\Response\MockResponse;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Sync\Projection;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

/** @internal Registered only in APP_ENV=dev. Local allowlisted files; no socket or production HTTP override. */
#[AsCommand(name: 'tidkula:dev:fixtures', description: 'Load the local CCC example into this development index.')]
final class FixtureLoadCommand extends Command
{
    public function __construct(
        private readonly SourceRepository $repository,
        private readonly DatabaseSetup $setup,
        private readonly Documents $documents,
        private readonly Projection $projection,
        private readonly ClockInterface $clock,
    ) {
        parent::__construct();
    }

    protected function execute(InputInterface $input, OutputInterface $output): int
    {
        if (!$this->setup->isInstalled()) {
            $output->writeln('Run tidkula:setup before loading the development fixtures.');

            return Command::FAILURE;
        }
        $directory = DateFixtures::ROOT . '/examples/ccc-events';
        $descriptor = $this->read($directory . '/publisher-service.json');
        $service = $this->documents->descriptorResponse($descriptor);
        $feed = $service->feeds[0]->url;
        $descriptorUri = $service->id . '/service';
        $routes = [$descriptorUri => [$descriptor, 'application/ld+json'],
            $feed => [$this->read($directory . '/feed/initial-1.json'), 'application/json'],
            $feed . '?afterChangeNumber=104' => [$this->read($directory . '/feed/initial-2.json'), 'application/json'],
            $feed . '?afterChangeNumber=108' => [$this->read($directory . '/feed/initial-tail.json'),
                'application/json']];
        $transport = new MockHttpClient(static function (string $method, string $url) use ($routes): MockResponse {
            if ('GET' !== $method || !isset($routes[$url])) {
                throw new RuntimeException('URI is outside the local development fixture allowlist.');
            }
            [$body, $type] = $routes[$url];

            return new MockResponse($body, ['response_headers' => ['Content-Type: ' . $type]]);
        });
        $http = new BoundedHttpClient($transport);
        $sources = new Sources($this->repository, $http, $this->documents, $this->clock);
        $id = $sources->load($descriptorUri, $service->id);
        $sync = new SourceSync($this->repository, $sources, $this->projection, $this->documents, $http, $this->clock);
        $result = $sync->run($id);
        $output->writeln('Local CCC fixtures: ' . $result->outcome->value . '; items=' . $result->items . '.');

        return in_array($result->outcome->value, ['ok', 'waiting'], true) ? Command::SUCCESS : Command::FAILURE;
    }

    private function read(string $path): string
    {
        $bytes = file_get_contents($path);
        if (false === $bytes) {
            throw new RuntimeException('Development fixtures are missing; use the complete Core checkout.');
        }

        return $bytes;
    }
}
