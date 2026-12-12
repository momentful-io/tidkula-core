<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core\Tests\Support;

use Symfony\Bundle\FrameworkBundle\FrameworkBundle;
use Symfony\Component\Clock\MockClock;
use Symfony\Component\Config\Loader\LoaderInterface;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\ContainerInterface;
use Symfony\Component\DependencyInjection\Reference;
use Symfony\Component\HttpKernel\Kernel;
use Tidkula\Core\TidkulaCoreBundle;

final class CoreKernel extends Kernel
{
    /** @param array<string, mixed> $configuration */
    public function __construct(
        private readonly string $directory,
        private readonly array $configuration = [],
        private readonly ?string $fixtureBase = null,
        bool $debug = true,
        string $environment = 'test',
    ) {
        parent::__construct($environment, $debug);
    }

    public function registerBundles(): iterable
    {
        yield new FrameworkBundle();
        yield new TidkulaCoreBundle();
    }

    public function registerContainerConfiguration(LoaderInterface $loader): void
    {
        $loader->load(function (ContainerBuilder $container): void {
            $container->loadFromExtension('framework', ['test' => true, 'secret' => 'core-test-only',
                'router' => ['resource' => __DIR__ . '/routes.php', 'type' => 'php']]);
            $container->loadFromExtension('tidkula_core', ['database_path' => $this->directory . '/index.sqlite'] + $this->configuration);
            $container->register(ClockConsumer::class)->setAutowired(true)->setPublic(true);
            if ('dev' === $this->environment) {
                $container->register('test.fixture_loader', FixtureLoadCommand::class)->setArguments([
                    new Reference('tidkula_core.source_repository'),
                    new Reference('tidkula_core.setup'),
                    new Reference('tidkula_core.documents'),
                    new Reference('tidkula_core.projection'),
                    new Reference('clock'),
                ])->addTag('console.command', ['command' => 'tidkula:dev:fixtures']);
            }
            if (null !== $this->fixtureBase) {
                $container->register('tidkula_core.http_client', LoopbackClient::class)->setArguments([$this->fixtureBase]);
                $container->register('clock', MockClock::class)->setArguments(['2026-12-06T12:00:00Z']);
            }
        });
    }

    public function getProjectDir(): string
    {
        return $this->directory;
    }

    public function testContainer(): ContainerInterface
    {
        $container = parent::getContainer();
        $test = $container->has('test.service_container') ? $container->get('test.service_container') : null;
        return $test instanceof ContainerInterface ? $test : $container;
    }

    public function getCacheDir(): string
    {
        return $this->directory . '/cache';
    }

    public function getLogDir(): string
    {
        return $this->directory . '/log';
    }
}
