<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\CacheService;
use SlimApp\Services\ConfigService;


class FakeMemcachedClient
// In-memory Memcached test double implementing the cache read contract.
{
    /** @param array<string, mixed> $values */
    public function __construct(private array $values = [])
    // Seed the fake client with fully namespaced cache values.
    {
    }


    private int $result_code = \Memcached::RES_SUCCESS;


    public function get(string $key): mixed
    // Return a seeded value and expose the matching Memcached result code.
    {
        if (!array_key_exists($key, $this->values)) {
            $this->result_code = \Memcached::RES_NOTFOUND;
            return FALSE;
        }

        $this->result_code = \Memcached::RES_SUCCESS;
        return $this->values[$key];
    }


    public function getResultCode(): int
    // Return the result code from the most recent operation.
    {
        return $this->result_code;
    }
}




class CacheServiceTest extends TestCase
// Unit tests for cache configuration and namespaced reads.
{
    protected function tearDown(): void
    // Reset the shared client so each test and later suite starts isolated.
    {
        $this->memcached_replace(NULL);
    }


    private function memcached_replace(?object $client): void
    // Replace the service's shared client with a deterministic test double.
    {
        $property = new \ReflectionProperty(CacheService::class, 'memcached');
        $property->setValue(NULL, $client);
    }


    private function service_create(FakeMemcachedClient $client): CacheService
    // Create a cache service without opening an external Memcached connection.
    {
        $this->memcached_replace($client);

        return new CacheService(new ConfigService([
            'namespace' => 'unit-tests',
            'memcached_host' => 'localhost',
            'memcached_port' => 11211,
        ], NULL));
    }


    public function test_get_returns_true_and_assigns_value_for_cache_hit(): void
    // Verify a successful namespaced read returns the stored value.
    {
        $service = $this->service_create(new FakeMemcachedClient([
            'unit-tests/example' => ['id' => 42],
        ]));

        $found = $service->get('example', $value);

        self::assertTrue($found);
        self::assertSame(['id' => 42], $value);
    }


    public function test_get_returns_false_for_missing_key(): void
    // Verify an ordinary cache miss is not reported as a service failure.
    {
        $service = $this->service_create(new FakeMemcachedClient());

        $found = $service->get('missing', $value);

        self::assertFalse($found);
        self::assertFalse($value);
    }


    public function test_invalid_memcached_port_is_rejected(): void
    // Verify the cache schema validates the same port identifier used by the service.
    {
        $this->memcached_replace(new FakeMemcachedClient());

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new CacheService(new ConfigService([
            'namespace' => 'unit-tests',
            'memcached_port' => 'not-a-port',
        ], NULL));
    }
}
