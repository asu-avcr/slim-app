<?php

namespace SlimApp\Services;

use Opis\JsonSchema\{Validator,ValidationResult,Errors\ErrorFormatter};

use function SlimApp\Utils\json_array_to_object;

// load the function dependency for direct class usage because PSR-4 does not autoload functions
require_once __DIR__ . '/../Utils/Utils.php';


class ConfigService
// ConfigService loads a YAML configuration file, validates its content
// against both given application schema and an internal SlimApp schema 
// and exposes the configuration through path-based lookup.
// Eg. $config->get('name of the property in the yaml file')
// Params:
//   $config_file - path to the configuration file (required)
//   $config_schema - path to the configuration file JSON schema (optional)
// Note: $config_schema is optional, it may be used to validate the application 
// configuration options. Service subsections are validated when their services initialize.
{
    const CONFIG_SCHEMA = 'schemas/config.json';

    private array $config = [];
    public bool $debug = FALSE;

    public function __construct(string|array $config_file, ?string $config_schema='default')
    // Load configuration and enforce shared plus optional application constraints.
    {
        if (is_array($config_file)) {
            // configuration given directly as array
            $this->config = $config_file;
        } else {
            // load configuration from file
            if (!is_file($config_file)) {
                throw new \RuntimeException("Invalid config file - $config_file");
            }
            if (!function_exists('yaml_parse_file')) {
                throw new \RuntimeException('The YAML extension is required to load configuration files.');
            }

            $config_data = yaml_parse_file($config_file);
            if (!is_array($config_data)) {
                throw new \RuntimeException("Invalid config file - $config_file");
            }
            $this->config = $config_data;
        }

        // validate full configurations against the internal schema and any application schema
        $schema_paths = [];
        if ($config_schema !== NULL) {
            $internal_schema = realpath(__DIR__ . '/../../' . static::CONFIG_SCHEMA);
            if (!$internal_schema) {
                throw new \RuntimeException('Internal configuration schema is missing.');
            }
            $schema_paths[] = $internal_schema;
            if ($config_schema !== 'default') {
                $schema_paths[] = $config_schema;
            }
        }

        foreach ($schema_paths as $schema_path) {
            if (!is_file($schema_path)) {
                throw new \RuntimeException("Invalid application config schema - $schema_path");
            }

            // reject configuration that violates either shared or application constraints
            $schema_json = file_get_contents($schema_path);
            if ($schema_json === FALSE) {
                throw new \RuntimeException("Cannot read application config schema - $schema_path");
            }
            $res = $this->validate($schema_json);
            if (!$res->isValid()) {
                throw new \RuntimeException('Invalid config for '.static::class.': '.implode(';',(new ErrorFormatter())->formatFlat($res->error())));
            }
        }

        // make shortcut for debug
        $this->debug = $this->config['application']['debug'] ?? FALSE;
    }


    public function validate(string $schema_json): ValidationResult
    // Validate configuration data against given schema
    {
        $config_obj = json_array_to_object($this->config);

        $validator = new Validator();

        // validate configuration data against schema
        $validation_result = $validator->validate(
            $config_obj, $schema_json
        );

        return $validation_result;
    }


    public function get(string $path, mixed $default = null): mixed
    // Get a configuration value by path, eg. 'database.host'
    {
        $value = $this->config;
        foreach (explode('.', $path) as $segment) {
            if (!is_array($value) || !array_key_exists($segment, $value)) {
                return $default;
            }
            $value = $value[$segment];
        }
        return $value;
    }


    public function subsection(string $path): static
    // Return one array-valued configuration subsection as an isolated service config.
    {
        $value = $this->get($path) ?? [];
        if (is_array($value)) {
            return new static($value, NULL);
        }
        return new static([]);
    }

}
