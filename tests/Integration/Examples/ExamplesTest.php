<?php

declare(strict_types=1);

namespace SlimApp\Tests\Integration\Examples;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Log\NullLogger;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Factory\StreamFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use SlimApp\Objects\AbstractSession;
use SlimApp\Services\ConfigService;

require_once __DIR__ . '/../../../examples/01-simple/src/Application.php';
require_once __DIR__ . '/../../../examples/02-rest-api/src/Application.php';
require_once __DIR__ . '/../../../examples/03-authentication/src/Application.php';
require_once __DIR__ . '/../../../examples/04-network-policy/src/Application.php';


class ExampleAuthenticationCache
// In-memory test cache exercising example 03 without an external Memcached process.
{
    /** @var array<string, mixed> */
    private array $values = [];


    public function add(string $key, mixed $value, int $expiration = 0): bool
    // Atomically retain a value only when its key is absent.
    {
        if (array_key_exists($key, $this->values)) return FALSE;
        $this->values[$key] = $value;
        return TRUE;
    }


    public function get(string $key, mixed &$value): bool
    // Return a retained value while distinguishing an ordinary miss.
    {
        if (!array_key_exists($key, $this->values)) {
            $value = FALSE;
            return FALSE;
        }

        $value = $this->values[$key];
        return TRUE;
    }


    public function increment(
        string $key,
        int $offset = 1,
        int $initial_value = 0,
        int $expiration = 0
    ): int
    // Atomically create or increment one limiter counter.
    {
        if (!array_key_exists($key, $this->values)) {
            $this->values[$key] = $initial_value;
        } else {
            $this->values[$key] += $offset;
        }

        return $this->values[$key];
    }


    public function delete(string $key): bool
    // Remove one retained value when present.
    {
        if (!array_key_exists($key, $this->values)) return FALSE;
        unset($this->values[$key]);
        return TRUE;
    }
}




class ExampleAuthenticationSession extends AbstractSession
// In-memory session exposing the safe projection created by example 03.
{
    protected const USE_CONFIGURAION = FALSE;


    protected function initialize(?string $session_token, ConfigService $config): void
    // Avoid external session persistence in the example integration test.
    {
    }


    protected function create_token(array $value): string
    // Create a deterministic token after authentication succeeds.
    {
        return 'example-session';
    }


    public function content_decode(string $session_token): void
    // Restore only the deterministic test token when requested.
    {
        $this->token = $session_token;
        $this->value = [];
    }


    public function content_encode(): string
    // Return the deterministic token used by this isolated test session.
    {
        return $this->token ?? '';
    }
}




class ProxyNetworkPolicyApplication extends \SlimAppExample\NetworkPolicy\Application
// Load example 04's reverse-proxy configuration for isolated trust-boundary tests.
{
    const CONFIG_FILE = __DIR__
        . '/../../../examples/04-network-policy/conf/config.reverse-proxy.yaml.example';
}




class ExamplesTest extends TestCase
// Integration tests proving each documented example assembles against the current codebase.
{
    public function test_simple_example_renders_both_twig_routes(): void
    // Verify example 01 configuration, routing, controller injection, and templates cooperate.
    {
        $app = \SlimAppExample\Simple\Application::create(FALSE)->application_get();

        $home_response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/')
        );
        $example_response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/example')
        );

        self::assertSame(200, $home_response->getStatusCode());
        self::assertStringContainsString('Hello from Slim', (string) $home_response->getBody());
        self::assertSame(200, $example_response->getStatusCode());
        self::assertStringContainsString('GET /example', (string) $example_response->getBody());
    }


    public function test_rest_example_validates_and_returns_normalized_representation(): void
    // Verify example 02 parses JSON without claiming that the document was persisted.
    {
        $app = \SlimAppExample\RestApi\Application::create(FALSE)->application_get();
        $index_response = $app->handle(
            (new ServerRequestFactory())->createServerRequest('GET', '/')
        );
        $index_document = json_decode(
            (string) $index_response->getBody(),
            TRUE,
            flags: JSON_THROW_ON_ERROR
        );
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/widgets/validate')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(
                '{"name":"Example widget","quantity":3}'
            ));

        $response = $app->handle($request);
        $document = json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);

        self::assertSame(
            'http://127.0.0.1:8082/api/widgets',
            $index_document['links']['widgets']
        );
        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertTrue($document['valid']);
        self::assertSame('Example widget', $document['widget']['name']);
        self::assertSame(3, $document['widget']['quantity']);
    }


    public function test_rest_example_rejects_undeclared_input_property(): void
    // Verify example 02 illustrates the fail-closed JsonObject writable projection.
    {
        $app = \SlimAppExample\RestApi\Application::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/api/widgets/validate')
            ->withHeader('Content-Type', 'application/json')
            ->withBody((new StreamFactory())->createStream(
                '{"name":"Example widget","quantity":3,"is_admin":true}'
            ));

        $response = $app->handle($request);

        self::assertSame(422, $response->getStatusCode());
        self::assertSame(
            ['error' => 'Invalid widget document.'],
            json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR)
        );
    }


    public function test_authentication_example_protects_account_route(): void
    // Verify example 03 constructs and redirects an unauthenticated account request to login.
    {
        $app = \SlimAppExample\Authentication\Application::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            'https://127.0.0.1:8443/account',
            ['REMOTE_ADDR' => '127.0.0.1']
        );

        $response = $app->handle($request);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/login', $response->getHeaderLine('Location'));
        self::assertSame(
            'no-store, no-cache, must-revalidate, proxy-revalidate',
            $response->getHeaderLine('Cache-Control')
        );
    }


    public function test_authentication_example_contains_only_documented_demo_credentials(): void
    // Verify example 03 no longer carries the legacy infrastructure hosts or plaintext password.
    {
        $config = file_get_contents(
            __DIR__ . '/../../../examples/03-authentication/conf/config.yaml'
        );

        self::assertIsString($config);
        self::assertStringContainsString('demo-password', $config);
        self::assertStringNotContainsString('ldap.asu.cas.cz', $config);
        self::assertStringNotContainsString('zirafa0ma', $config);
    }


    public function test_authentication_example_completes_password_and_totp_flow(): void
    // Verify example 03's concrete credential, TOTP, challenge, and session adapter contracts.
    {
        $config = new ConfigService([
            'application' => [
                'debug' => FALSE,
                'trusted_proxies' => [],
                'client_ip_header' => NULL,
                'session' => ['ttl' => 900, 'autorefresh' => FALSE],
            ],
            'demo_user' => [
                'login' => 'demo',
                'display_name' => 'Demo User',
                'password_hash' => '$2y$10$qnKfbnFt1a.OfFQenabho./t.qOeLn974w2iczi70BinqKqkaZwuG',
                'totp_secret' => 'JBSWY3DPEHPK3PXP',
            ],
        ], NULL);
        $container = new Container();
        $container->set('config', $config);
        $container->set('cache', new ExampleAuthenticationCache());
        $container->set('log', new NullLogger());
        $controller = new \SlimAppExample\Authentication\Controllers\LoginController($container);
        $twig = Twig::create(
            __DIR__ . '/../../../examples/03-authentication/templates'
        );
        $session = new ExampleAuthenticationSession(NULL, $config);

        // complete password authentication and recover the opaque browser challenge
        $password_request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/login', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withParsedBody([
                'login' => 'demo',
                'password' => 'demo-password',
                'lang' => 'en',
            ])
            ->withAttribute('view', $twig)
            ->withAttribute('session', $session);
        $password_response = $controller->login_action($password_request, new Response(), []);
        preg_match(
            '/name="login_challenge" value="([0-9a-f]{64})"/',
            (string) $password_response->getBody(),
            $challenge_match
        );

        self::assertSame(200, $password_response->getStatusCode());
        self::assertArrayHasKey(1, $challenge_match);

        // submit the current TOTP against retained server-side authentication state
        $totp_request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/login', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withParsedBody([
                'login_challenge' => $challenge_match[1],
                'tfa_totp_code' => \OTPHP\TOTP::create('JBSWY3DPEHPK3PXP')->now(),
            ])
            ->withAttribute('view', $twig)
            ->withAttribute('session', $session);
        $totp_response = $controller->login_action($totp_request, new Response(), []);

        self::assertSame(302, $totp_response->getStatusCode());
        self::assertSame('/account', $totp_response->getHeaderLine('Location'));
        self::assertSame('demo', $session->value['user_id']);
        self::assertTrue($session->value['mfa_verified']);
        self::assertArrayNotHasKey('totp_secret', $session->value);
        self::assertArrayNotHasKey('password', $session->value);
    }


    public function test_network_policy_example_allows_direct_loopback_and_ignores_header(): void
    // Verify direct mode uses REMOTE_ADDR and returns links from the canonical base URL.
    {
        $app = \SlimAppExample\NetworkPolicy\Application::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-For', '198.51.100.10');

        $response = $app->handle($request);
        $document = json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('application/json', $response->getHeaderLine('Content-Type'));
        self::assertSame(
            'no-store, no-cache, must-revalidate, proxy-revalidate',
            $response->getHeaderLine('Cache-Control')
        );
        self::assertTrue($document['authorized']);
        self::assertSame('127.0.0.1', $document['client_ip']);
        self::assertFalse($document['forwarded_resolution']);
        self::assertSame('http://127.0.0.1:8084/', $document['links']['self']);
    }


    public function test_network_policy_example_rejects_untrusted_peer_despite_spoofed_header(): void
    // Verify a direct client cannot grant itself access with an allowed forwarded address.
    {
        $app = \SlimAppExample\NetworkPolicy\Application::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/', ['REMOTE_ADDR' => '198.51.100.10'])
            ->withHeader('X-Forwarded-For', '127.0.0.1');

        $response = $app->handle($request);

        self::assertSame(403, $response->getStatusCode());
        self::assertSame(
            'no-store, no-cache, must-revalidate, proxy-revalidate',
            $response->getHeaderLine('Cache-Control')
        );
    }


    public function test_network_policy_example_accepts_allowed_client_from_trusted_proxy(): void
    // Verify proxy mode resolves a sanitized forwarded address from an explicitly trusted peer.
    {
        $app = ProxyNetworkPolicyApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-For', '203.0.113.44');

        $response = $app->handle($request);
        $document = json_decode((string) $response->getBody(), TRUE, flags: JSON_THROW_ON_ERROR);

        self::assertSame(200, $response->getStatusCode());
        self::assertSame('203.0.113.44', $document['client_ip']);
        self::assertTrue($document['forwarded_resolution']);
        self::assertSame('https://network.example.test/', $document['links']['self']);
    }


    public function test_network_policy_example_rejects_forwarded_client_outside_allow_list(): void
    // Verify a trusted proxy does not itself grant access to a disallowed originating client.
    {
        $app = ProxyNetworkPolicyApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-For', '198.51.100.10');

        $response = $app->handle($request);

        self::assertSame(403, $response->getStatusCode());
    }


    public function test_network_policy_example_rejects_malformed_trusted_forwarding_field(): void
    // Verify malformed metadata from a trusted proxy fails closed as invalid client input.
    {
        $app = ProxyNetworkPolicyApplication::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())
            ->createServerRequest('GET', '/', ['REMOTE_ADDR' => '127.0.0.1'])
            ->withHeader('X-Forwarded-For', 'unknown');

        $response = $app->handle($request);

        self::assertSame(400, $response->getStatusCode());
    }


    public function test_network_policy_example_error_uses_outer_boundary(): void
    // Verify downstream exceptions become 500 responses outside inner response decoration.
    {
        $app = \SlimAppExample\NetworkPolicy\Application::create(FALSE)->application_get();
        $request = (new ServerRequestFactory())->createServerRequest(
            'GET',
            '/demo/error',
            ['REMOTE_ADDR' => '127.0.0.1']
        );

        $response = $app->handle($request);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Cache-Control'));
    }


    public function test_all_documented_example_templates_compile(): void
    // Verify templates not reached by the focused request paths still use valid Twig syntax.
    {
        $template_sets = [
            __DIR__ . '/../../../examples/01-simple/src/views' => [
                'site-template.twig.html',
                'homepage.twig.html',
                'example.twig.html',
            ],
            __DIR__ . '/../../../examples/03-authentication/templates' => [
                'site-template.twig.html',
                'login-password.twig.html',
                'login-2fa-totp.twig.html',
                'account.twig.html',
                'http-errors/http-400-invalid.twig.html',
                'http-errors/http-429-too-many-requests.twig.html',
                'http-errors/http-500-server-error.twig.html',
            ],
        ];

        foreach ($template_sets as $directory => $templates) {
            $twig = Twig::create($directory);
            foreach ($templates as $template) {
                self::assertNotNull($twig->getEnvironment()->load($template));
            }
        }
    }
}
