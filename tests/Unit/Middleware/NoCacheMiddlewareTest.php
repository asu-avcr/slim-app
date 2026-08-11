<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Middleware;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use SlimApp\Middleware\NoCacheMiddleware;
use SlimApp\Tests\Support\CapturingRequestHandler;


class NoCacheMiddlewareTest extends TestCase
// Unit tests for browser and proxy cache prevention headers.
{
    public function test_response_contains_all_cache_prevention_headers(): void
    // Verify the middleware decorates the downstream response contract.
    {
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/resource');
        $handler = new CapturingRequestHandler();

        $response = (new NoCacheMiddleware())->process($request, $handler);

        self::assertSame(
            'no-store, no-cache, must-revalidate, proxy-revalidate',
            $response->getHeaderLine('Cache-Control')
        );
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
        self::assertSame('0', $response->getHeaderLine('Expires'));
    }
}
