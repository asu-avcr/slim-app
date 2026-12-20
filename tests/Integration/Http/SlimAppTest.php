<?php

declare(strict_types=1);

namespace SlimApp\Tests\Integration\Http;

use PHPUnit\Framework\TestCase;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Views\Twig;
use SlimApp\Services\CurlService;
use SlimApp\Tests\Support\DefaultRouteApplication;
use SlimApp\Tests\Support\TestApplication;


class SlimAppTest extends TestCase
// Integration tests for application construction, routing, and middleware execution.
{
    public function test_application_can_be_built_without_running_the_emitter(): void
    // Verify construction-only mode exposes a configured Slim application.
    {
        $application = TestApplication::create(FALSE);

        self::assertInstanceOf(\Slim\App::class, $application->application_get());
    }


    public function test_application_registers_one_shared_curl_service(): void
    // Verify the default container exposes one lazy client even without explicit curl settings.
    {
        $container = TestApplication::create(FALSE)->application_get()->getContainer();
        $first_service = $container->get('curl');
        $second_service = $container->get('curl');

        self::assertInstanceOf(CurlService::class, $first_service);
        self::assertSame($first_service, $second_service);
    }


    public function test_default_route_runs_through_the_application_layer(): void
    // Verify a PSR-7 request is dispatched to a route and decorated by middleware.
    {
        $application = TestApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $response = $application->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', (string) $response->getBody());
        self::assertSame('no-cache', $response->getHeaderLine('Pragma'));
    }


    public function test_json_request_is_parsed_before_route_dispatch(): void
    // Verify request middleware and routing cooperate in one in-process request.
    {
        $application = TestApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/echo')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream('{"message":"hello"}'));

        $response = $application->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame([
            'message' => 'hello',
        ], json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR));
    }


    public function test_unknown_route_returns_not_found_response(): void
    // Verify Slim error handling converts routing failure to an HTTP response.
    {
        $application = TestApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/missing');

        $response = $application->handle($request);

        self::assertSame(404, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Pragma'));
    }


    public function test_error_boundary_catches_application_middleware_exception(): void
    // Verify middleware failures are converted to responses by the outermost error handler.
    {
        $application = TestApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/middleware-error');

        $response = $application->handle($request);

        self::assertSame(500, $response->getStatusCode());
    }


    public function test_builtin_error_template_loads_integrity_checked_assets(): void
    // Verify the rendered 404 page pins its Bootstrap resources and enables browser integrity checks.
    {
        // render through Twig inheritance so the checks cover the markup sent to the browser
        $twig = Twig::create(dirname(__DIR__, 3) . '/templates');
        $html = $twig->fetch('http-errors/http-404-notfound.twig.html');
        $document = new \DOMDocument();
        $document->loadHTML($html, LIBXML_NONET);
        $assets = (new \DOMXPath($document))->query('//link[@href] | //script[@src]');

        // require an exact CDN version and a SHA-384 digest for each stylesheet and script
        self::assertCount(3, $assets);
        foreach ($assets as $asset) {
            $url = $asset->getAttribute($asset->tagName === 'link' ? 'href' : 'src');
            self::assertMatchesRegularExpression('~^https://cdn\.jsdelivr\.net/npm/bootstrap(?:-icons)?@\d+\.\d+\.\d+/~', $url);
            self::assertMatchesRegularExpression('~^sha384-[A-Za-z0-9+/]{64}$~D', $asset->getAttribute('integrity'));
            self::assertSame('anonymous', $asset->getAttribute('crossorigin'));
        }
    }


    public function test_base_default_route_returns_a_psr7_response(): void
    // Verify the library's default route satisfies Slim's response contract.
    {
        $application = DefaultRouteApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest('GET', '/');

        $response = $application->handle($request);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('OK', (string) $response->getBody());
    }
}
