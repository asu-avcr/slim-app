<?php

declare(strict_types=1);

namespace SlimAppExample\Simple;

use Slim\App;
use SlimApp\SlimApp;
use SlimAppExample\Simple\Controllers\HomeController;

// Load dependencies after copying the example, or from this repository when run in place.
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

// This small example uses an explicit include instead of application PSR-4 configuration.
require_once __DIR__ . '/Controllers/HomeController.php';


class Application extends SlimApp
// Assemble a basic Slim application with configuration, Twig views, and one controller.
{
    const CONFIG_FILE = __DIR__ . '/../conf/config.yaml';
    const TWIG_TEMPLATES_DIR = __DIR__ . '/views';


    protected function routes(App $app): void
    // Register every route owned by the example controller.
    {
        HomeController::routes($app);
    }
}
