<?php

declare(strict_types=1);

namespace SlimAppExample\RestApi;

use Slim\App;
use SlimApp\Middleware\BodyJsonParserMiddleware;
use SlimApp\Middleware\NoCacheMiddleware;
use SlimApp\SlimApp;
use SlimAppExample\RestApi\Controllers\WidgetController;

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

// Explicit includes keep the example portable without adding its namespace to composer.json.
require_once __DIR__ . '/Objects/Widget.php';
require_once __DIR__ . '/Controllers/WidgetController.php';


class Application extends SlimApp
// Assemble a JSON-only API with parser, cache-control, routes, and validated configuration.
{
    const CONFIG_FILE = __DIR__ . '/../conf/config.yaml';
    const CONFIG_SCHEMA = __DIR__ . '/schemas/config.json';


    protected function middleware(App $app): void
    // Add request parsing and response cache policy for every API endpoint.
    {
        $app->add(BodyJsonParserMiddleware::create($app));
        $app->add(NoCacheMiddleware::create($app));
    }


    protected function routes(App $app): void
    // Delegate the complete API surface to its controller.
    {
        WidgetController::routes($app);
    }
}
