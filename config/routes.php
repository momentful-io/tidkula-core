<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    // Methods are checked by the adapter so 405 responses have DATE Problem Details and CORS too.
    $routes->add('tidkula_date_service', '/service')->controller(
        ['tidkula_core.controller.discovery', 'descriptorResponse'],
    )
        ->defaults(['_tidkula_discovery' => true]);
    $routes->add('tidkula_date_search', '/search')->controller(['tidkula_core.controller.discovery', 'searchResponse'])
        ->defaults(['_tidkula_discovery' => true]);
    $routes->add('tidkula_date_feed', '/feeds/{epoch}')->controller(
        ['tidkula_core.controller.discovery', 'feedResponse'],
    )
        ->defaults(['_tidkula_discovery' => true]);
};
