<?php

namespace SlimApp\Objects;

use SlimApp\Services\ConfigService;


class MemcachedSession extends AbstractSession
// Session object that uses memcached for storing the content.
{
    protected const USE_CONFIGURAION = FALSE;
    protected const CONFIG_SCHEMA = NULL;

    protected \Memcached $memcached;
    protected string $namespace;


    protected function initialize(?string $session_token, ConfigService $config)
    // Configure the Memcached endpoint and isolated session namespace.
    {
        $namespace = $config->get('cache.namespace');
        if (!is_string($namespace) || $namespace === '') {
            throw new \RuntimeException('Missing configuration option: cache.namespace');
        }
        $host = $config->get('cache.memcached_host') ?? 'localhost';
        $port = $config->get('cache.memcached_port') ?? 11211;
        if (!is_string($host) || $host === '') {
            throw new \RuntimeException('Invalid configuration option: cache.memcached_host');
        }
        if (!is_int($port) || $port < 1 || $port > 65535) {
            throw new \RuntimeException('Invalid configuration option: cache.memcached_port');
        }

        $this->memcached = new \Memcached();
        if (!$this->memcached->addServer(
            $host,
            $port
        )) {
            throw new \RuntimeException('Cannot configure Memcached session server.');
        }

        $this->namespace = $namespace . '/session';
    }


    protected function create_token(array $value): string
    // Create a cryptographically unpredictable session identifier.
    {
        return bin2hex(random_bytes(32));
    }


    public function content_decode(string $session_token)
    {
        $this->token = $session_token;
        $value = $this->memcached->get($this->namespace.'/'.$this->token);

        $errno = $this->memcached->getResultCode();
        if (!in_array($errno, [\Memcached::RES_SUCCESS,\Memcached::RES_NOTFOUND]) ) throw new \Exception('cannot retrieve memcached session');

        $this->value = $value ? $value : NULL;
    }


    public function content_encode(): string
    {
        $this->memcached->set($this->namespace.'/'.$this->token, $this->value, $this->ttl ? time()+$this->ttl : 0);
        if ($this->memcached->getResultCode() != \Memcached::RES_SUCCESS) throw new \Exception('cannot store memcached session');

        return $this->token;
    }


    public function validate(): bool
    {
        return $this->token && $this->value;
    }


}
