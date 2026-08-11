<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Objects;

use PHPUnit\Framework\TestCase;
use SlimApp\Objects\MemcachedSession;
use SlimApp\Services\ConfigService;


class InspectableMemcachedSession extends MemcachedSession
// Test facade exposing token generation without storing session content.
{
    public function token_create(): string
    // Create one identifier through the production implementation.
    {
        return $this->create_token([]);
    }
}




class MemcachedSessionTest extends TestCase
// Unit tests for Memcached-backed session identifiers.
{
    public function test_new_identifiers_have_256_bits_of_random_input(): void
    // Verify generated identifiers are fixed-length hexadecimal and do not repeat.
    {
        $session = new InspectableMemcachedSession(NULL, new ConfigService([
            'cache' => [
                'namespace' => 'unit-tests',
                'memcached_host' => 'localhost',
                'memcached_port' => 11211,
            ],
        ], NULL));

        $tokens = [];
        for ($i = 0; $i < 32; $i++) {
            $tokens[] = $session->token_create();
        }

        self::assertCount(32, array_unique($tokens));
        foreach ($tokens as $token) {
            self::assertMatchesRegularExpression('/^[0-9a-f]{64}$/', $token);
        }
    }


    public function test_invalid_session_ttl_is_rejected(): void
    // Verify an invalid lifetime cannot create immediately expired or persistent cookies.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid session TTL');

        new InspectableMemcachedSession(NULL, new ConfigService([
            'application' => [
                'session' => [
                    'ttl' => -1,
                ],
            ],
            'cache' => [
                'namespace' => 'unit-tests',
            ],
        ], NULL));
    }


    public function test_invalid_memcached_port_is_rejected(): void
    // Verify endpoint validation occurs before configuring the client.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('cache.memcached_port');

        new InspectableMemcachedSession(NULL, new ConfigService([
            'cache' => [
                'namespace' => 'unit-tests',
                'memcached_port' => 70000,
            ],
        ], NULL));
    }
}
