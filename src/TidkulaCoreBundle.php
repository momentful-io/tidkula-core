<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

namespace Tidkula\Core;

use InvalidArgumentException;
use LogicException;
use Symfony\Component\Config\Definition\Builder\ArrayNodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeDefinition;
use Symfony\Component\Config\Definition\Builder\NodeParentInterface;
use Symfony\Component\Config\Definition\Configurator\DefinitionConfigurator;
use Symfony\Component\DependencyInjection\ContainerBuilder;
use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpKernel\Bundle\AbstractBundle;

/** @api */
final class TidkulaCoreBundle extends AbstractBundle
{
    public function configure(DefinitionConfigurator $definition): void
    {
        $this->configureRoot($definition->rootNode());
    }

    /**
     * Symfony 7.4 and 8 expose different static root-node types.
     *
     * @template T of NodeParentInterface|null
     * @param NodeDefinition<T> $root
     */
    private function configureRoot(NodeDefinition $root): void
    {
        if (!$root instanceof ArrayNodeDefinition) {
            throw new LogicException('Tidkula configuration requires an array root.');
        }
        $root->children()
            ->scalarNode('database_path')->cannotBeEmpty()
                ->defaultValue('%kernel.project_dir%/var/tidkula.sqlite')->end()
            ->scalarNode('table_prefix')->defaultValue('tidkula_')->end()
            // Validate positivity in Database, after resolving env placeholders.
            // Symfony 7.4 checks integer placeholders using a synthetic zero.
            ->integerNode('busy_timeout_ms')->defaultValue(5000)->end()
            ->arrayNode('search')->addDefaultsIfNotSet()->children()
                ->integerNode('cursor_lifetime_seconds')->defaultValue(900)->end()
                ->integerNode('work_budget')->defaultValue(1000000)->end()
                ->integerNode('probe_rows')->defaultValue(4096)->end()
                ->integerNode('unavailable_retry_after_seconds')->defaultValue(60)->end()
            ->end()->end()
            ->arrayNode('http')->addDefaultsIfNotSet()->children()
                ->floatNode('timeout_seconds')->defaultValue(10)->end()
                ->integerNode('max_response_bytes')->defaultValue(2097152)->end()
            ->end()->end()
            ->arrayNode('diagnostics')->addDefaultsIfNotSet()->children()
                ->booleanNode('error_detail')->defaultTrue()->end()
            ->end()->end()
            ->arrayNode('sync')->addDefaultsIfNotSet()->children()
                ->integerNode('descriptor_refresh_seconds')->defaultValue(259200)->end()
                ->integerNode('max_pages')->defaultValue(100)->end()
                ->floatNode('max_seconds')->defaultValue(60)->end()
                ->integerNode('retry_delay_seconds')->defaultValue(60)->end()
                ->integerNode('max_retry_delay_seconds')->defaultValue(86400)->end()
            ->end()->end()
            ->arrayNode('service')->addDefaultsIfNotSet()->children()
                ->variableNode('name')->defaultValue('Tidkula')->end()
            ->end()->end()
            ->arrayNode('feed')->addDefaultsIfNotSet()->children()
                ->scalarNode('license_uri')->defaultNull()->end()
                ->integerNode('page_size')->defaultValue(100)->end()
                ->integerNode('poll_interval')->min(1)->max(86400)->defaultValue(60)->end()
            ->end()->end()
            ->arrayNode('source_policy')->addDefaultsIfNotSet()->children()
                ->booleanNode('hide_unreachable')->defaultFalse()->end()
                ->variableNode('failure_threshold')->defaultNull()->end()
                ->variableNode('stale_after_seconds')->defaultNull()->end()
            ->end()->end()
            ->arrayNode('expiry')->addDefaultsIfNotSet()->children()
                ->variableNode('expired_payload_retention_days')->defaultValue(0)->end()
                ->arrayNode('keep_publication_ids')->scalarPrototype()->end()->defaultValue([])->end()
                ->arrayNode('keep_publishers')->scalarPrototype()->end()->defaultValue([])->end()
                ->arrayNode('keep_content_types')->scalarPrototype()->end()->defaultValue([])->end()
                ->integerNode('feed_reconciliation_batch')->defaultValue(100)->end()
                ->integerNode('maintenance_batch')->defaultValue(100)->end()
            ->end()->end()
            ->arrayNode('sources')->arrayPrototype()->children()
                ->scalarNode('descriptor')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('publisher')->isRequired()->cannotBeEmpty()->end()
                ->scalarNode('feed_id')->defaultNull()->end()
                ->variableNode('display_name')->defaultNull()->end()
            ->end()->end()->end()
        ->end();
    }

    /** @param array<string, mixed> $config */
    public function loadExtension(array $config, ContainerConfigurator $container, ContainerBuilder $builder): void
    {
        // Check literals after Config has restored env placeholders. Resolved
        // values are checked by the HTTP and validation service constructors.
        $maxResponseBytes = $config['http']['max_response_bytes'];
        if (is_int($maxResponseBytes) && $maxResponseBytes < 2097152) {
            throw new InvalidArgumentException('The HTTP response guard must accept a 2 MiB DATE body.');
        }
        foreach ($config as $key => $value) {
            if (is_array($value) && 'sources' !== $key) {
                foreach ($value as $name => $setting) {
                    $builder->setParameter('tidkula_core.' . $key . '.' . $name, $setting);
                }
            } else {
                $builder->setParameter('tidkula_core.' . $key, $value);
            }
        }
        $container->import($this->getPath() . '/config/services.php');
    }
}
