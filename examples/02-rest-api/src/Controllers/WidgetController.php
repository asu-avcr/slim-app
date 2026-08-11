<?php

declare(strict_types=1);

namespace SlimAppExample\RestApi\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use SlimApp\Controllers\AbstractController;
use SlimAppExample\RestApi\Objects\Widget;


class WidgetController extends AbstractController
// Expose a small REST surface demonstrating JSON input, output, and validation.
{
    public static function routes(App $app): void
    // Register API discovery, collection read, and validated creation endpoints.
    {
        $app->get('/', [static::class, 'api_index']);
        $app->get('/api/widgets', [static::class, 'widgets_list']);
        $app->post('/api/widgets/validate', [static::class, 'widget_validate']);
    }


    public function api_index(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Describe the example API without relying on generated HTML documentation.
    {
        return $this->json_response($response, [
            'name' => 'SlimApp widget example',
            'links' => [
                'self' => $this->make_url('/'),
                'widgets' => $this->make_url('/api/widgets'),
                'widget_validation' => $this->make_url('/api/widgets/validate'),
            ],
        ]);
    }


    public function widgets_list(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Return a deterministic collection; persistence is intentionally outside this example.
    {
        return $this->json_response($response, [
            'items' => [
                ['id' => 'sample-1', 'name' => 'Demonstration widget', 'quantity' => 2],
            ],
        ]);
    }


    public function widget_validate(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Validate one JSON request and return its normalized, non-persistent representation.
    {
        $json = $request->getParsedBody();
        if (!is_object($json)) {
            return $this->json_response($response, ['error' => 'Expected a JSON object.'], 400);
        }

        try {
            // JsonObject enforces both the schema and the explicit writable projection.
            $widget = Widget::create_from_json($json);
            $widget_data = $widget->jsonSerialize();
        } catch (\Throwable $e) {
            $this->log->notice('Rejected widget document', ['error' => $e::class]);
            return $this->json_response($response, ['error' => 'Invalid widget document.'], 422);
        }

        // Report successful normalization without claiming that a resource was persisted.
        return $this->json_response($response, [
            'valid' => TRUE,
            'widget' => $widget_data,
        ]);
    }


    protected function json_response(
        ResponseInterface $response,
        array $data,
        int $status = 200
    ): ResponseInterface
    // Encode one JSON document with an explicit media type and HTTP status.
    {
        $response->getBody()->write(json_encode($data, JSON_THROW_ON_ERROR));
        return $response
            ->withHeader('Content-Type', 'application/json')
            ->withStatus($status);
    }
}
