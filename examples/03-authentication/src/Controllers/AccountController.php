<?php

declare(strict_types=1);

namespace SlimAppExample\Authentication\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use Slim\Views\Twig;
use SlimApp\Controllers\AbstractController;
use SlimApp\Objects\AbstractSession;


class AccountController extends AbstractController
// Render authenticated account state selected by the login session hook.
{
    public static function routes(App $app): void
    // Register the authenticated landing path and account page.
    {
        $app->get('/', [static::class, 'root_redirect']);
        $app->get('/account', [static::class, 'account_page']);
    }


    public function root_redirect(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Send an already authenticated root request to the account page.
    {
        return $response->withHeader('Location', '/account')->withStatus(302);
    }


    public function account_page(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Render the safe session projection attached by session middleware.
    {
        $session = $request->getAttribute('session');
        if (!$session instanceof AbstractSession || !is_array($session->value)) {
            throw new \RuntimeException('Authenticated session is missing.');
        }

        $twig = Twig::fromRequest($request);
        return $twig->render($response, 'account.twig.html', [
            'session' => $session->value,
        ]);
    }
}
