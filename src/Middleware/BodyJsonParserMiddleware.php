<?php

namespace SlimApp\Middleware;

use Psr\Http\Message\ServerRequestInterface as Request;
use Psr\Http\Server\RequestHandlerInterface as RequestHandler;
use Psr\Http\Message\ResponseInterface as Response;
use Psr\Http\Server\MiddlewareInterface;


class BodyJsonParserMiddleware implements MiddlewareInterface
// Global middleware to parse JSON POST data.
{
    public static function create(\Slim\App $app)
    // Create the stateless JSON parser middleware.
    {
        return new static();
    }


    public function process(Request $request, RequestHandler $handler): Response
    // If Content-Type=application/json, convert the body content to JSON object.
    {
        $content_type = strtolower(trim(explode(';', $request->getHeaderLine('Content-Type'), 2)[0]));

        if ($content_type === 'application/json' || str_ends_with($content_type, '+json')) {
            // parse the PSR-7 body so constructed and production requests follow the same path
            $json_data = json_decode((string) $request->getBody(), false);
            if (json_last_error() === JSON_ERROR_NONE) {
                $request = $request->withParsedBody($json_data);
            }
        }

        return $handler->handle($request);
    }
}
