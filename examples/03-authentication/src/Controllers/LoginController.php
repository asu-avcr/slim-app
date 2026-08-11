<?php

declare(strict_types=1);

namespace SlimAppExample\Authentication\Controllers;

use OTPHP\TOTP;
use Psr\Http\Message\ServerRequestInterface;
use SlimApp\Controllers\AbstractLoginController;
use SlimApp\Objects\AbstractSession;


class LoginController extends AbstractLoginController
// Adapt the reusable login flow to one sanitized demonstration identity.
{
    const LOGIN_ATTEMPTS_TRACKING = TRUE;
    const LOGIN_ATTEMPTS_INTERVAL = 900;
    const LOGIN_ATTEMPTS_MAX = 4;
    const LOGIN_USE_2FA = TRUE;
    const LOGIN_CHALLENGE_TTL = 300;
    const LOGIN_CHALLENGE_ATTEMPTS_MAX = 5;
    const TARGET_ROUTE_PATH = '/account';


    protected function validate_input(object $post): bool
    // Require bounded credential strings and the supported language value.
    {
        return is_string($post->login ?? NULL)
            && preg_match('/\A[a-z0-9._-]{1,64}\z/iD', $post->login) === 1
            && is_string($post->password ?? NULL)
            && strlen($post->password) >= 1
            && strlen($post->password) <= 1024
            && in_array($post->lang ?? NULL, ['en'], TRUE);
    }


    protected function user_authenticate(
        string $login,
        #[\SensitiveParameter] string $password
    ): bool|array
    // Verify the demonstration password hash and return the minimum authentication projection.
    {
        $configured_login = $this->config->get('demo_user.login');
        $password_hash = $this->config->get('demo_user.password_hash');
        if (!is_string($configured_login)
            || !is_string($password_hash)
            || !hash_equals($configured_login, $login)
            || !password_verify($password, $password_hash)) {
            return FALSE;
        }

        return [
            'id' => $configured_login,
            'display_name' => $this->config->get('demo_user.display_name'),
            'totp_secret' => $this->config->get('demo_user.totp_secret'),
        ];
    }


    protected function totp_verify(string $totp_secret, object $post_data): ?TOTP
    // Verify one six-digit time-based code and return its assurance object on success.
    {
        $code = $post_data->tfa_totp_code ?? NULL;
        if (!is_string($code) || preg_match('/\A[0-9]{6}\z/D', $code) !== 1) return NULL;

        $totp = TOTP::create($totp_secret);
        return $totp->verify($code) ? $totp : NULL;
    }


    protected function session_start(
        ServerRequestInterface $request,
        array $user,
        object $post,
        ?TOTP $totp
    ): void
    // Persist only non-secret identity and authentication assurance after both factors succeed.
    {
        $session = $request->getAttribute('session');
        if (!$session instanceof AbstractSession || $totp === NULL) {
            throw new \RuntimeException('A verified TOTP session is required.');
        }

        // The password, TOTP code, bearer challenge, and TOTP secret never enter session data.
        $session->new([
            'user_id' => $user['id'],
            'display_name' => $user['display_name'],
            'lang' => $post->lang,
            'authentication_method' => 'password+totp',
            'mfa_verified' => TRUE,
            'authenticated_at' => time(),
        ]);
    }
}
