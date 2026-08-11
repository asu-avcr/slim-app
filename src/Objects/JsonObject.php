<?php

namespace SlimApp\Objects;

use Opis\JsonSchema\{Validator,Errors\ErrorFormatter};

use function SlimApp\Utils\json_array_to_object;

// load the function dependency for direct class usage because PSR-4 does not autoload functions
require_once __DIR__ . '/../Utils/Utils.php';



class JsonObject implements \JsonSerializable 
// Base class for implementation of logical objects.
{

    protected const JSON_SCHEMA = NULL;
    // JSON schema definition (name of the file).

    protected const JSON_WRITABLE_PROPERTIES = [];
    // Explicit property names accepted during JSON hydration.

    protected const JSON_READABLE_PROPERTIES = [];
    // Explicit property names emitted during JSON serialization.


    public static function create_from_json(object $json): static 
    // Populate only the properties explicitly allowed by the writable JSON projection.
    {
        $obj = new static();
        static::json_schema_validate($json);
        $properties = static::json_projection_properties($obj, static::JSON_WRITABLE_PROPERTIES, 'writable');

        // reject undeclared input even when the optional JSON schema permits it
        $unknown_properties = array_diff(array_keys(get_object_vars($json)), array_keys($properties));
        if ($unknown_properties !== []) {
            throw new \UnexpectedValueException(
                static::class . ':: property is not writable: ' . reset($unknown_properties)
            );
        }

        // hydrate the complete writable projection while preserving declared defaults
        foreach ($properties as $key => $property) {
            if (!property_exists($json,$key)) {
                if ($property->hasDefaultValue()) continue;
                throw new \Exception(static::class . ':: missing property ' . $key);
            }

            $obj->{$key} = static::json_property_hydrate($property, $json->{$key});
        }

        return $obj;
    }


    public function jsonSerialize(): mixed 
    // Serialize only the properties explicitly allowed by the readable JSON projection.
    {
        $serialize_data = [];
        $properties = static::json_projection_properties($this, static::JSON_READABLE_PROPERTIES, 'readable');

        // compile the declared output projection and reject uninitialized state
        foreach ($properties as $key => $property) {
            if (!$property->isInitialized($this)) {
                throw new \UnexpectedValueException(static::class . ':: uninitialized readable property ' . $key);
            }

            if  ($this->{$key} instanceof \JsonSerializable)
                $value = $this->{$key}->jsonSerialize();
            else 
                $value = $this->{$key};
            $serialize_data[$key] = $value;
        }

        static::json_schema_validate(json_array_to_object($serialize_data));
        return $serialize_data;
    }


    protected static function json_projection_properties(object $obj, mixed $projection, string $projection_name): array
    // Validate one projection and map its names to safe instance properties.
    {
        if (!is_array($projection) || !array_is_list($projection)) {
            throw new \LogicException(static::class . ":: JSON $projection_name projection must be a list.");
        }

        $reflect = new \ReflectionClass($obj);
        $properties = [];

        // fail during use when a subclass declares an ambiguous or unsafe projection
        foreach ($projection as $key) {
            if (!is_string($key) || $key === '' || isset($properties[$key])) {
                throw new \LogicException(static::class . ":: invalid JSON $projection_name projection.");
            }

            if (!$reflect->hasProperty($key)) {
                throw new \LogicException(static::class . ":: unknown JSON $projection_name property $key.");
            }

            $property = $reflect->getProperty($key);
            if ($property->isPrivate() || $property->isStatic()) {
                throw new \LogicException(static::class . ":: JSON $projection_name property $key is not an instance property.");
            }

            $properties[$key] = $property;
        }

        return $properties;
    }


    protected static function json_property_hydrate(\ReflectionProperty $property, mixed $value): mixed
    // Convert one declared JSON value according to its reflected property type.
    {
        $property_type = $property->getType();
        if (!$property_type instanceof \ReflectionNamedType || $property_type->isBuiltin()) {
            return $value;
        }

        if ($value === NULL && $property_type->allowsNull()) return NULL;

        $type_name = $property_type->getName();
        if ($type_name === \DateTime::class) {
            if (!is_string($value)) {
                throw new \UnexpectedValueException(static::class . ':: invalid date property ' . $property->getName());
            }

            $date = \DateTime::createFromFormat('!Y-m-d', $value);
            if (!$date || $date->format('Y-m-d') !== $value) {
                throw new \UnexpectedValueException(static::class . ':: invalid date property ' . $property->getName());
            }

            return $date;
        }

        if (!is_object($value) || !is_a($type_name, self::class, TRUE)) {
            throw new \UnexpectedValueException(static::class . ':: unsupported object property ' . $property->getName());
        }

        return $type_name::create_from_json($value);
    }


    protected static function json_schema_validate(object $json): void
    // Validate one JSON projection against the optional subclass schema.
    {
        if (static::JSON_SCHEMA !== NULL) {
            if (!is_file(static::JSON_SCHEMA)) {
                throw new \RuntimeException('JSON schema not found: '.static::JSON_SCHEMA);
            }
            $schema_json = file_get_contents(static::JSON_SCHEMA);
            if ($schema_json === FALSE) {
                throw new \RuntimeException('JSON schema cannot be read: '.static::JSON_SCHEMA);
            }
            $validator = new Validator();
            $validation_result = $validator->validate(
                $json,
                $schema_json
            );
            if (!$validation_result->isValid()) {
                $error = (new ErrorFormatter())->formatFlat($validation_result->error());
                throw new \Exception(implode(';',$error));
            }
        }
    }


    //-------------------------------------------
    // getters & setters
    //-------------------------------------------

    public function __isset($property)
    {
        return (property_exists($this,$property) && isset($this->{$property}));
    }


    public function __get($property)
    // property getter
    {
        if (property_exists($this,$property)) {
            return $this->{$property};
        } else {
            throw new \Exception(__CLASS__."::get: unknown property `$property`");
        }
    }

}
