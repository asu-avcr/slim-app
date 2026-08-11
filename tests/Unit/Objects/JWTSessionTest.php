<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Objects;

use PHPUnit\Framework\TestCase;
use SlimApp\Objects\JWTSession;
use SlimApp\Services\ConfigService;


class JWTSessionTest extends TestCase
// Unit tests for signed JWT session creation and validation.
{
    private const SECRET = 'unit-test-secret-key-with-at-least-32-bytes';


    private function config_create(string $secret = self::SECRET): ConfigService
    // Create valid isolated JWT session configuration.
    {
        return new ConfigService([
            'application' => [
                'session' => [
                    'jwt_secret_key' => $secret,
                    'jwt_algorithm' => 'HS256',
                    'ttl' => 60,
                    'autorefresh' => FALSE,
                ],
            ],
        ], NULL);
    }


    public function test_new_session_encodes_and_decodes_signed_content(): void
    // Verify a new logical session can be transported and reconstructed.
    {
        $session = new JWTSession(NULL, $this->config_create());
        $session->new([
            'user' => 'alice',
            'roles' => ['reader'],
        ]);

        $encoded = $session->content_encode();
        $decoded = new JWTSession('Bearer ' . $encoded, $this->config_create());

        self::assertFalse($session->null);
        self::assertTrue($decoded->validate());
        self::assertFalse($decoded->null);
        self::assertSame('alice', $decoded->user);
        self::assertSame(['reader'], $decoded->roles);
        self::assertGreaterThan(time(), $decoded->value['exp']);
    }


    public function test_missing_bearer_prefix_is_rejected(): void
    // Verify only the documented Authorization representation is accepted.
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('invalid auth header');

        new JWTSession('not-a-bearer-token', $this->config_create());
    }


    public function test_invalid_signature_is_rejected(): void
    // Verify a token signed with another key cannot create a session.
    {
        $other_session = new JWTSession(NULL, $this->config_create(
            'another-unit-test-secret-key-at-least-32-bytes'
        ));
        $other_session->new(['user' => 'mallory']);

        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('invalid auth header');

        new JWTSession('Bearer ' . $other_session->content_encode(), $this->config_create());
    }


    public function test_bearer_scheme_is_case_insensitive(): void
    // Verify the HTTP authentication scheme follows RFC case-insensitive matching.
    {
        $session = new JWTSession(NULL, $this->config_create());
        $session->new(['user' => 'alice']);

        $decoded = new JWTSession('bearer ' . $session->content_encode(), $this->config_create());

        self::assertTrue($decoded->validate());
        self::assertSame('alice', $decoded->user);
    }


    public function test_missing_secret_configuration_is_rejected(): void
    // Verify invalid JWT configuration fails before token processing.
    {
        $config = new ConfigService([
            'application' => [
                'session' => [],
            ],
        ], NULL);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new JWTSession(NULL, $config);
    }
}
