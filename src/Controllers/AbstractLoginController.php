<?php

namespace SlimApp\Controllers;


use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use Slim\Views\Twig;
use SlimApp\Http\ClientIpResolver;
use SlimApp\Services\LDAPErrorException;


abstract class AbstractLoginController extends AbstractController
// Abstract controller for loggin in.
// Supports login/password and an optional two-factor TOTP code verification.
{
    protected const REQUIRED_CONTAINERS = ['log', 'cache'];

    const LOGIN_ATTEMPTS_TRACKING = FALSE;                          // should track failed attemps (for abuse protection) 
    const LOGIN_ATTEMPTS_INTERVAL = 900;                            // failed attemps tracking interval (reset timeout)
    const LOGIN_ATTEMPTS_MAX = 4;                                   // no. of attempts allowed
    const LOGIN_TEMPLATE_PASSWORD = 'login-password.twig.html';     // template for password page
    const LOGIN_TEMPLATE_2FA_TOTP = 'login-2fa-totp.twig.html';     // template for TOTP page
    const LOGIN_USE_2FA = FALSE;                                    // should 2FA verification be used
    const LOGIN_CHALLENGE_TTL = 300;                                // maximum lifetime of the password-to-TOTP transition
    const LOGIN_CHALLENGE_ATTEMPTS_MAX = 5;                         // maximum TOTP submissions per challenge
    const TARGET_ROUTE_PATH = '/home';                              // target path to redirect to after successful authentication

    protected ?ClientIpResolver $client_ip_resolver = NULL;


    public static function routes(\Slim\App $app)
    // add routes handled by this controller
    {
        // login page
        $app->get('/login', [static::class, 'login_page']);

        // login page - post response
        $app->post('/login', [static::class, 'login_action']); 

    }


    public function login_page(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    // Render login page on initial GET request.
    {
        $twig = Twig::fromRequest($request);
        $client_ip = $this->login_client_ip_resolve($request);

        // protection for abuse login requests
        if ($this->login_attempts_too_many($client_ip)) {
            return $this->response_429_too_many($response, $twig);
        }

        // detect language, use browser Accept-Language header info as a default
        $params = $request->getQueryParams();
        $lang = $params['lang'] ?? $this->browser_prefered_language(
            ['cs','en'],
            $request->getHeaderLine('Accept-Language'),
            'en',
            ['cs'=>'cz']
        );

        // render page
        $twig = Twig::fromRequest($request);
        return $twig->render($response, 'login-password.twig.html', [
            'lang' => $lang,
            'login_attempts_warning' => $this->login_attempts_warning($client_ip),
        ]);
    }


    public function login_action(ServerRequestInterface $request, ResponseInterface $response, array $args): ResponseInterface
    // Process password and optional TOTP authentication stages.
    {
        $twig = Twig::fromRequest($request);
        $client_ip = $this->login_client_ip_resolve($request);

        // protection for abuse login requests
        if ($this->login_attempts_too_many($client_ip)) {
            return $this->response_429_too_many($response, $twig);
        }

        try {
            $post = (object) $request->getParsedBody();

            // stage 1: verify login and password
            if (isset($post->login) && isset($post->password)) {
                // validate the form input
                if (!$this->validate_input($post)) {
                    // increment failed requests and ban if too many
                    if ($this->login_attempts_too_many_with_increment($client_ip)) {
                        return $this->response_429_too_many($response, $twig);
                    }
                    return $twig->render($response, static::LOGIN_TEMPLATE_PASSWORD, [
                        'lang' => $post->lang,
                        'error' => 'invalid_input',
                        'login_attempts_warning' => $this->login_attempts_warning($client_ip),
                    ]);
                }

                // verify login/password, get user data from LDAP
                $user = $this->user_authenticate($post->login, $post->password);

                // on invalid login, render the login page with an error
                if (!$user) {
                    // increment failed requests and ban if too many
                    if ($this->login_attempts_too_many_with_increment($client_ip)) {
                        return $this->response_429_too_many($response, $twig);
                    }
            
                    return $twig->render($response, static::LOGIN_TEMPLATE_PASSWORD, [
                        'lang' => $post->lang,
                        'error' => 'invalid_login',
                        'login_attempts_warning' => $this->login_attempts_warning($client_ip),
                    ]);
                }

                $this->log->info("Login authorization for {$post->login}", ['login'=>$post->login]);

                // verify TOTP secret has been set in use data, has minimal length and the length is a power of 2 [pow of 2: (($n & ($n-1)) == 0)]
                $n = strlen($user['totp_secret'] ?? ''); 
                if (static::LOGIN_USE_2FA && ( ($n<16) || (($n & ($n-1)) > 0) )) {
                    $this->log->warning("Invalid 2FA secret for user {$post->login}", ['login'=>$post->login]);
                    // show error
                    return $twig->render($response, static::LOGIN_TEMPLATE_PASSWORD, [
                        'lang' => $post->lang,
                        'error' => 'invalid_tfa_secret',
                        'login_attempts_warning' => $this->login_attempts_warning($client_ip),
                    ]);
                }

                // if 2FA is enabled, render phase-2 page, else redirect to the target page
                if (static::LOGIN_USE_2FA) {
                    // retain authenticated state only in the shared cache
                    $login_challenge = $this->login_challenge_create(
                        $post->login,
                        $post->lang ?? 'en',
                        $user
                    );

                    // never expose the TOTP secret to the presentation layer
                    $template_user = $user;
                    unset($template_user['totp_secret']);
                    return $twig->render($response, static::LOGIN_TEMPLATE_2FA_TOTP, [
                        'lang' => $post->lang ?? 'en',
                        'user' => $template_user,
                        'login_challenge' => $login_challenge,
                    ]);
                } else {
                    // create authenticated state before reporting password-only success
                    $login = $post->login;
                    $this->session_start(
                        $request,
                        $user,
                        $this->session_post_sanitize($post),
                        NULL
                    );
                    $this->login_attempts_reset($client_ip);
                    $this->log->info("Login successful for {$login}", [
                        'login' => $login,
                        '2FA-mode' => 'disabled',
                    ]);

                    // redirect only after the session has been persisted
                    return $response
                        ->withHeader('Location', static::TARGET_ROUTE_PATH)
                        ->withStatus(302);  // 302-found
                }
            }

            // stage 2: 2FA TOTP code
            if (static::LOGIN_USE_2FA && isset($post->tfa_totp_code) && isset($post->login_challenge)) {
                if (!is_string($post->tfa_totp_code) || !is_string($post->login_challenge)) {
                    return $this->response_400_invalid($response, $twig, new \Exception('invalid login challenge'));
                }

                // recover the authenticated transition state without accepting client credentials
                $login_challenge = $post->login_challenge;
                $challenge_data = $this->login_challenge_get($login_challenge);
                if (!$challenge_data) {
                    $this->log->notice("Invalid or expired login challenge in 2FA phase");
                    return $this->response_400_invalid($response, $twig, new \Exception('invalid login challenge'));
                }

                $login = $challenge_data['login'];
                $user = $challenge_data['user'];
                $post->login = $login;
                $post->lang = $challenge_data['lang'];

                // count every submitted code atomically and revoke exhausted challenges
                $challenge_attempts = $this->login_challenge_attempt(
                    $login_challenge,
                    $challenge_data['expires_at']
                );
                if ($challenge_attempts === FALSE) {
                    throw new \RuntimeException('Cannot update login challenge attempt counter');
                }
                if ($challenge_attempts > static::LOGIN_CHALLENGE_ATTEMPTS_MAX) {
                    $this->login_challenge_revoke($login_challenge, $challenge_data['expires_at']);
                    return $this->response_429_too_many($response, $twig);
                }

                // verify TOTP code
                $totp = $this->totp_verify($user['totp_secret'], $post);

                // on invalid code, render the 2FA page with an error
                if (!$totp) {
                    // revoke the challenge when it reaches its independent attempt limit
                    if ($challenge_attempts >= static::LOGIN_CHALLENGE_ATTEMPTS_MAX) {
                        $this->login_challenge_revoke($login_challenge, $challenge_data['expires_at']);
                        return $this->response_429_too_many($response, $twig);
                    }

                    // protection for abuse login requests
                    if ($this->login_attempts_too_many_with_increment($client_ip)) {
                        return $this->response_429_too_many($response, $twig);
                    }
                    // render page with error
                    $template_user = $user;
                    unset($template_user['totp_secret']);
                    return $twig->render($response, static::LOGIN_TEMPLATE_2FA_TOTP, [
                        'lang' => $post->lang,
                        'login_challenge' => $login_challenge,
                        'user' => $template_user,
                        'error' => 'invalid_tfa_code',
                        'login_attempts_warning' => $this->login_attempts_warning($client_ip),
                    ]);
                }

                // atomically claim the valid challenge before creating any session state
                if (!$this->login_challenge_consume($login_challenge, $challenge_data['expires_at'])) {
                    $this->log->notice("Replayed login challenge in 2FA phase", ['login'=>$login]);
                    return $this->response_400_invalid($response, $twig, new \Exception('replayed login challenge'));
                }

                // all OK, create new session, reset login counter
                $this->session_start(
                    $request,
                    $user,
                    $this->session_post_sanitize($post),
                    $totp
                );
                $this->login_attempts_reset($client_ip);
                $this->log->info("Login successful for {$login}", ['login'=>$login, '2FA-mode'=>'TOTP/web']);

                // redirect to user-info page
                return $response
                    ->withHeader('Location', static::TARGET_ROUTE_PATH)
                    ->withStatus(302);  // 302-found
            }
            
        } catch (LDAPErrorException $e) {
            $this->log->error("LDAP error in login page processing", ['error'=>$e::class, 'message'=>$e->getMessage(), 'code'=>$e->getCode(), 'user'=>$login??($post->login??NULL)]);
            return $twig->render($response, static::LOGIN_TEMPLATE_PASSWORD, [
                'lang' => $post->lang ?? 'en',
                'error' => 'ldap_unavailable',
            ]);
        } catch (\Throwable $e) {
            // keep credentials, tokens, and one-time codes out of logs
            $safe_post = (array) ($post ?? []);
            unset($safe_post['password'], $safe_post['login_token'], $safe_post['login_challenge'], $safe_post['tfa_totp_code']);
            $this->log->critical("Error in login page processing", ['error'=>$e::class, 'message'=>$e->getMessage(), 'code'=>$e->getCode(), 'post'=>$safe_post, 'user'=>$login??($post->login??NULL)]);
            return $this->response_500_server_error($response, $twig, $e);
        }

        // this should not be reached and if it is, the request has been malformed
        return $this->response_400_invalid($response, $twig, new \Exception('invalid input'));
    }



    //----------------------------------------
    // private section
    //----------------------------------------

    protected abstract function validate_input(object $post): bool;
    // Abstract function for user input validation.


    protected abstract function user_authenticate(string $login, #[\SensitiveParameter] string $password): bool|array;
    // Abstract function for user authentication.
    // Returns:
    //   FALSE if the authentication has failed.
    //   assoc. array with user information
    //   note: for 2FA-TOTP to work, the array shall contain 'totp_secret' field


    protected abstract function totp_verify(string $totp_secret, object $post_data): \OTPHP\TOTP|null;
    // Abstract function for TOTP code verification.
    // Returns:
    //   \OTPHP\TOTP object if if the verification is successful, NULL if not.


    protected abstract function session_start(
        ServerRequestInterface $request,
        array $user,
        object $post,
        \OTPHP\TOTP|null $totp
    ): void;
    // start authenticated session state after all configured login factors succeed.
    // NULL TOTP means password-only authentication; a TOTP object means verified two-factor authentication.


    protected function session_post_sanitize(object $post): object
    // copy non-secret form context for session creation without credentials or bearer values.
    {
        $session_post = clone $post;
        unset(
            $session_post->password,
            $session_post->login_token,
            $session_post->login_challenge,
            $session_post->tfa_totp_code
        );
        return $session_post;
    }


    protected function login_challenge_create(string $login, string $lang, array $user): string
    // Create an opaque, expiring server-side transition from password authentication to TOTP.
    {
        if (static::LOGIN_CHALLENGE_TTL < 1 || static::LOGIN_CHALLENGE_ATTEMPTS_MAX < 1) {
            throw new \LogicException('Login challenge lifetime and attempt limit must be positive');
        }

        // bind the opaque identifier to authenticated state without retaining the password
        $login_challenge = bin2hex(random_bytes(32));
        $challenge_data = [
            'login' => $login,
            'lang' => $lang,
            'user' => $user,
            'expires_at' => time() + static::LOGIN_CHALLENGE_TTL,
        ];

        // add is atomic so an identifier can never replace an existing challenge
        if (!$this->cache->add(
            $this->login_challenge_key($login_challenge, 'data'),
            $challenge_data,
            static::LOGIN_CHALLENGE_TTL
        )) {
            throw new \RuntimeException('Cannot store login challenge');
        }

        return $login_challenge;
    }


    protected function login_challenge_get(string $login_challenge): ?array
    // Load and validate one unexpired server-side login challenge.
    {
        if (!preg_match('/\A[0-9a-f]{64}\z/D', $login_challenge)) return NULL;

        // require a complete cache record before trusting any retained authentication state
        $key = $this->login_challenge_key($login_challenge, 'data');
        if (!$this->cache->get($key, $challenge_data) ||
            !is_array($challenge_data) ||
            !is_string($challenge_data['login'] ?? NULL) ||
            !is_string($challenge_data['lang'] ?? NULL) ||
            !is_array($challenge_data['user'] ?? NULL) ||
            !is_string($challenge_data['user']['totp_secret'] ?? NULL) ||
            !is_int($challenge_data['expires_at'] ?? NULL)
        ) {
            $this->cache->delete($key);
            return NULL;
        }

        // enforce the application timestamp even if cache expiry is delayed
        if ($challenge_data['expires_at'] <= time()) {
            $this->login_challenge_revoke($login_challenge, $challenge_data['expires_at']);
            return NULL;
        }

        return $challenge_data;
    }


    protected function login_challenge_attempt(string $login_challenge, int $expires_at): int|false
    // Count one TOTP submission atomically for the lifetime of its challenge.
    {
        return $this->cache->increment(
            $this->login_challenge_key($login_challenge, 'attempts'),
            1,
            1,
            max(1, $expires_at - time())
        );
    }


    protected function login_challenge_consume(string $login_challenge, int $expires_at): bool
    // Atomically claim one verified challenge and delete its retained authentication state.
    {
        if ($expires_at <= time()) {
            $this->login_challenge_revoke($login_challenge, $expires_at);
            return FALSE;
        }

        $claimed = $this->cache->add(
            $this->login_challenge_key($login_challenge, 'used'),
            TRUE,
            max(1, $expires_at - time())
        );
        if (!$claimed) return FALSE;

        // remove sensitive cached state after establishing the replay marker
        $this->login_challenge_delete($login_challenge);
        return TRUE;
    }


    protected function login_challenge_revoke(string $login_challenge, int $expires_at): void
    // Make an expired or exhausted challenge unusable and discard its retained state.
    {
        $this->cache->add(
            $this->login_challenge_key($login_challenge, 'used'),
            TRUE,
            max(1, $expires_at - time())
        );
        $this->login_challenge_delete($login_challenge);
    }


    protected function login_challenge_delete(string $login_challenge): void
    // Delete the sensitive record and attempt counter while preserving the replay marker.
    {
        $this->cache->delete($this->login_challenge_key($login_challenge, 'data'));
        $this->cache->delete($this->login_challenge_key($login_challenge, 'attempts'));
    }


    protected function login_challenge_key(string $login_challenge, string $part): string
    // Derive a cache key without exposing the bearer challenge in cache administration output.
    {
        return 'login-challenges/' . hash('sha256', $login_challenge) . '/' . $part;
    }


    protected function login_attempts_too_many(string $ip_address): bool
    // Abuse login protection: check if the client should be banned based on the number of invalid requests.
    {
        if (!static::LOGIN_ATTEMPTS_TRACKING) return FALSE;

        return ($this->login_attempts_get($ip_address) >= static::LOGIN_ATTEMPTS_MAX);
    }


    protected function login_attempts_too_many_with_increment(string $ip_address): bool
    // Abuse login protection: check if the client should be banned based on the number of invalid requests.
    // Make an increment and eval the result.
    {
        if (!static::LOGIN_ATTEMPTS_TRACKING) return FALSE;

        if (static::LOGIN_ATTEMPTS_INTERVAL < 1 || static::LOGIN_ATTEMPTS_MAX < 1) {
            throw new \LogicException('Login attempt interval and limit must be positive');
        }

        // Memcached applies expiry only when creating the counter, producing a fixed window
        $login_attempts = $this->cache->increment(
            $this->login_attempts_key($ip_address),
            1,
            1,
            static::LOGIN_ATTEMPTS_INTERVAL
        );
        if ($login_attempts === FALSE) {
            throw new \RuntimeException('Cannot update login attempt counter');
        }

        return ($login_attempts >= static::LOGIN_ATTEMPTS_MAX);
    }


    protected function login_attempts_warning(string $ip_address): bool
    // Abuse login protection: give a ban warning.
    {
        if (!static::LOGIN_ATTEMPTS_TRACKING) return FALSE;

        return ($this->login_attempts_get($ip_address) >= static::LOGIN_ATTEMPTS_MAX - 1);
    }


    protected function login_attempts_reset(string $ip_address): void
    // Abuse login protection: remove the fixed-window counter after authentication.
    {
        if (!static::LOGIN_ATTEMPTS_TRACKING) return;

        $this->cache->delete($this->login_attempts_key($ip_address));
    }


    protected function login_client_ip_resolve(ServerRequestInterface $request): string
    // Resolve the same authoritative client identity used by network authorization middleware.
    {
        if (!static::LOGIN_ATTEMPTS_TRACKING) return '';
        if ($this->config === NULL || !method_exists($this->config, 'get')) {
            throw new \RuntimeException('Login attempt tracking requires a configuration service');
        }

        $this->client_ip_resolver ??= new ClientIpResolver($this->config);
        return $this->client_ip_resolver->resolve($request)->humanReadable();
    }


    protected function login_attempts_get(string $ip_address): int
    // Load and validate the current fixed-window login failure count.
    {
        if (!$this->cache->get($this->login_attempts_key($ip_address), $login_attempts)) return 0;

        if (is_string($login_attempts) && preg_match('/^-?\d+$/', $login_attempts)) {
            $login_attempts = (int) $login_attempts;
        }

        if (!is_int($login_attempts) || $login_attempts < 0) {
            throw new \RuntimeException('Invalid login attempt counter');
        }

        return $login_attempts;
    }


    protected function login_attempts_key(string $ip_address): string
    // Derive a bounded cache key without exposing the client address in administration output.
    {
        return 'login-attempts/' . hash('sha256', $ip_address);
    }

}
