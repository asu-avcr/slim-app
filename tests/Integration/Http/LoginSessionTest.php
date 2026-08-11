<?php

declare(strict_types=1);

namespace SlimApp\Tests\Integration\Http;

use DI\Container;
use PHPUnit\Framework\TestCase;
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Psr\Log\NullLogger;
use Slim\App;
use Slim\Factory\AppFactory;
use Slim\Psr7\Factory\ServerRequestFactory;
use Slim\Views\Twig;
use Slim\Views\TwigMiddleware;
use SlimApp\Controllers\AbstractLoginController;
use SlimApp\Middleware\CookieSessionMiddleware;
use SlimApp\Objects\AbstractSession;
use SlimApp\Services\ConfigService;
use Twig\Loader\ArrayLoader;


class PasswordLoginSession extends AbstractSession
// deterministic session proving controller state reaches response transport.
{
    protected const USE_CONFIGURAION = FALSE;


    protected function initialize(?string $session_token, ConfigService $config): void
    // initialize without an external persistence service.
    {
    }


    protected function create_token(array $value): string
    // create a deterministic token after session state is assigned.
    {
        return 'password-session-token';
    }


    public function content_decode(string $session_token): void
    // restore the deterministic token when supplied by a later request.
    {
        $this->token = $session_token;
        $this->value = ['restored' => TRUE];
    }


    public function content_encode(): string
    // transport the token created for the authenticated session.
    {
        return $this->token ?? '';
    }
}




class PasswordLoginIntegrationController extends AbstractLoginController
// password-only controller creating real middleware-managed session state.
{
    const LOGIN_USE_2FA = FALSE;
    const LOGIN_ATTEMPTS_TRACKING = FALSE;

    /** @var array<string, mixed>|null */
    public ?array $session_projection = NULL;


    public static function routes(App $app): void
    // leave route registration to the integration fixture.
    {
    }


    protected function validate_input(object $post): bool
    // accept the deterministic integration credentials.
    {
        return ($post->login ?? NULL) === 'alice' && ($post->password ?? NULL) === 'correct horse';
    }


    protected function user_authenticate(string $login, #[\SensitiveParameter] string $password): bool|array
    // authenticate the deterministic integration credentials.
    {
        if ($login !== 'alice' || $password !== 'correct horse') return FALSE;
        return ['id' => 42, 'login' => 'alice'];
    }


    protected function totp_verify(string $totp_secret, object $post_data): \OTPHP\TOTP|null
    // leave TOTP unavailable because this fixture exercises password-only mode.
    {
        return NULL;
    }


    protected function session_start(
        ServerRequestInterface $request,
        array $user,
        object $post,
        \OTPHP\TOTP|null $totp
    ): void
    // create explicit password-only assurance in the middleware-managed session.
    {
        $session = $request->getAttribute('session');
        if (!$session instanceof AbstractSession) {
            throw new \RuntimeException('missing session request attribute');
        }

        $this->session_projection = (array) $post;
        $session->new([
            'user_id' => $user['id'],
            'authentication_method' => 'password',
            'mfa_verified' => ($totp !== NULL),
        ]);
    }
}




class LoginSessionTest extends TestCase
// integration test for password authentication through session cookie transport.
{
    public function test_password_only_login_creates_transported_session_before_redirect(): void
    // verify the successful controller hook produces a response session cookie.
    {
        $remote_address_existed = array_key_exists('REMOTE_ADDR', $_SERVER);
        $remote_address_previous = $_SERVER['REMOTE_ADDR'] ?? NULL;
        $_SERVER['REMOTE_ADDR'] = '127.0.0.1';

        try {
            // create the application and real middleware chain
            $container = new Container();
            $container->set('config', new ConfigService([
                'application' => [
                    'debug' => FALSE,
                    'session' => [
                        'autorefresh' => FALSE,
                        'ttl' => 600,
                    ],
                ],
            ], NULL));
            $container->set('cache', new \stdClass());
            $container->set('log', new NullLogger());
            $app = AppFactory::createFromContainer($container);
            $controller = new PasswordLoginIntegrationController($container);

            $app->post('/login', function (
                ServerRequestInterface $request,
                ResponseInterface $response,
                array $args
            ) use ($controller): ResponseInterface
            // dispatch through the concrete login controller.
            {
                return $controller->login_action($request, $response, $args);
            });

            $twig = new Twig(new ArrayLoader());
            $app->add(TwigMiddleware::create($app, $twig));
            $app->add(CookieSessionMiddleware::create(
                $app,
                PasswordLoginSession::class,
                ['/login'],
                cookie_name: 'login-auth'
            ));

            // submit credentials through Slim routing and middleware
            $request = (new ServerRequestFactory())
                ->createServerRequest('POST', '/login')
                ->withParsedBody([
                    'login' => 'alice',
                    'password' => 'correct horse',
                    'lang' => 'en',
                ]);
            $response = $app->handle($request);

            self::assertSame(302, $response->getStatusCode());
            self::assertSame('/home', $response->getHeaderLine('Location'));
            self::assertStringStartsWith(
                'login-auth=password-session-token;',
                $response->getHeaderLine('Set-Cookie')
            );
            self::assertSame([
                'login' => 'alice',
                'lang' => 'en',
            ], $controller->session_projection);
        } finally {
            // restore process-global request context
            if ($remote_address_existed) {
                $_SERVER['REMOTE_ADDR'] = $remote_address_previous;
            } else {
                unset($_SERVER['REMOTE_ADDR']);
            }
        }
    }
}
