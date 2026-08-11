<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Controllers;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Slim\Psr7\Response;
use SlimApp\Controllers\AbstractController;
use SlimApp\Services\ConfigService;


class TestController extends AbstractController
// Concrete facade exposing response helpers for contract tests.
{
    public static function routes(\Slim\App $app): void
    // Leave routing empty for isolated controller tests.
    {
    }


    public function invalid_json(ResponseInterface $response, string $error): ResponseInterface
    // Expose the invalid JSON helper.
    {
        return $this->response_400_invalid_json($response, $error);
    }


    public function success_json(ResponseInterface $response, array $data): ResponseInterface
    // Expose the successful JSON helper.
    {
        return $this->response_json($response, $data);
    }


    public function url(string $path): string
    // Expose canonical absolute URL generation.
    {
        return $this->make_url($path);
    }
}




class AbstractControllerTest extends TestCase
// Unit tests for shared controller response contracts.
{
    private function controller_create(array $application = []): TestController
    // Create a controller with the required isolated container entries.
    {
        $container = new Container();
        $container->set('config', new ConfigService([
            'application' => array_merge(['debug' => FALSE], $application),
        ], NULL));
        $container->set('log', new \stdClass());

        return new TestController($container);
    }


    public function test_invalid_json_response_has_correct_media_type(): void
    // Verify clients can recognize a 400 response as JSON.
    {
        $response = $this->controller_create()->invalid_json(new Response(), 'invalid');

        self::assertSame(400, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            ['result' => FALSE, 'error' => 'invalid'],
            json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR)
        );
    }


    public function test_json_encoding_failure_is_not_silently_emitted(): void
    // Verify invalid JSON values raise an error instead of producing an empty body.
    {
        $this->expectException(\JsonException::class);

        $this->controller_create()->success_json(new Response(), ['value' => NAN]);
    }


    public function test_absolute_url_uses_only_canonical_base_url(): void
    // Verify an application base path is preserved and request host state is irrelevant.
    {
        $controller = $this->controller_create([
            'base_url' => 'https://app.example.test/root/',
        ]);
        $request_scheme_existed = array_key_exists('REQUEST_SCHEME', $_SERVER);
        $request_scheme_previous = $_SERVER['REQUEST_SCHEME'] ?? NULL;
        $http_host_existed = array_key_exists('HTTP_HOST', $_SERVER);
        $http_host_previous = $_SERVER['HTTP_HOST'] ?? NULL;
        $_SERVER['REQUEST_SCHEME'] = 'http';
        $_SERVER['HTTP_HOST'] = 'attacker.example';

        try {
            self::assertSame(
                'https://app.example.test/root/reset?token=example',
                $controller->url('/reset?token=example')
            );
        } finally {
            if ($request_scheme_existed) {
                $_SERVER['REQUEST_SCHEME'] = $request_scheme_previous;
            } else {
                unset($_SERVER['REQUEST_SCHEME']);
            }
            if ($http_host_existed) {
                $_SERVER['HTTP_HOST'] = $http_host_previous;
            } else {
                unset($_SERVER['HTTP_HOST']);
            }
        }
    }


    public function test_absolute_url_requires_canonical_base_url(): void
    // Verify URL generation fails closed when no trusted origin is configured.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('application.base_url');

        $this->controller_create()->url('/reset');
    }


    public function test_absolute_url_rejects_origin_replacement(): void
    // Verify callers cannot substitute an absolute or network-path destination.
    {
        $controller = $this->controller_create(['base_url' => 'https://app.example.test']);

        foreach (['https://attacker.example/reset', '//attacker.example/reset', 'mailto:user@example.test'] as $path) {
            try {
                $controller->url($path);
                self::fail("Path $path was accepted");
            } catch (\InvalidArgumentException $e) {
                self::assertStringContainsString('application-relative', $e->getMessage());
            }
        }
    }


    public function test_absolute_url_rejects_unsafe_canonical_authority(): void
    // Verify credentials, query state, and malformed hosts cannot enter the trusted origin.
    {
        foreach ([
            'https://user:password@app.example.test',
            'https://app.example.test?origin=other',
            'https://invalid host.example',
        ] as $base_url) {
            $controller = $this->controller_create(['base_url' => $base_url]);

            try {
                $controller->url('/reset');
                self::fail("Base URL $base_url was accepted");
            } catch (\RuntimeException $e) {
                self::assertStringContainsString('application.base_url', $e->getMessage());
            }
        }
    }
}
