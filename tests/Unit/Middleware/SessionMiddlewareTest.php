<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Middleware;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use SlimApp\Middleware\CookieSessionMiddleware;
use SlimApp\Middleware\HttpAuthSessionMiddleware;
use SlimApp\Objects\AbstractSession;
use SlimApp\Services\ConfigService;
use SlimApp\Tests\Support\CapturingRequestHandler;


class MiddlewareTestSession extends AbstractSession
// Deterministic session implementation for middleware transport tests.
{
    protected const USE_CONFIGURAION = FALSE;


    protected function initialize(?string $session_token, ConfigService $config): void
    // Accept the shared configuration without opening an external store.
    {
    }


    protected function create_token(array $value): string
    // Return a deterministic identifier for tests that create a session.
    {
        return 'created-token';
    }


    public function content_decode(string $session_token): void
    // Record the transported identifier as decoded session content.
    {
        $this->token = $session_token;
        $this->value = ['token' => $session_token];
    }


    public function content_encode(): string
    // Return the current identifier for response transport.
    {
        return $this->token ?? '';
    }
}




class SessionMiddlewareTest extends TestCase
// Unit tests for Authorization and cookie session transports.
{
    private function app_create(bool $refresh = FALSE): App
    // Create an application with isolated session configuration.
    {
        $container = new Container();
        $container->set('config', new ConfigService([
            'application' => [
                'session' => [
                    'autorefresh' => $refresh,
                    'ttl' => 600,
                ],
            ],
        ], NULL));

        return AppFactory::createFromContainer($container);
    }


    public function test_duplicate_authorization_headers_return_bad_request(): void
    // Verify ambiguous credentials are rejected as client input rather than a server error.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/resource')
            ->withHeader('Authorization', ['Bearer first', 'Bearer second']);
        $middleware = HttpAuthSessionMiddleware::create(
            $this->app_create(),
            MiddlewareTestSession::class
        );

        $response = $middleware->process($request, new CapturingRequestHandler());

        self::assertSame(400, $response->getStatusCode());
        self::assertStringContainsString('invalid auth header', (string) $response->getBody());
    }


    public function test_cookie_session_uses_psr7_cookie_params(): void
    // Verify constructed requests do not depend on process-global cookie state.
    {
        $original_cookie = $_COOKIE;
        $_COOKIE['session-id'] = 'global-token';

        try {
            $request = (new ServerRequestFactory())
                ->createServerRequest('GET', '/resource')
                ->withCookieParams(['session-id' => 'request-token']);
            $handler = new CapturingRequestHandler();
            $middleware = CookieSessionMiddleware::create(
                $this->app_create(),
                MiddlewareTestSession::class,
                cookie_name: 'session-id'
            );

            $response = $middleware->process($request, $handler);

            self::assertSame(204, $response->getStatusCode());
            self::assertNotNull($handler->request);
            self::assertSame(
                'request-token',
                $handler->request->getAttribute('session')->value['token']
            );
        } finally {
            $_COOKIE = $original_cookie;
        }
    }


    public function test_refreshed_cookie_is_host_only_and_secure(): void
    // Verify session cookies are emitted on the response without trusting Host.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', 'https://attacker.example/resource')
            ->withCookieParams(['session-id' => 'request-token']);
        $middleware = CookieSessionMiddleware::create(
            $this->app_create(TRUE),
            MiddlewareTestSession::class,
            cookie_name: 'session-id'
        );

        $response = $middleware->process($request, new CapturingRequestHandler());
        $cookie = $response->getHeaderLine('Set-Cookie');

        self::assertStringStartsWith('session-id=request-token;', $cookie);
        self::assertStringContainsString('Max-Age=600', $cookie);
        self::assertStringContainsString('Secure; HttpOnly; SameSite=Strict', $cookie);
        self::assertStringNotContainsString('Domain=', $cookie);
        self::assertStringNotContainsString('attacker.example', $cookie);
    }


    public function test_invalid_cookie_name_is_rejected(): void
    // Verify configuration cannot inject additional Set-Cookie attributes.
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid cookie name');

        CookieSessionMiddleware::create(
            $this->app_create(),
            MiddlewareTestSession::class,
            cookie_name: "session\r\nInjected"
        );
    }


    public function test_unknown_middleware_option_is_rejected(): void
    // Verify option typos cannot create deprecated dynamic properties.
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('unknown session middleware option');

        CookieSessionMiddleware::create(
            $this->app_create(),
            MiddlewareTestSession::class,
            cookie_name: 'session-id',
            cookie_typo: 'value'
        );
    }


    public function test_invalid_session_class_is_rejected_during_setup(): void
    // Verify application misconfiguration fails before request processing.
    {
        $this->expectException(\InvalidArgumentException::class);
        $this->expectExceptionMessage('invalid session class');

        HttpAuthSessionMiddleware::create($this->app_create(), \stdClass::class);
    }
}
