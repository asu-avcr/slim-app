<?php

namespace SlimApp\Services;


const MEMCACHED_SUCCESS     = \Memcached::RES_SUCCESS;
const MEMCACHED_NOTFOUND    = \Memcached::RES_NOTFOUND;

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
            self::$memcached = new \Memcached();
            $res = self::$memcached->addServer($this->config->get('memcached_host') ?? 'localhost', $this->config->get('memcached_port') ?? 11211);
            if (!$res) throw new \RuntimeException("Cannot use memcached service for server {$this->config->get('memcached_host')}:{$this->config->get('memcached_port')}");
        }
    }


    //---------------------------------------------------------
    // protected/private
    //---------------------------------------------------------

    protected function check_result_code(array $allowed_result_codes): int
    {
        $result = self::$memcached->getResultCode();
        if (!in_array($result, $allowed_result_codes)) {
            // log error
        }
        return $result;
    }


    //---------------------------------------------------------
    // public
    //---------------------------------------------------------


    public function set(string $key, mixed $value, int $expiration = 0): bool
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->set($this->namespace . $key, $value, $expiration ? time()+$expiration : 0);
        $result = $this->check_result_code([MEMCACHED_SUCCESS]);
        return ($result == MEMCACHED_SUCCESS);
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
    {
        if (!self::$memcached) throw new \Exception("SlimApp\Services\CacheService has been used without configuration");

        self::$memcached->delete($this->namespace . $key);
        $result = $this->check_result_code([MEMCACHED_SUCCESS]);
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

