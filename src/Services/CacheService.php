<?php

namespace SlimApp\Services;


const MEMCACHED_SUCCESS     = \Memcached::RES_SUCCESS;
const MEMCACHED_NOTFOUND    = \Memcached::RES_NOTFOUND;
const MEMCACHED_NOTSTORED   = \Memcached::RES_NOTSTORED;

class CacheService extends AbstractService
{
    const CONFIG_SCHEMA = 'schemas/cache.json';

    protected static $memcached = NULL;
    protected string $namespace = '';

    public function initialize() 
    {
        if (empty($this->config->get('namespace'))) throw new \RuntimeException("Empty namespace in ".static::class);

        $this->namespace = str_ends_with($this->config->get('namespace'),'/') ? $this->config->get('namespace') : $this->config->get('namespace').'/';

        if (!self::$memcached) {
            self::$memcached = $this->memcached_create();
            $res = self::$memcached->setOption(\Memcached::OPT_BINARY_PROTOCOL, TRUE);
            if (!$res) throw new \RuntimeException('Cannot enable the Memcached binary protocol');

            $res = self::$memcached->addServer($this->config->get('memcached_host') ?? 'localhost', $this->config->get('memcached_port') ?? 11211);
            if (!$res) throw new \RuntimeException("Cannot use memcached service for server {$this->config->get('memcached_host')}:{$this->config->get('memcached_port')}");
        }
    }


    //---------------------------------------------------------
    // protected/private
    //---------------------------------------------------------

    protected function memcached_create(): object
    // Create the shared client through one testable boundary before configuring its protocol.
    {
        return new \Memcached();
    }

    protected function check_result_code(array $allowed_result_codes): int
    // Return an expected Memcached result or raise an observable service failure.
    {
        $result = self::$memcached->getResultCode();
        if (!in_array($result, $allowed_result_codes, TRUE)) {
            throw new \RuntimeException("Unexpected Memcached result code $result");
        }
        return $result;
    }


    //---------------------------------------------------------
    // public
    //---------------------------------------------------------


    public function set(string $key, mixed $value, int $expiration = 0): bool
    // Store or replace a namespaced cache value.
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->set($this->namespace . $key, $value, $expiration ? time()+$expiration : 0);
        $result = $this->check_result_code([MEMCACHED_SUCCESS]);
        return ($result == MEMCACHED_SUCCESS);
    }


    public function add(string $key, mixed $value, int $expiration = 0): bool
    // Atomically store a namespaced cache value only when its key does not exist.
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->add($this->namespace . $key, $value, $expiration ? time()+$expiration : 0);
        $result = $this->check_result_code([MEMCACHED_SUCCESS, MEMCACHED_NOTSTORED]);
        return ($result == MEMCACHED_SUCCESS);
    }


    public function increment(string $key, int $offset = 1, int $initial_value = 0, int $expiration = 0): int|false
    // Atomically increment a namespaced integer, creating it with the initial value when absent.
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        $value = self::$memcached->increment(
            $this->namespace . $key,
            $offset,
            $initial_value,
            $expiration ? time()+$expiration : 0
        );
        $result = $this->check_result_code([MEMCACHED_SUCCESS]);
        return ($result == MEMCACHED_SUCCESS) ? $value : FALSE;
    }


    public function get(string $key, &$value): bool
    // Read a namespaced cache value and distinguish a hit from a missing key.
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        $value = self::$memcached->get($this->namespace . $key);
        $result = $this->check_result_code([MEMCACHED_SUCCESS,MEMCACHED_NOTFOUND]);
        return ($result == MEMCACHED_SUCCESS);
    }


    public function delete(string $key): bool
    // Delete a namespaced cache value while treating an absent key as an ordinary miss.
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->delete($this->namespace . $key);
        $result = $this->check_result_code([MEMCACHED_SUCCESS, MEMCACHED_NOTFOUND]);
        return ($result == MEMCACHED_SUCCESS);
    }


    public function touch(string $key, int $expiration)
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->touch($this->namespace . $key, $expiration ? time()+$expiration : 0);
        $result = $this->check_result_code([MEMCACHED_SUCCESS,MEMCACHED_NOTFOUND]);
        return ($result == MEMCACHED_SUCCESS);
    }


    public function exists(string $key): bool
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->get($this->namespace . $key);
        $result = $this->check_result_code([MEMCACHED_SUCCESS,MEMCACHED_NOTFOUND]);
        return ($result == MEMCACHED_SUCCESS);
    }


}
