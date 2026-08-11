<?php

namespace SlimApp\Services;

use Opis\JsonSchema\Errors\ErrorFormatter;


abstract class AbstractService
// Logging service based on Monolog library.
// It can do whatever Monolog can.
{
    protected const USE_CONFIGURAION = TRUE;
    protected const CONFIG_SCHEMA = NULL;

    protected ?ConfigService $config = NULL;


    public final function __construct(?ConfigService $config = NULL)
    // Validate and retain service configuration before initialization.
    {
        if (static::USE_CONFIGURAION) {
            if (!$config) throw new \RuntimeException('Configuration is required for '.static::class);
            if (!static::CONFIG_SCHEMA) throw new \RuntimeException('Configuration schema for '.static::class.' is not given.');

            $schema_path = realpath(__DIR__ . '/../../' . static::CONFIG_SCHEMA);
            if (!$schema_path || !is_file($schema_path)) throw new \RuntimeException("Configuration schema for ".static::class." is missing.");

            $schema_json = file_get_contents($schema_path);
            if ($schema_json === FALSE) throw new \RuntimeException("Configuration schema for ".static::class." cannot be read.");
            $res = $config->validate($schema_json);
            if (!$res->isValid()) {
                throw new \RuntimeException('Invalid config for '.static::class.': '.implode(';',(new ErrorFormatter())->formatFlat($res->error())));
            }
        }

        $this->config = $config ?? new ConfigService([]);

        $this->initialize();
    }

    protected abstract function initialize();

}
