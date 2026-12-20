<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Controllers;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Psr7\Response;
use Slim\Views\Twig;
use SlimApp\Controllers\AbstractLoginController;
use SlimApp\Services\ConfigService;
use Twig\Loader\ArrayLoader;


class LoginChallengeCache
// In-memory cache double preserving atomic add and increment behavior.
{
    /** @var array<string, mixed> */
    private array $values = [];
    private bool $reject_next_add = FALSE;
    private bool $reject_next_increment = FALSE;


    public function add(string $key, mixed $value, int $expiration = 0): bool
    // Store one value only if another request has not already claimed its key.
    {
        if ($this->reject_next_add) {
            $this->reject_next_add = FALSE;
            return FALSE;
        }
        if (array_key_exists($key, $this->values)) return FALSE;

        $this->values[$key] = $value;
        return TRUE;
    }


    public function add_reject_next(): void
    // Make the next atomic add fail to model an unavailable cache write.
    {
        $this->reject_next_add = TRUE;
    }


    public function get(string $key, mixed &$value): bool
    // Return one retained value and distinguish a miss from a false value.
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
    ): int|false
    // Atomically initialize or increment one challenge attempt counter.
    {
        if ($this->reject_next_increment) {
            $this->reject_next_increment = FALSE;
            return FALSE;
        }

        if (!array_key_exists($key, $this->values)) {
            $this->values[$key] = $initial_value;
        } else {
            $this->values[$key] += $offset;
        }

        return $this->values[$key];
    }


    public function increment_reject_next(): void
    // Make the next atomic increment fail to model an unavailable cache write.
    {
        $this->reject_next_increment = TRUE;
    }


    public function delete(string $key): bool
    // Remove one value when present.
    {
        if (!array_key_exists($key, $this->values)) return FALSE;

        unset($this->values[$key]);
        return TRUE;
    }


    public function challenge_expire(string $login_challenge): void
    // Move one retained challenge record into the past for expiry testing.
    {
        $key = 'login-challenges/' . hash('sha256', $login_challenge) . '/data';
        $this->values[$key]['expires_at'] = time() - 1;
    }


    public function values(): array
    // Expose retained values for assertions about sensitive state and replay markers.
    {
        return $this->values;
    }
}




class LoginChallengeLogger
// Logger double retaining structured events without external side effects.
{
    /** @var list<array{level: string, message: string, context: array<string, mixed>}> */
    public array $events = [];


    public function info(string $message, array $context = []): void
    // Retain one informational event.
    {
        $this->events[] = ['level' => 'info', 'message' => $message, 'context' => $context];
    }


    public function notice(string $message, array $context = []): void
    // Retain one notice event.
    {
        $this->events[] = ['level' => 'notice', 'message' => $message, 'context' => $context];
    }


    public function warning(string $message, array $context = []): void
    // Retain one warning event.
    {
        $this->events[] = ['level' => 'warning', 'message' => $message, 'context' => $context];
    }


    public function error(string $message, array $context = []): void
    // Retain one error event.
    {
        $this->events[] = ['level' => 'error', 'message' => $message, 'context' => $context];
    }


    public function critical(string $message, array $context = []): void
    // Retain one critical event.
    {
        $this->events[] = ['level' => 'critical', 'message' => $message, 'context' => $context];
    }
}




class LoginChallengeController extends AbstractLoginController
// Concrete two-factor login controller exposing observable test side effects.
{
    const LOGIN_USE_2FA = TRUE;
    const LOGIN_ATTEMPTS_TRACKING = FALSE;
    const LOGIN_CHALLENGE_TTL = 300;
    const LOGIN_CHALLENGE_ATTEMPTS_MAX = 5;

    public int $authentication_calls = 0;

    /** @var list<array{user: array<string, mixed>, post: object, totp: \OTPHP\TOTP|null}> */
    public array $sessions = [];


    public static function routes(\Slim\App $app): void
    // Leave routing empty for isolated controller tests.
    {
    }


    protected function validate_input(object $post): bool
    // Accept only the complete deterministic credential fixture.
    {
        return ($post->login ?? NULL) === 'alice' && ($post->password ?? NULL) === 'correct horse';
    }


    protected function user_authenticate(string $login, #[\SensitiveParameter] string $password): bool|array
    // Authenticate the fixture and count calls so stage two cannot silently reuse the password.
    {
        $this->authentication_calls++;
        if ($login !== 'alice' || $password !== 'correct horse') return FALSE;

        return [
            'dn' => 'uid=alice,dc=example,dc=test',
            'display_name' => 'Alice',
            'totp_secret' => 'JBSWY3DPEHPK3PXP',
        ];
    }


    protected function totp_verify(string $totp_secret, object $post_data): \OTPHP\TOTP|null
    // Accept one fixed code while returning the library type required by the session contract.
    {
        if (($post_data->tfa_totp_code ?? NULL) !== '123456') return NULL;

        return \OTPHP\TOTP::create($totp_secret);
    }


    protected function session_start(
        ServerRequestInterface $request,
        array $user,
        object $post,
        \OTPHP\TOTP|null $totp
    ): void
    // record session creation and its authentication assurance for login-flow assertions.
    {
        $this->sessions[] = ['user' => $user, 'post' => $post, 'totp' => $totp];
    }
}




class PasswordLoginController extends LoginChallengeController
// password-only controller exercising the default login mode.
{
    const LOGIN_USE_2FA = FALSE;
}




class TrackedPasswordLoginController extends PasswordLoginController
// Password-only controller with the shared per-client login limiter enabled.
{
    const LOGIN_ATTEMPTS_TRACKING = TRUE;
    const LOGIN_ATTEMPTS_INTERVAL = 900;
    const LOGIN_ATTEMPTS_MAX = 4;
}




class FailingPasswordLoginController extends PasswordLoginController
// password-only controller modeling a session persistence failure.
{
    protected function session_start(
        ServerRequestInterface $request,
        array $user,
        object $post,
        \OTPHP\TOTP|null $totp
    ): void
    // fail before recording session state.
    {
        throw new \RuntimeException('session persistence failed');
    }
}




class AbstractLoginControllerTest extends TestCase
// Regression tests for the short-lived server-side two-factor login challenge.
{
    private LoginChallengeCache $cache;
    private LoginChallengeLogger $logger;
    private LoginChallengeController $controller;
    private Twig $twig;


    protected function setUp(): void
    // Create an isolated controller, cache, logger, and deterministic templates.
    {
        $this->cache = new LoginChallengeCache();
        $this->logger = new LoginChallengeLogger();
        $this->twig = new Twig(new ArrayLoader([
            'login-password.twig.html' => 'password:{{ error|default("") }}',
            'login-2fa-totp.twig.html' => 'challenge:{{ login_challenge }};error:{{ error|default("") }};secret:{{ user.totp_secret|default("") }}',
            'http-errors/http-400-invalid.twig.html' => 'invalid',
            'http-errors/http-429-too-many-requests.twig.html' => 'too-many',
            'http-errors/http-500-server-error.twig.html' => 'server-error',
        ]));

        $container = new Container();
        $container->set('config', new ConfigService(['application' => ['debug' => FALSE]], NULL));
        $container->set('cache', $this->cache);
        $container->set('log', $this->logger);
        $this->controller = new LoginChallengeController($container);
    }


    private function request(
        array $post,
        string $remote_address = '127.0.0.1',
        array $headers = []
    ): ServerRequestInterface
    // Create one form request carrying the shared Twig view attribute.
    {
        $request = (new ServerRequestFactory())
            ->createServerRequest('POST', '/login', ['REMOTE_ADDR' => $remote_address])
            ->withParsedBody($post)
            ->withAttribute('view', $this->twig);

        foreach ($headers as $name => $value) {
            $request = $request->withHeader($name, $value);
        }

        return $request;
    }


    /** @param class-string<LoginChallengeController> $controller_class */
    private function controller_create(
        string $controller_class,
        array $application = ['debug' => FALSE]
    ): LoginChallengeController
    // create another login-mode controller using the current isolated dependencies.
    {
        $container = new Container();
        $container->set('config', new ConfigService(['application' => $application], NULL));
        $container->set('cache', $this->cache);
        $container->set('log', $this->logger);
        return new $controller_class($container);
    }


    private function stage_one(): string
    // Complete password authentication and return the opaque challenge from rendered output.
    {
        $response = $this->controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'correct horse',
            'lang' => 'en',
        ]), new Response(), []);

        $body = (string) $response->getBody();
        self::assertSame(200, $response->getStatusCode());
        self::assertMatchesRegularExpression('/challenge:[0-9a-f]{64};/', $body);
        self::assertStringNotContainsString('correct horse', $body);
        self::assertStringNotContainsString('JBSWY3DPEHPK3PXP', $body);
        preg_match('/challenge:([0-9a-f]{64});/', $body, $matches);
        return $matches[1];
    }


    public function test_password_stage_retains_no_password_and_exposes_only_opaque_challenge(): void
    // Verify the client and cache never receive the password after initial authentication.
    {
        $login_challenge = $this->stage_one();
        $cache_json = json_encode($this->cache->values(), JSON_THROW_ON_ERROR);

        self::assertSame(64, strlen($login_challenge));
        self::assertStringNotContainsString('correct horse', $cache_json);
        self::assertStringNotContainsString($login_challenge, $cache_json);
        self::assertSame(1, $this->controller->authentication_calls);
    }


    public function test_valid_challenge_is_consumed_once_without_password_reauthentication(): void
    // Verify one valid code starts one session and a replay cannot start another.
    {
        $login_challenge = $this->stage_one();
        $request = $this->request([
            'login_challenge' => $login_challenge,
            'tfa_totp_code' => '123456',
        ]);

        $response = $this->controller->login_action($request, new Response(), []);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/home', $response->getHeaderLine('Location'));
        self::assertSame(1, $this->controller->authentication_calls);
        self::assertCount(1, $this->controller->sessions);
        self::assertInstanceOf(\OTPHP\TOTP::class, $this->controller->sessions[0]['totp']);
        self::assertFalse(property_exists($this->controller->sessions[0]['post'], 'login_challenge'));
        self::assertFalse(property_exists($this->controller->sessions[0]['post'], 'tfa_totp_code'));

        $replay_response = $this->controller->login_action($request, new Response(), []);

        self::assertSame(400, $replay_response->getStatusCode());
        self::assertCount(1, $this->controller->sessions);
    }


    public function test_password_only_login_creates_session_before_redirect(): void
    // verify successful password authentication persists a session with no false MFA claim.
    {
        $controller = $this->controller_create(PasswordLoginController::class);

        $response = $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'correct horse',
            'lang' => 'en',
        ]), new Response(), []);

        self::assertSame(302, $response->getStatusCode());
        self::assertSame('/home', $response->getHeaderLine('Location'));
        self::assertSame(1, $controller->authentication_calls);
        self::assertCount(1, $controller->sessions);
        self::assertNull($controller->sessions[0]['totp']);
        self::assertSame('alice', $controller->sessions[0]['post']->login);
        self::assertSame('en', $controller->sessions[0]['post']->lang);
        self::assertFalse(property_exists($controller->sessions[0]['post'], 'password'));
    }


    public function test_password_only_session_failure_returns_server_error_without_redirect(): void
    // verify failed session persistence cannot be reported as a successful login.
    {
        $controller = $this->controller_create(FailingPasswordLoginController::class);

        $response = $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'correct horse',
            'lang' => 'en',
        ]), new Response(), []);
        $events_json = json_encode($this->logger->events, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertSame('', $response->getHeaderLine('Location'));
        self::assertCount(0, $controller->sessions);
        self::assertStringNotContainsString('correct horse', $events_json);
    }


    public function test_cache_write_failure_starts_no_challenge_and_logs_no_password(): void
    // Verify server-side state failure is observable without leaking the submitted credential.
    {
        $this->cache->add_reject_next();

        $response = $this->controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'correct horse',
            'lang' => 'en',
        ]), new Response(), []);
        $events_json = json_encode($this->logger->events, JSON_THROW_ON_ERROR);

        self::assertSame(500, $response->getStatusCode());
        self::assertStringNotContainsString('correct horse', $events_json);
        self::assertCount(0, $this->controller->sessions);
        self::assertSame([], $this->cache->values());
    }


    public function test_expired_challenge_is_rejected(): void
    // Verify application expiry is enforced even before Memcached removes the record.
    {
        $login_challenge = $this->stage_one();
        $this->cache->challenge_expire($login_challenge);

        $response = $this->controller->login_action($this->request([
            'login_challenge' => $login_challenge,
            'tfa_totp_code' => '123456',
        ]), new Response(), []);

        self::assertSame(400, $response->getStatusCode());
        self::assertCount(0, $this->controller->sessions);
    }


    public function test_fifth_invalid_code_revokes_challenge(): void
    // Verify a challenge has its own bounded attempt budget independent of IP tracking.
    {
        $login_challenge = $this->stage_one();
        $request = $this->request([
            'login_challenge' => $login_challenge,
            'tfa_totp_code' => '000000',
        ]);

        for ($attempt = 1; $attempt < 5; $attempt++) {
            $response = $this->controller->login_action($request, new Response(), []);
            self::assertSame(200, $response->getStatusCode());
        }

        $response = $this->controller->login_action($request, new Response(), []);

        self::assertSame(429, $response->getStatusCode());
        self::assertCount(0, $this->controller->sessions);

        $retry_response = $this->controller->login_action($request, new Response(), []);
        self::assertSame(400, $retry_response->getStatusCode());
    }


    public function test_fourth_invalid_password_request_is_rate_limited_atomically(): void
    // Verify each failure uses one atomic counter increment and the configured boundary bans the client.
    {
        $controller = $this->controller_create(TrackedPasswordLoginController::class);
        $request = $this->request([
            'login' => 'alice',
            'password' => 'wrong',
            'lang' => 'en',
        ]);

        for ($attempt = 1; $attempt < 4; $attempt++) {
            $response = $controller->login_action($request, new Response(), []);
            self::assertSame(200, $response->getStatusCode());
        }

        $response = $controller->login_action($request, new Response(), []);
        $expected_key = 'login-attempts/' . hash('sha256', '127.0.0.1');

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(4, $this->cache->values()[$expected_key]);
    }


    public function test_login_attempt_counter_accepts_numeric_strings_from_cache(): void
    // Verify a numeric string counter reaches the same fourth-attempt limit as an integer.
    {
        // seed the existing Memcached counter in its string representation
        $controller = $this->controller_create(TrackedPasswordLoginController::class);
        $expected_key = 'login-attempts/' . hash('sha256', '127.0.0.1');
        self::assertTrue($this->cache->add($expected_key, '3'));

        // the next failed password increments the stored count and triggers the limit
        $response = $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'wrong',
            'lang' => 'en',
        ]), new Response(), []);

        self::assertSame(429, $response->getStatusCode());
        self::assertSame(4, $this->cache->values()[$expected_key]);
    }


    public function test_login_limiter_uses_trusted_forwarded_client_identity(): void
    // Verify login throttling shares the reverse-proxy trust boundary with IP authorization.
    {
        $controller = $this->controller_create(TrackedPasswordLoginController::class, [
            'debug' => FALSE,
            'trusted_proxies' => ['127.0.0.0/8'],
            'client_ip_header' => 'X-Forwarded-For',
        ]);
        $request = $this->request([
            'login' => 'alice',
            'password' => 'wrong',
            'lang' => 'en',
        ], '127.0.0.1', [
            'X-Forwarded-For' => '203.0.113.44',
        ]);

        $controller->login_action($request, new Response(), []);

        $client_key = 'login-attempts/' . hash('sha256', '203.0.113.44');
        $proxy_key = 'login-attempts/' . hash('sha256', '127.0.0.1');
        self::assertSame(1, $this->cache->values()[$client_key]);
        self::assertArrayNotHasKey($proxy_key, $this->cache->values());
    }


    public function test_successful_login_deletes_existing_attempt_window(): void
    // Verify authentication starts a fresh limiter window instead of retaining a zero-valued key.
    {
        $controller = $this->controller_create(TrackedPasswordLoginController::class);
        $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'wrong',
            'lang' => 'en',
        ]), new Response(), []);

        $response = $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'correct horse',
            'lang' => 'en',
        ]), new Response(), []);

        self::assertSame(302, $response->getStatusCode());
        self::assertArrayNotHasKey(
            'login-attempts/' . hash('sha256', '127.0.0.1'),
            $this->cache->values()
        );
    }


    public function test_login_counter_failure_fails_closed(): void
    // Verify an unavailable atomic counter cannot silently grant unlimited retries.
    {
        $controller = $this->controller_create(TrackedPasswordLoginController::class);
        $this->cache->increment_reject_next();

        $response = $controller->login_action($this->request([
            'login' => 'alice',
            'password' => 'wrong',
            'lang' => 'en',
        ]), new Response(), []);

        self::assertSame(500, $response->getStatusCode());
    }
}
