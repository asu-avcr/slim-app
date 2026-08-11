<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Middleware;

use PHPUnit\Framework\TestCase;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use SlimApp\Middleware\BodyJsonParserMiddleware;
use SlimApp\Tests\Support\CapturingRequestHandler;


class BodyJsonParserMiddlewareTest extends TestCase
// Unit tests for JSON request body parsing.
{
    public function test_json_request_body_is_parsed_from_the_psr7_stream(): void
    // Verify JSON with a charset parameter reaches the next handler as an object.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resource')
            ->withHeader('Content-Type', 'application/json; charset=utf-8')
            ->withBody((new StreamFactory())->createStream('{"name":"example","count":2}'));
        $handler = new CapturingRequestHandler();
        $middleware = BodyJsonParserMiddleware::create(AppFactory::create());

        $response = $middleware->process($request, $handler);

        self::assertSame(204, $response->getStatusCode());
        self::assertNotNull($handler->request);
        self::assertEquals((object) [
            'name' => 'example',
            'count' => 2,
        ], $handler->request->getParsedBody());
    }


    public function test_invalid_json_leaves_parsed_body_unset(): void
    // Verify malformed input is passed through without fabricating parsed data.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resource')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{invalid'));
        $handler = new CapturingRequestHandler();
        $middleware = BodyJsonParserMiddleware::create(AppFactory::create());

        $middleware->process($request, $handler);

        self::assertNotNull($handler->request);
        self::assertNull($handler->request->getParsedBody());
    }


    public function test_non_json_request_preserves_existing_parsed_body(): void
    // Verify unrelated media types pass through unchanged.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resource')
            ->withHeader('Content-Type', 'application/x-www-form-urlencoded')
            ->withParsedBody(['name' => 'existing']);
        $handler = new CapturingRequestHandler();
        $middleware = BodyJsonParserMiddleware::create(AppFactory::create());

        $middleware->process($request, $handler);

        self::assertNotNull($handler->request);
        self::assertSame(['name' => 'existing'], $handler->request->getParsedBody());
    }


    public function test_json_prefix_media_type_is_not_treated_as_json(): void
    // Verify lookalike media types cannot trigger an unintended parser path.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resource')
            ->withHeader('Content-Type', 'application/jsonp')
            ->withBody((new StreamFactory())->createStream('{"name":"unexpected"}'));
        $handler = new CapturingRequestHandler();
        $middleware = BodyJsonParserMiddleware::create(AppFactory::create());

        $middleware->process($request, $handler);

        self::assertNotNull($handler->request);
        self::assertNull($handler->request->getParsedBody());
    }


    public function test_structured_json_suffix_is_parsed(): void
    // Verify standards-based application subtypes ending in +json are supported.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/resource')
            ->withHeader('Content-Type', 'application/problem+json')
            ->withBody((new StreamFactory())->createStream('{"title":"example"}'));
        $handler = new CapturingRequestHandler();
        $middleware = BodyJsonParserMiddleware::create(AppFactory::create());

        $middleware->process($request, $handler);

        self::assertNotNull($handler->request);
        self::assertEquals((object) ['title' => 'example'], $handler->request->getParsedBody());
    }
}
