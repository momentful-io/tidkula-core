<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

use Symfony\Component\DependencyInjection\Loader\Configurator\ContainerConfigurator;
use Symfony\Component\HttpClient\HttpClient;
use Symfony\Component\HttpClient\NoPrivateNetworkHttpClient;
use Symfony\Contracts\HttpClient\HttpClientInterface;
use Tidkula\Core\Adapter\Command\MaintenanceCommand;
use Tidkula\Core\Adapter\Command\SearchIndexCommand;
use Tidkula\Core\Adapter\Command\SetupCommand;
use Tidkula\Core\Adapter\Command\SourceActionCommand;
use Tidkula\Core\Adapter\Command\SourceLoadCommand;
use Tidkula\Core\Adapter\Command\StatusCommand;
use Tidkula\Core\Adapter\Command\SyncCommand;
use Tidkula\Core\Adapter\Controller\DiscoveryController;
use Tidkula\Core\Adapter\EventListener\DiscoverySubscriber;
use Tidkula\Core\Api\Browse\BrowseApi;
use Tidkula\Core\Api\Core;
use Tidkula\Core\Api\Feed\FeedApi;
use Tidkula\Core\Api\Search\SearchApi;
use Tidkula\Core\Api\Source\SourceApi;
use Tidkula\Core\Api\System\SystemApi;
use Tidkula\Core\Domain\CoreService;
use Tidkula\Core\Domain\Export\Feed;
use Tidkula\Core\Domain\Export\FeedSettings;
use Tidkula\Core\Domain\Export\ServiceSettings;
use Tidkula\Core\Domain\Protocol\CanonicalJson;
use Tidkula\Core\Domain\Protocol\Documents;
use Tidkula\Core\Domain\Protocol\Originals;
use Tidkula\Core\Domain\Protocol\Responses;
use Tidkula\Core\Domain\Protocol\WireValidator;
use Tidkula\Core\Domain\Search\Browse;
use Tidkula\Core\Domain\Search\Search;
use Tidkula\Core\Domain\Search\SearchCursor;
use Tidkula\Core\Domain\Sync\Projection;
use Tidkula\Core\Domain\Sync\SourcePolicy;
use Tidkula\Core\Domain\Sync\Sources;
use Tidkula\Core\Domain\Sync\SourceService;
use Tidkula\Core\Domain\Sync\SourceSync;
use Tidkula\Core\Domain\System\Maintenance;
use Tidkula\Core\Domain\System\Retention;
use Tidkula\Core\Domain\System\SystemService;
use Tidkula\Core\Infrastructure\HttpClient\BoundedHttpClient;
use Tidkula\Core\Infrastructure\Persistence\BrowseRepository;
use Tidkula\Core\Infrastructure\Persistence\Database;
use Tidkula\Core\Infrastructure\Persistence\DatabaseSetup;
use Tidkula\Core\Infrastructure\Persistence\FeedRepository;
use Tidkula\Core\Infrastructure\Persistence\MaintenanceRepository;
use Tidkula\Core\Infrastructure\Persistence\PublicationRepository;
use Tidkula\Core\Infrastructure\Persistence\ReadSelection;
use Tidkula\Core\Infrastructure\Persistence\SearchRepository;
use Tidkula\Core\Infrastructure\Persistence\SourceRepository;

use function Symfony\Component\DependencyInjection\Loader\Configurator\param;
use function Symfony\Component\DependencyInjection\Loader\Configurator\service;

return static function (ContainerConfigurator $container): void {
    $services = $container->services()->defaults()->private()->autowire(false)->autoconfigure(false);
    $services->set('tidkula_core.database', Database::class)->args([
        param('tidkula_core.database_path'),
        param('tidkula_core.table_prefix'),
        param('tidkula_core.busy_timeout_ms'),
    ]);
    $services->set('tidkula_core.setup', DatabaseSetup::class)->args([service('tidkula_core.database')]);
    $services->set('tidkula_core.canonical', CanonicalJson::class);
    $services->set('tidkula_core.validator', WireValidator::class)->args([
        service('tidkula_core.canonical'),
        param('tidkula_core.http.max_response_bytes'),
    ]);
    $services->set('tidkula_core.originals', Originals::class)->args([service('tidkula_core.canonical')]);
    $services->set('tidkula_core.documents', Documents::class)->args([
        service('tidkula_core.validator'),
        service('tidkula_core.originals'),
    ]);
    $services->set('tidkula_core.responses', Responses::class)->args([service('tidkula_core.canonical')]);
    $services->set('tidkula_core.transport', HttpClientInterface::class)->factory([HttpClient::class, 'create']);
    $services->set('tidkula_core.http_client', NoPrivateNetworkHttpClient::class)
        ->args([
            service('tidkula_core.transport'),
            BoundedHttpClient::BLOCKED_SUBNETS,
        ])->tag(
            'kernel.reset',
            ['method' => 'reset'],
        );
    $services->set('tidkula_core.http', BoundedHttpClient::class)->args([
        service('tidkula_core.http_client'),
        param('tidkula_core.http.timeout_seconds'),
        param('tidkula_core.http.max_response_bytes'),
    ]);
    $services->set('tidkula_core.publications', PublicationRepository::class)->args([service('tidkula_core.database')]);
    $services->set('tidkula_core.source_policy', SourcePolicy::class)->args([
        param('tidkula_core.source_policy.hide_unreachable'),
        param('tidkula_core.source_policy.failure_threshold'),
        param('tidkula_core.source_policy.stale_after_seconds'),
    ]);
    $services->set('tidkula_core.service_settings', ServiceSettings::class)
        ->args([param('tidkula_core.service.name')]);
    $services->set('tidkula_core.feed_settings', FeedSettings::class)->args([
        param('tidkula_core.feed.license_uri'),
        param('tidkula_core.feed.page_size'),
        param('tidkula_core.feed.poll_interval'),
    ]);
    $services->set('tidkula_core.retention', Retention::class)->args([
        param('tidkula_core.expiry.expired_payload_retention_days'),
        param('tidkula_core.expiry.keep_publication_ids'),
        param('tidkula_core.expiry.keep_publishers'),
        param('tidkula_core.expiry.keep_content_types'),
    ]);
    $services->set('tidkula_core.source_repository', SourceRepository::class)->args([
        service('tidkula_core.database'),
        service('tidkula_core.publications'),
        service('tidkula_core.source_policy'),
        param('tidkula_core.expiry.maintenance_batch'),
    ]);
    $services->set('tidkula_core.projection', Projection::class);
    $services->set('tidkula_core.sources', Sources::class)->args([
        service('tidkula_core.source_repository'),
        service('tidkula_core.http'),
        service('tidkula_core.documents'),
        service('clock'),
    ]);
    $services->set('tidkula_core.sync', SourceSync::class)->args([
        service('tidkula_core.source_repository'),
        service('tidkula_core.sources'),
        service('tidkula_core.projection'),
        service('tidkula_core.documents'),
        service('tidkula_core.http'),
        service('clock'),
        param('tidkula_core.sync.max_pages'),
        param('tidkula_core.sync.max_seconds'),
        param('tidkula_core.sync.retry_delay_seconds'),
        param('tidkula_core.sync.max_retry_delay_seconds'),
        null,
        param('tidkula_core.diagnostics.error_detail'),
        '%kernel.debug%',
        param('tidkula_core.sync.descriptor_refresh_seconds'),
    ]);
    $services->set('tidkula_core.read_selection', ReadSelection::class)->args([service('tidkula_core.database')]);
    $services->set('tidkula_core.search_repository', SearchRepository::class)->args([
        service('tidkula_core.database'),
        service('tidkula_core.setup'),
        param('tidkula_core.search.work_budget'),
        param('tidkula_core.search.probe_rows'),
        service('tidkula_core.read_selection'),
    ]);
    $services->set('tidkula_core.cursor', SearchCursor::class)->args([
        '%kernel.secret%',
        param('tidkula_core.search.cursor_lifetime_seconds'),
    ]);
    $services->set('tidkula_core.search', Search::class)->args([
        service('tidkula_core.search_repository'),
        service('clock'),
        service('tidkula_core.cursor'),
        service('tidkula_core.originals'),
        service('tidkula_core.responses'),
        service('logger'),
    ]);
    $services->set('tidkula_core.feed_repository', FeedRepository::class)->args([
        service('tidkula_core.database'),
        service('tidkula_core.setup'),
    ]);
    $services->set('tidkula_core.maintenance_repository', MaintenanceRepository::class)->args([
        service('tidkula_core.database'),
        service('tidkula_core.publications'),
        service('tidkula_core.source_repository'),
    ]);
    $services->set('tidkula_core.feed', Feed::class)->args([
        service('tidkula_core.feed_repository'),
        service('tidkula_core.maintenance_repository'),
        service('clock'),
        service('tidkula_core.feed_settings'),
        param('tidkula_core.expiry.feed_reconciliation_batch'),
        service('tidkula_core.originals'),
        service('tidkula_core.responses'),
        service('tidkula_core.service_settings'),
    ]);
    $services->set('tidkula_core.maintenance', Maintenance::class)->args([
        service('tidkula_core.maintenance_repository'),
        service('clock'),
        service('tidkula_core.retention'),
        param('tidkula_core.expiry.maintenance_batch'),
    ]);
    $services->set('tidkula_core.command.maintenance', MaintenanceCommand::class)->args([
        service('tidkula_core.system_api'), service('clock'),
    ])
        ->tag('console.command', ['command' => 'tidkula:maintenance']);
    $services->set('tidkula_core.source_api', SourceService::class)->args([
        service('tidkula_core.sources'),
        service('tidkula_core.sync'),
        service('tidkula_core.source_repository'),
        param('tidkula_core.diagnostics.error_detail'),
        '%kernel.debug%',
        param('tidkula_core.sources'),
    ]);
    $services->set('tidkula_core.system_api', SystemService::class)->args([
        service('tidkula_core.setup'),
        service('tidkula_core.maintenance'),
    ]);
    $services->alias('tidkula_core.search_api', 'tidkula_core.search');
    $services->alias('tidkula_core.feed_api', 'tidkula_core.feed');
    $services->set('tidkula_core.browse_repository', BrowseRepository::class)->args([
        service('tidkula_core.database'), param('tidkula_core.sources'), param('tidkula_core.search.probe_rows'), service('tidkula_core.read_selection'),
    ]);
    $services->set('tidkula_core.browse_api', Browse::class)->args([
        service('tidkula_core.browse_repository'), service('tidkula_core.search_repository'), service('clock'), service('logger'),
    ]);
    $services->alias(BrowseApi::class, 'tidkula_core.browse_api')->public();
    $services->set('tidkula_core.api', CoreService::class)->args([
        service('tidkula_core.source_api'),
        service('tidkula_core.search_api'),
        service('tidkula_core.feed_api'),
        service('tidkula_core.system_api'),
        service('tidkula_core.browse_api'),
    ]);
    $services->alias(Core::class, 'tidkula_core.api')->public();
    $services->alias(SourceApi::class, 'tidkula_core.source_api')->public();
    $services->alias(SearchApi::class, 'tidkula_core.search_api')->public();
    $services->alias(FeedApi::class, 'tidkula_core.feed_api')->public();
    $services->alias(SystemApi::class, 'tidkula_core.system_api')->public();
    $services->set('tidkula_core.controller.discovery', DiscoveryController::class)->args([
        service('tidkula_core.search_api'),
        service('tidkula_core.feed_api'),
        service('tidkula_core.responses'),
        service('tidkula_core.canonical'),
        service('logger'),
    ])->tag(
        'controller.service_arguments',
    );
    $services->set('tidkula_core.discovery_headers', DiscoverySubscriber::class)->args([
        service('logger'),
        param('tidkula_core.search.unavailable_retry_after_seconds'),
    ])->tag('kernel.event_subscriber');
    $services->set('tidkula_core.command.setup', SetupCommand::class)->args([
        service('tidkula_core.system_api'),
        service('tidkula_core.feed_api'),
    ])
        ->tag('console.command', ['command' => 'tidkula:setup']);
    $services->set('tidkula_core.command.search_index', SearchIndexCommand::class)->args([service(
        'tidkula_core.system_api',
    )])
        ->tag('console.command', ['command' => 'tidkula:search-index']);
    $services->set('tidkula_core.command.source_load', SourceLoadCommand::class)->args([
        service('tidkula_core.source_api'),
        param('tidkula_core.sources'),
        param('tidkula_core.diagnostics.error_detail'),
    ])
        ->tag('console.command', ['command' => 'tidkula:source:load']);
    $services->set('tidkula_core.command.sync', SyncCommand::class)->args([service('tidkula_core.source_api'), service('clock')])
        ->tag('console.command', ['command' => 'tidkula:sync']);
    $services->set('tidkula_core.command.status', StatusCommand::class)->args([
        service('tidkula_core.source_api'),
        param('tidkula_core.diagnostics.error_detail'),
        '%kernel.debug%',
        service('tidkula_core.responses'),
    ])
        ->tag('console.command', ['command' => 'tidkula:status']);
    foreach (['remove', 'rebuild'] as $action) {
        $services->set('tidkula_core.command.source_' . $action, SourceActionCommand::class)
            ->args([
                service('tidkula_core.source_api'),
                $action,
            ])
            ->tag('console.command', ['command' => 'tidkula:source:' . $action]);
    }
    // Private type aliases are for internal wiring/test access, not an application API.
    foreach ([
        Database::class => 'database',
        DatabaseSetup::class => 'setup',
        WireValidator::class => 'validator',
        CanonicalJson::class => 'canonical',
        Search::class => 'search',
        Sources::class => 'sources',
        SourceSync::class => 'sync',
        PublicationRepository::class => 'publications',
        SearchRepository::class => 'search_repository',
        SourceRepository::class => 'source_repository',
    ] as $type => $id) {
        $services->alias($type, 'tidkula_core.' . $id);
    }
};
