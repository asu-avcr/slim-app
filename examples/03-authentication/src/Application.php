<?php

declare(strict_types=1);

namespace SlimAppExample\Authentication;

use Slim\App;
use SlimApp\Middleware\AuthCookieSessionMiddleware;
use SlimApp\Middleware\NoCacheMiddleware;
use SlimApp\Objects\MemcachedSession;
use SlimApp\SlimApp;
use SlimAppExample\Authentication\Controllers\AccountController;
use SlimAppExample\Authentication\Controllers\LoginController;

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
require_once __DIR__ . '/Controllers/LoginController.php';
require_once __DIR__ . '/Controllers/AccountController.php';


class Application extends SlimApp
// Assemble an interactive password-plus-TOTP login backed by server-side sessions.
{
    const CONFIG_FILE = __DIR__ . '/../conf/config.yaml';
    const CONFIG_SCHEMA = __DIR__ . '/schemas/config.json';
    const TWIG_TEMPLATES_DIR = __DIR__ . '/../templates';


    protected function middleware(App $app): void
    // Protect account routes with a secure cookie carrying a Memcached session identifier.
    {
        // The login path receives an empty session so it can establish authenticated state.
        $app->add(AuthCookieSessionMiddleware::create(
            $app,
            MemcachedSession::class,
            ['/login'],
            cookie_name: 'slimapp-example-auth',
            redirect_path: '/login'
        ));

        // Authentication responses must not be retained by browsers or intermediary caches.
        $app->add(NoCacheMiddleware::create($app));
    }


    protected function routes(App $app): void
    // Register the public login flow and the session-protected account page.
    {
        LoginController::routes($app);
        AccountController::routes($app);
    }
}
