<?php

namespace SlimApp\Objects;

use Firebase\JWT\JWT;
use Firebase\JWT\Key;
use SlimApp\Services\ConfigService;


class JWTSession extends AbstractSession
// Session object based on JWT (JSON Web Token).
{
    protected const USE_CONFIGURAION = TRUE;
    protected const CONFIG_SCHEMA = 'schemas/jwt-session.json';
    protected const DEFAULT_JWT_ALGORITHM = 'HS512';
    protected const DEFAULT_SESSION_TTL = 120;

    protected string $jwt_secret_key;
    protected string $jwt_algorithm;


    public function initialize(?string $session_token, ConfigService $config)
    // Load and verify the JWT session settings needed for token processing.
    {
        $this->jwt_secret_key = $config->get('application.session.jwt_secret_key') ?? '';
        $this->jwt_algorithm  = $config->get('application.session.jwt_algorithm') ?? static::DEFAULT_JWT_ALGORITHM;
        if (!$this->jwt_secret_key) throw new \RuntimeException('Missing configuration option: application.session.jwt_secret_key');
    }


    protected function create_token(array $value): string
    // Encode new session content into a signed JWT.
    {
        $content = array_merge($value, [
            'iat' => time(),
            'exp' => time() + $this->ttl,
        ]);
        return JWT::encode($content, $this->jwt_secret_key, $this->jwt_algorithm);
    }


    public function content_decode(string $session_token)
    // Obtain and decode the content of the session from the storage.
    {
        // require one Bearer credential and reject malformed input before decoding
        $auth_parts = preg_split('/\\s+/', trim($session_token), 2);
        $auth_method = $auth_parts[0] ?? NULL;
        $auth_token = $auth_parts[1] ?? NULL;

        if (!is_string($auth_method) || strcasecmp($auth_method, 'Bearer') !== 0 || empty($auth_token)) {
            throw new \Exception('invalid auth header');
        }

        // decode $auth_token and check the signature
        try {
            // note: JWT::decode returns a PHP object (stdClass)
            $this->token = $auth_token;
            $this->value = (array)JWT::decode($auth_token, new Key($this->jwt_secret_key, $this->jwt_algorithm));
        } catch (\Exception $e) {
            throw new \Exception('invalid auth header');
        }
    }


    public function content_encode(): string
    // Encode the current session value into a fresh signed JWT.
    {
        return $this->create_token($this->value ?? []);
    }


    public function validate(): bool
    {
        return !empty($this->value) && ($this->value['exp']??0 > time());
    }


}

