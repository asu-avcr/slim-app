<?php

declare(strict_types=1);

namespace SlimApp\Tests\Support;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Http\Server\RequestHandlerInterface;
use Slim\Psr7\Response;


class CapturingRequestHandler implements RequestHandlerInterface
// Request handler test double that records the request passed through middleware.
{
    public ?ServerRequestInterface $request = NULL;


    public function handle(ServerRequestInterface $request): ResponseInterface
    // Record the handled request and return a successful empty response.
    {
        $this->request = $request;
        return new Response(204);
    }
}
