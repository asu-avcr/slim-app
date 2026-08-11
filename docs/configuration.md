# Configuration

## Purpose

`SlimApp\Services\ConfigService` loads application settings, validates them against the shared
SlimApp schema and an optional application schema, and exposes values through dot-separated paths.
It performs no interpolation, secret lookup, or configuration writes.

The service is constructed before application routes and middleware. Invalid startup configuration
therefore prevents the application from accepting requests, rather than allowing a partially valid
deployment to run.

Slim application construction and container integration follow the
[Slim 4 dependency-container documentation](https://www.slimframework.com/docs/v4/concepts/di.html).

## Application setup

Every concrete `SlimApp\SlimApp` application must identify its configuration file. An
application-specific schema is recommended whenever the application adds settings:

```php
use SlimApp\SlimApp;

class Application extends SlimApp
{
    const CONFIG_FILE = __DIR__ . '/../conf/config.yaml';
    const CONFIG_SCHEMA = __DIR__ . '/schemas/config.json';
}
```

`CONFIG_FILE` is passed to `ConfigService`. `CONFIG_SCHEMA` is validated in addition to the shared
`schemas/config.json`; an application schema does not replace shared validation.

YAML file loading requires the PHP YAML extension. `yaml_parse_file()` is used directly, so custom
YAML tags are not an environment-variable or secret-placeholder mechanism. For example,
`password: !secret` becomes an empty tagged scalar unless the process has separately registered a
tag callback; SlimApp does not register one.

## Shared application settings

The shared schema requires an `application` object and recognizes these properties:

| Path | Type and default | Contract |
| --- | --- | --- |
| `application.debug` | boolean, `false` | Enables detailed Slim error output; must be `false` in production. |
| `application.base_url` | HTTP(S) URL, optional | Canonical origin and optional base path used by `AbstractController::make_url()`. |
| `application.allowed_hosts` | unique list of IP/CIDR strings, `[]` | Client allow-list used by `IPRangeMiddleware`. |
| `application.trusted_proxies` | unique list of IP/CIDR strings, `[]` | Network peers allowed to supply forwarding metadata. |
| `application.client_ip_header` | `X-Forwarded-For` or `null`, `null` | Enables forwarded client resolution only for trusted peers. |

`base_url` has additional runtime validation when `make_url()` is called. Network values are
compiled and validated when `IPRangeMiddleware` or `ClientIpResolver` is constructed. See
[application runtime](application-runtime.md) and [IP range middleware](ip-range-middleware.md).

## Public interface

### Construction

```php
new ConfigService(string|array $config_file, ?string $config_schema = 'default');
```

- A string is the path to a YAML file.
- An array is treated as already loaded configuration; this is primarily useful for tests and
  custom application bootstraps.
- `'default'` validates only the shared schema.
- A schema path validates the shared schema and that application schema.
- `null` disables schema validation. It should be reserved for isolated tests or a caller that
  provides an equivalent validation boundary.

Construction throws `RuntimeException` for a missing/unreadable configuration or schema, missing
YAML support, malformed YAML, or failed schema validation.

### Lookup and subsections

```php
$debug = $config->get('application.debug', false);
$mail_config = $config->subsection('mail');
$result = $config->validate($schema_json);
```

`get(string $path, mixed $default = null): mixed` traverses array keys separated by `.` and returns
the default when any segment is absent. It does not distinguish a missing value from a present value
that equals the supplied default.

`subsection(string $path): ConfigService` returns an isolated, array-valued subsection without
reapplying the shared application schema. A missing or non-array subsection becomes an empty
configuration object. Service constructors apply their own schemas to these subsections.

`validate(string $schema_json): ValidationResult` validates the currently retained configuration
against one JSON schema and performs no mutation.

## Service configuration

`SlimApp` always registers `config` and `log`. It conditionally registers `cache`, `db`, `ldap`, and
`mail` when their top-level configuration sections exist. These services are lazy: their component
schemas and external connections are evaluated when the container first resolves the service.

Exact section schemas and examples are documented in [application services](services.md).

## Secret handling

YAML values are literal. SlimApp does not currently provide environment interpolation, a secret
manager adapter, or encrypted configuration fields. Production applications must establish their
own deployment boundary, for example:

- generate a deployment-specific configuration file outside version control with restrictive file
  permissions;
- subclass `ConfigService` and set `SERVICE_CONFIG_CLASS` to load an approved secret provider; or
- inject a fully assembled configuration array from a deployment bootstrap.

Do not put real passwords, SMTP credentials, LDAP bind credentials, JWT signing keys, or TOTP
secrets in examples or committed configuration. Do not log complete configuration objects.

## Side effects and compatibility

File-backed construction reads one YAML file and one or two JSON schemas. It performs no network
access and writes no files. Resolving a configured service can create the external side effects
documented for that service.

The supported runtime is PHP 8.2 or newer. The shared schema intentionally allows additional
properties so applications can layer their own schema without forking SlimApp's configuration
contract.

## Tests

`tests/Unit/Services/ConfigServiceTest.php` covers array lookup, missing-file failure, subsection
behavior, layered schemas, canonical URLs, and trusted-client configuration. Complete application
assembly is covered by `tests/Integration/Http/` and `tests/Integration/Examples/`.
