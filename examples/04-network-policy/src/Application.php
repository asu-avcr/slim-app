<?php

declare(strict_types=1);

namespace SlimAppExample\NetworkPolicy;

use Slim\App;
use SlimApp\Middleware\IPRangeMiddleware;
use SlimApp\Middleware\NoCacheMiddleware;
use SlimApp\SlimApp;
use SlimAppExample\NetworkPolicy\Controllers\NetworkController;

// Load dependencies from a copied project first, then from this repository.
$autoload_paths = [
    __DIR__ . '/../vendor/autoload.php',
    __DIR__ . '/../../../vendor/autoload.php',
];
foreach ($autoload_paths as $autoload_path) {
    if (is_file($autoload_path)) {
        require_once $autoload_path;
        break;
    }
}
if (!class_exists(SlimApp::class)) {
    throw new \RuntimeException('Composer dependencies are missing; run composer install.');
}

// Explicit includes keep this example independent of application Composer configuration.
require_once __DIR__ . '/Controllers/NetworkController.php';


class Application extends SlimApp
// Assemble client-IP authorization, cache policy, routes, and the outer error boundary.
{
    const CONFIG_FILE = __DIR__ . '/../conf/config.yaml';
    const CONFIG_SCHEMA = __DIR__ . '/schemas/config.json';


    protected function middleware(App $app): void
    // Authorize the resolved client before a controller handles the request.
    {
        // Slim runs middleware last-in, first-out, so this inner layer decides access first.
        $app->add(IPRangeMiddleware::create($app));

        // Allowed and policy-rejection responses must not be stored by intermediary caches.
        $app->add(NoCacheMiddleware::create($app));
    }


    protected function routes(App $app): void
    // Register the protected policy status and intentional error-demonstration routes.
    {
        NetworkController::routes($app);
    }
}
