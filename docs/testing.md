# Testing

## Purpose

The test suite verifies SlimApp's reusable application layer without starting a web server.
Unit tests cover isolated configuration, object, utility, session, middleware, and outbound HTTP
policy behavior.
Integration tests construct a complete test application, pass PSR-7 requests to Slim, and
assert the resulting PSR-7 responses.

Slim's request, middleware, routing, and response lifecycle is described in the
[Slim 4 documentation](https://www.slimframework.com/docs/v4/).

## Requirements

Testing requires PHP 8.2 or newer and the development dependencies installed by Composer.
Install the test runner with the project's development dependencies.

```bash
composer install
```

Composer selects the newest compatible PHPUnit branch from `require-dev`. PHP 8.2 uses PHPUnit 11.
PHP 8.3 and 8.4.0 use PHPUnit 12. PHP 8.4.1 and later can use PHPUnit 13. The supported version
ranges are in `composer.json`. All three branches use the same `phpunit.xml` and test commands.

## Commands

Run the complete suite:

```bash
composer test
```

Run one logical layer:

```bash
composer test:unit
composer test:integration
```

Run a test file or filtered test directly:

```bash
vendor/bin/phpunit --configuration phpunit.xml tests/Unit/Services/ConfigServiceTest.php
vendor/bin/phpunit --configuration phpunit.xml --filter test_json_request_is_parsed
```

PHPUnit stores disposable result data in `.phpunit.cache/`. The directory is ignored by Git.

## Suite layout

- `tests/Unit/` contains tests without external network services.
- `tests/Integration/Http/` exercises application construction, middleware, routing, and
  the outermost error boundary together in one PHP process. It also verifies that password-only
  login session state reaches response cookie transport.
- `tests/Integration/Examples/` constructs all documented examples, exercises the basic and REST
  request paths, compiles every template, completes the example authentication adapter's
  password/TOTP flow with isolated cache and session doubles, and verifies direct, spoofed,
  trusted-proxy, denied, malformed, and downstream-error paths for the network-policy example. It
  does not contact Memcached or operate a reverse proxy.
- `tests/Support/` contains test-only request handlers and the minimal test application.
- `tests/Fixtures/` contains immutable schemas and input fixtures.

The `unit` and `integration` test suites are declared separately in `phpunit.xml`.
The default command runs both.

## Application testing interface

`SlimApp::create(bool $run = TRUE): static` and
`SlimApp::__construct(bool $run = TRUE)` preserve the original front-controller behavior:
the application runs immediately when the argument is omitted or `TRUE`.

Pass `FALSE` to construct the application without reading or emitting the active server
request. `SlimApp::application_get(): Slim\App` then returns the configured application:

```php
$wrapper = MyApplication::create(FALSE);
$request = (new Slim\Psr7\Factory\ServerRequestFactory())
    ->createServerRequest('GET', '/health');

$response = $wrapper->application_get()->handle($request);
```

`SlimApp::run(): void` explicitly runs an already configured application. Running the
application reads the active server request and emits an HTTP response; construction-only
mode has neither side effect.

## Test isolation

Tests must restore any superglobal values they modify. Unit and HTTP integration tests must
not depend on MySQL, Memcached, LDAP, DNS, SMTP, or an external web server. Use PSR-7 request
bodies instead of `php://input` so constructed requests behave like production requests. The
ordinary cURL tests validate policy, response parsing, and container composition without resolving
public DNS or opening an outbound connection.

Configuration used by tests must contain no production credentials. The test application
uses an in-memory configuration array with debug output disabled.

## External-service integration

Database, cache, Memcached session, and LDAP require separate
external-service integration suites. Those suites are not implemented yet and are not part
of `composer test`.

When added, they must:

- use disposable service instances and non-production credentials;
- declare required PHP extensions and service versions;
- clean up records and cache keys they create;
- cover connection failure as well as success;
- remain selectable separately from the default unit suite.

The current local PHP runtime provides `pdo_mysql`, `mysqli`, `memcached`, and `ldap`,
but not `pdo_sqlite`. Database integration should therefore use a disposable MySQL
instance unless the supported persistence contract changes.

### Mail delivery

Before tagging a mail-related release, run the ordinary suite and the separate local
delivery test. The latter requires Python 3 with `aiosmtpd` (tested with 1.4.6),
`msmtp` on `PATH` (tested with 1.8.32), and an available loopback port 11025.
Run from the repository root with the development dependencies installed.

```bash
composer test
python3 tests/Transport/mail_delivery.py -v
composer audit --locked
```

The test starts and stops a disposable SMTP catcher on `127.0.0.1`. It invokes
`MailService::send()` over SMTP and through the sendmail-compatible `msmtp` command.
It checks the envelope recipients independently of the delivered To, Cc and Reply-To
headers, checks that blind addresses stay private, and exercises delivery rejection on both
transports. Only the test PHP process uses `tests/Fixtures/sendmail` as its sendmail command.

## Coverage and compatibility

Code coverage is optional and requires PCOV or Xdebug. Neither extension is required for the
ordinary test commands. Coverage output belongs under `build/coverage/`, which is ignored
by Git.

The supported PHP baseline is 8.2. Run the ordinary suite on this version in CI to exercise
both the application and its resolved dependencies on the minimum runtime.

Any public behavior change must update its tests and this document or the relevant canonical
component documentation in the same change.

Public configuration, external-service, and session contracts are maintained in
[configuration](configuration.md), [application services](services.md), and
[sessions and transports](sessions.md), respectively.
