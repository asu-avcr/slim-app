<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Middleware;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use SlimApp\Middleware\IPRangeMiddleware;
use SlimApp\Services\ConfigService;
use SlimApp\Tests\Support\CapturingRequestHandler;


class IPRangeMiddlewareTest extends TestCase
// unit tests for direct-client and trusted-proxy IP authorization boundaries.
{
    private function middleware_create(array $application): IPRangeMiddleware
    // create middleware with isolated application configuration.
    {
        $container = new Container();
        $container->set('config', new ConfigService(['application' => $application], NULL));
        return IPRangeMiddleware::create(AppFactory::createFromContainer($container));
    }


    private function request_create(string $remote_address): ServerRequestInterface
    // create a request whose immediate network peer is explicit and independent of globals.
    {
        return (new ServerRequestFactory())->createServerRequest('GET', '/protected', [
            'REMOTE_ADDR' => $remote_address,
            'SERVER_ADDR' => $remote_address,
        ]);
    }


    public function test_equal_server_and_remote_addresses_receive_no_implicit_access(): void
    // verify a local reverse-proxy connection cannot bypass the client allow-list.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['192.0.2.0/24'],
        ]);
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($this->request_create('127.0.0.1'), $handler);

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_direct_allowed_client_reaches_handler(): void
    // verify an exact direct peer can be explicitly authorized.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['192.0.2.25'],
        ]);
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($this->request_create('192.0.2.25'), $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertNotNull($handler->request);
    }


    public function test_trusted_proxy_can_report_allowed_client(): void
    // verify configured forwarding metadata is used only across an explicit trust boundary.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['203.0.113.0/24'],
            'trusted_proxies' => ['127.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', '203.0.113.44');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertNotNull($handler->request);
    }


    public function test_untrusted_peer_cannot_spoof_allowed_forwarded_address(): void
    // verify an attacker-controlled forwarding header is ignored for a direct request.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['203.0.113.44'],
            'trusted_proxies' => ['127.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('198.51.100.20')
            ->withHeader('X-Forwarded-For', '203.0.113.44');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_proxy_chain_stops_at_first_untrusted_address(): void
    // verify spoofed addresses left of the originating client cannot affect authorization.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['192.0.2.10'],
            'trusted_proxies' => ['127.0.0.0/8', '10.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', '192.0.2.10, 198.51.100.20');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(403, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_proxy_chain_discards_each_trusted_hop(): void
    // verify multiple trusted proxy hops resolve to their originating allowed client.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['203.0.113.44'],
            'trusted_proxies' => ['127.0.0.0/8', '10.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', '203.0.113.44, 10.20.30.40');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertNotNull($handler->request);
    }


    public function test_forwarded_header_is_ignored_until_explicitly_enabled(): void
    // verify trusting a proxy address alone does not activate client-controlled metadata.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['203.0.113.44'],
            'trusted_proxies' => ['127.0.0.0/8'],
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', '203.0.113.44');

        $response = $middleware->process($request, new CapturingRequestHandler());

        self::assertSame(403, $response->getStatusCode());
    }


    public function test_malformed_forwarded_chain_from_trusted_proxy_is_rejected(): void
    // verify ambiguous trusted forwarding metadata cannot fall back to a proxy identity.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['127.0.0.1'],
            'trusted_proxies' => ['127.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', 'unknown, 203.0.113.44');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(400, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_multiple_forwarded_fields_from_trusted_proxy_are_rejected(): void
    // verify multiple field instances cannot create an ambiguous proxy chain.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['203.0.113.44'],
            'trusted_proxies' => ['127.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')
            ->withHeader('X-Forwarded-For', ['203.0.113.44', '198.51.100.20']);
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(400, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_forwarded_chain_over_hop_limit_is_rejected(): void
    // verify proxy metadata has a bounded parsing and trust-walk cost.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['10.0.0.1'],
            'trusted_proxies' => ['127.0.0.0/8', '10.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request_create('127.0.0.1')->withHeader(
            'X-Forwarded-For',
            implode(', ', array_fill(0, 33, '10.0.0.1'))
        );
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(400, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_ipv6_client_can_be_allowed_by_cidr(): void
    // verify the same allow-list contract supports IPv6 clients.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['2001:db8::/32'],
        ]);

        $response = $middleware->process(
            $this->request_create('2001:db8::1234'),
            new CapturingRequestHandler()
        );

        self::assertSame(204, $response->getStatusCode());
    }


    public function test_wildcard_and_hostname_rules_are_rejected(): void
    // verify authorization rules cannot silently expand through DNS or wildcard policy.
    {
        foreach (['*', 'internal.example'] as $invalid_rule) {
            try {
                $this->middleware_create([
                    'allowed_hosts' => [$invalid_rule],
                ]);
                self::fail("Rule $invalid_rule was accepted");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('application.allowed_hosts', $e->getMessage());
            }
        }
    }


    public function test_missing_remote_address_fails_closed(): void
    // verify an incomplete server environment cannot reach the downstream handler.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['192.0.2.25'],
        ]);
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/protected');
        $handler = new CapturingRequestHandler();

        $response = $middleware->process($request, $handler);

        self::assertSame(500, $response->getStatusCode());
        self::assertNull($handler->request);
    }


    public function test_allowed_request_preserves_downstream_exceptions(): void
    // verify authorization does not misclassify an application exception as forwarding input.
    {
        $middleware = $this->middleware_create([
            'allowed_hosts' => ['192.0.2.25'],
        ]);
        $handler = new class implements RequestHandlerInterface {
            public function handle(ServerRequestInterface $request): ResponseInterface
            // throw the downstream exception that middleware must leave to Slim's error boundary.
            {
                throw new \DomainException('downstream failure');
            }
        };

        $this->expectException(\DomainException::class);
        $this->expectExceptionMessage('downstream failure');

        $middleware->process($this->request_create('192.0.2.25'), $handler);
    }
}
