<?php

declare(strict_types=1);

use ApiToMcp\Controller\ProtectedResourceMetadataController;
use Symfony\Component\Routing\Loader\Configurator\RoutingConfigurator;

return static function (RoutingConfigurator $routes): void {
    $routes->import(ProtectedResourceMetadataController::class, 'attribute');
};
