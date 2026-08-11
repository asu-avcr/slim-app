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
}




class AbstractControllerTest extends TestCase
// Unit tests for shared controller response contracts.
{
    private function controller_create(): TestController
    // Create a controller with the required isolated container entries.
    {
        $container = new Container();
        $container->set('config', new ConfigService([
            'application' => [
                'debug' => FALSE,
            ],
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
}
