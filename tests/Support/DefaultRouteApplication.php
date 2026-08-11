<?php

declare(strict_types=1);

namespace SlimApp\Tests\Support;

use Slim\App;
use SlimApp\SlimApp;


class DefaultRouteApplication extends SlimApp
// Minimal application retaining the base class default route.
{
    const CONFIG_FILE = [
        'application' => [
            'debug' => FALSE,
        ],
    ];
    const CONFIG_SCHEMA = NULL;


    protected function setup_error_handler(App $app)
    // Convert route errors to responses without writing them to stderr.
    {
        $app->addErrorMiddleware(FALSE, FALSE, FALSE);
    }
}
