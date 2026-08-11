<?php

declare(strict_types=1);

namespace SlimAppExample\NetworkPolicy\Controllers;

use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\App;
use SlimApp\Controllers\AbstractController;
use SlimApp\Http\ClientIpResolver;


class NetworkController extends AbstractController
// Report the effective client identity after the shared network policy authorizes it.
{
    public static function routes(App $app): void
    // Register one ordinary route and one route that exercises the outer error boundary.
    {
        $app->get('/', [static::class, 'policy_status']);
        $app->get('/demo/error', [static::class, 'error_demonstrate']);
    }


    public function policy_status(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Return the normalized client address without reflecting raw forwarding metadata.
    {
        // Reuse the same resolver as authorization so diagnostics describe the actual decision.
        $client_ip = (new ClientIpResolver($this->config))->resolve($request);
        $forwarded_resolution = $this->config?->get('application.client_ip_header') !== NULL;

        return $this->json_response($response, [
            'authorized' => TRUE,
            'client_ip' => $client_ip->humanReadable(),
            'forwarded_resolution' => $forwarded_resolution,
            'links' => [
                'self' => $this->make_url('/'),
                'error_demonstration' => $this->make_url('/demo/error'),
            ],
        ]);
    }


    public function error_demonstrate(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Raise a deliberate exception so local users can inspect the outer error boundary.
    {
        throw new \RuntimeException('Intentional network-policy example failure.');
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
