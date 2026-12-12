<?php

declare(strict_types=1);

// SPDX-License-Identifier: MPL-2.0

use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import(__DIR__ . '/../../config/routes.php')->prefix('/date');
};
