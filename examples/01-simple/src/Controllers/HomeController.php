<?php

declare(strict_types=1);

namespace SlimAppExample\Simple\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Views\Twig;
use SlimApp\Controllers\AbstractController;


class HomeController extends AbstractController
// Render the two public pages used by the basic application example.
{
    public static function routes(App $app): void
    // Map public URLs to controller methods.
    {
        $app->get('/', [static::class, 'homepage']);
        $app->get('/example', [static::class, 'example_page']);
    }


    public function homepage(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Render the landing page using the Twig middleware-provided view.
    {
        $twig = Twig::fromRequest($request);
        return $twig->render($response, 'homepage.twig.html');
    }


    public function example_page(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Pass a small, safe PSR-7 request projection to a second Twig page.
    {
        $twig = Twig::fromRequest($request);
        return $twig->render($response, 'example.twig.html', [
            'values' => ['first', 'second', 'third'],
            'request_method' => $request->getMethod(),
            'request_path' => $request->getUri()->getPath(),
        ]);
    }
}
