<?php

namespace SlimApp\Middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Message\ResponseInterface as Response;
use SlimApp\Objects\AbstractSession;



class CookieSessionMiddleware extends AbstractSessionMiddleware
// Session middleware that uses http cookie for storing session data.
{
    protected string $cookie_name = '';


    public function __construct(\Slim\App $app, string $session_object_class, array $ignored_paths=[], ...$other_params)
    // Configure one host-only secure session cookie.
    {
        parent::__construct($app, $session_object_class, $ignored_paths, ...$other_params);
        if (!preg_match("/\A[!#$%&'*+\-.^_`|~0-9A-Za-z]+\z/", $this->cookie_name)) {
            throw new \InvalidArgumentException('invalid cookie name');
        }
    }


    protected function get_session_content(Request $request): string|null
    // Get the content from the cookie.
    {
        return $request->getCookieParams()[$this->cookie_name] ?? NULL;
    }


    protected function set_session_content(Response $response, AbstractSession $session): Response
    // Add the refreshed session as a host-only secure response cookie.
    {
        if ($session->refresh) {
            // omit Domain so an untrusted Host header cannot broaden cookie scope
            $expires = time() + $session->ttl;
            $cookie = sprintf(
                '%s=%s; Expires=%s; Max-Age=%d; Path=/; Secure; HttpOnly; SameSite=Strict',
                $this->cookie_name,
                rawurlencode($session->content_encode()),
                gmdate('D, d M Y H:i:s \G\M\T', $expires),
                $session->ttl
            );
            return $response->withAddedHeader('Set-Cookie', $cookie);
        }

        return $response;
    }

}
