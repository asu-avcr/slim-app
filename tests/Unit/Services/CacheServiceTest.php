<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\CacheService;
use SlimApp\Services\ConfigService;


class FakeMemcachedClient
// In-memory Memcached test double implementing the cache read contract.
{
    public array $options = [];
    public array $servers = [];

    /** @param array<string, mixed> $values */
    public function __construct(private array $values = [])
    // Seed the fake client with fully namespaced cache values.
    {
    }


    private int $result_code = \Memcached::RES_SUCCESS;
    private ?int $forced_result_code = NULL;


    public function setOption(int $option, mixed $value): bool
    // Retain one client option so initialization behavior can be asserted.
    {
        $this->options[$option] = $value;
        return TRUE;
    }


    public function addServer(string $host, int $port): bool
    // Retain one configured server without opening an external connection.
    {
        $this->servers[] = [$host, $port];
        return TRUE;
    }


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


    public function add(string $key, mixed $value, int $expiration = 0): bool
    // Store a value only when its key is absent, matching Memcached add semantics.
    {
        if (array_key_exists($key, $this->values)) {
            $this->result_code = \Memcached::RES_NOTSTORED;
            return FALSE;
        }

        $this->values[$key] = $value;
        $this->result_code = \Memcached::RES_SUCCESS;
        return TRUE;
    }


    public function increment(
        string $key,
        int $offset = 1,
        int $initial_value = 0,
        int $expiration = 0
    ): int|false
    // Increment an existing integer or initialize a missing counter.
    {
        if (!array_key_exists($key, $this->values)) {
            $this->values[$key] = $initial_value;
        } else {
            $this->values[$key] += $offset;
        }

        $this->result_code = \Memcached::RES_SUCCESS;
        return $this->values[$key];
    }


    public function getResultCode(): int
    // Return the result code from the most recent operation.
    {
        if ($this->forced_result_code !== NULL) {
            $result_code = $this->forced_result_code;
            $this->forced_result_code = NULL;
            return $result_code;
        }

        return $this->result_code;
    }


    public function result_fail_next(int $result_code): void
    // Override the next reported result to model a Memcached service failure.
    {
        $this->forced_result_code = $result_code;
    }


    public function delete(string $key): bool
    // Delete a value and report an ordinary miss when it does not exist.
    {
        if (!array_key_exists($key, $this->values)) {
            $this->result_code = \Memcached::RES_NOTFOUND;
            return FALSE;
        }

        unset($this->values[$key]);
        $this->result_code = \Memcached::RES_SUCCESS;
        return TRUE;
    }
}




class InitializableCacheService extends CacheService
// Replace only Memcached construction so initialization remains fully testable.
{
    public static FakeMemcachedClient $client;


    protected function memcached_create(): object
    // Return the client selected by the current initialization test.
    {
        return static::$client;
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


    public function test_initialize_enables_binary_protocol_before_registering_server(): void
    // Verify increment-with-initial-value is supported by the configured Memcached client.
    {
        $this->memcached_replace(NULL);
        InitializableCacheService::$client = new FakeMemcachedClient();

        new InitializableCacheService(new ConfigService([
            'namespace' => 'unit-tests',
            'memcached_host' => 'cache.example.test',
            'memcached_port' => 11212,
        ], NULL));

        self::assertTrue(
            InitializableCacheService::$client->options[\Memcached::OPT_BINARY_PROTOCOL]
        );
        self::assertSame(
            [['cache.example.test', 11212]],
            InitializableCacheService::$client->servers
        );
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


    public function test_add_does_not_replace_an_existing_value(): void
    // Verify callers can atomically claim a cache key only once.
    {
        $service = $this->service_create(new FakeMemcachedClient());

        self::assertTrue($service->add('claim', 'first', 60));
        self::assertFalse($service->add('claim', 'second', 60));
        self::assertTrue($service->get('claim', $value));
        self::assertSame('first', $value);
    }


    public function test_increment_initializes_and_updates_counter(): void
    // Verify an absent counter starts at the requested initial value and then increments atomically.
    {
        $service = $this->service_create(new FakeMemcachedClient());

        self::assertSame(1, $service->increment('attempts', 1, 1, 60));
        self::assertSame(2, $service->increment('attempts', 1, 1, 60));
    }


    public function test_unexpected_memcached_result_is_observable(): void
    // Verify infrastructure failures cannot be mistaken for ordinary cache misses.
    {
        $client = new FakeMemcachedClient();
        $service = $this->service_create($client);
        $client->result_fail_next(\Memcached::RES_SERVER_ERROR);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Unexpected Memcached result code');

        $service->get('missing', $value);
    }


    public function test_delete_missing_key_is_an_ordinary_miss(): void
    // Verify reset operations can remove an already absent counter without a service error.
    {
        $service = $this->service_create(new FakeMemcachedClient());

        self::assertFalse($service->delete('missing'));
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
