<?php

declare(strict_types=1);

namespace SlimApp\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\MiddlewareInterface;
use Psr\Http\Server\RequestHandlerInterface;


class ThrowingMiddleware implements MiddlewareInterface
// Test middleware that fails before route dispatch on one deterministic path.
{
    public function process(ServerRequestInterface $request, RequestHandlerInterface $handler): ResponseInterface
    // Throw before downstream handling so the outer error boundary can be verified.
    {
        if ($request->getUri()->getPath() === '/middleware-error') {
            throw new \RuntimeException('middleware failure');
        }

        return $handler->handle($request);
    }
}
