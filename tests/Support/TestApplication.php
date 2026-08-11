<?php

declare(strict_types=1);

namespace SlimApp\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use SlimApp\Middleware\BodyJsonParserMiddleware;
use SlimApp\Middleware\NoCacheMiddleware;
use SlimApp\SlimApp;


class TestApplication extends SlimApp
// Minimal application used to verify the complete in-process Slim request path.
{
    const CONFIG_FILE = [
        'application' => [
            'debug' => FALSE,
        ],
    ];
    const CONFIG_SCHEMA = NULL;


    protected function setup_error_handler(App $app)
    // Convert expected test exceptions to responses without writing them to stderr.
    {
        $app->addErrorMiddleware(FALSE, FALSE, FALSE);
    }


    protected function routes(App $app)
    // Register deterministic routes used by integration tests.
    {
        $app->get('/', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ): ResponseInterface
        // Return a minimal response through the application layer.
        {
            $response->getBody()->write('OK');
            return $response;
        });

        $app->post('/echo', function (
            ServerRequestInterface $request,
            ResponseInterface $response
        ): ResponseInterface
        // Echo the parsed request data as JSON.
        {
            $response->getBody()->write(json_encode($request->getParsedBody(), JSON_THROW_ON_ERROR));
            return $response->withHeader('Content-Type', 'application/json');
        });
    }


    protected function middleware(App $app)
    // Register representative application middleware for integration tests.
    {
        $app->add(BodyJsonParserMiddleware::create($app));
        $app->add(NoCacheMiddleware::create($app));
        $app->add(new ThrowingMiddleware());
    }
}
