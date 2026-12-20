# Application services

## Purpose and container contract

`SlimApp\SlimApp` registers shared services in its PHP-DI container. Controllers extending
`AbstractController` declare the services they require through `REQUIRED_CONTAINERS`; construction
fails when a declared service is unavailable.

| Registration trigger | Container name | Service |
| --- | --- | --- |
| Always; retains the complete configuration | `config` | `ConfigService` |
| Always; validates the `logging` subsection when resolved | `log` | `LoggingService` |
| Always; validates the optional `curl` subsection when resolved | `curl` | `CurlService` |
| `cache` | `cache` | `CacheService` |
| `database` | `db` | `DatabaseService` |
| `ldap` | `ldap` | `LdapService` |
| `mail` | `mail` | `MailService` |

`config`, the lazy `log` definition, and the lazy `curl` definition are always registered. The
`curl` service uses bounded defaults when its optional configuration subsection is absent. The
other services are registered only when their top-level configuration section exists. A controller
can use multiple services:

```php
use Psr\Http\Message\ResponseInterface;
use Psr\Http\Message\ServerRequestInterface;
use SlimApp\Controllers\AbstractController;

class ReportController extends AbstractController
{
    protected const REQUIRED_CONTAINERS = ['log', 'db'];

    public function report(
        ServerRequestInterface $request,
        ResponseInterface $response,
        array $args
    ): ResponseInterface
    // Load one report through the DBAL connection and return a PSR-7 JSON response.
    {
        $row = $this->db->connection->fetchAssociative(
            'SELECT id, title FROM report WHERE id = ?',
            [$args['id']]
        );
        $response->getBody()->write(json_encode($row, JSON_THROW_ON_ERROR));
        return $response->withHeader('Content-Type', 'application/json');
    }
}
```

Service factories validate their component schema when first resolved. Missing configuration,
schema failures, connection failures, and transport failures are exceptions unless a method
explicitly documents another result.

## CurlService

`CurlService` supplies the shared `curl` container entry for outbound HTTPS requests. It validates
destinations and headers before network access, pins public DNS results for the transfer, disables
redirects, verifies TLS, and bounds time and response memory. It supports GET, JSON POST,
URL-encoded form POST, JSON response decoding, and explicit mutual-TLS credentials.

The complete public interface, configuration, error behavior, and security boundary are documented
in [cURL service](curl-service.md).

## LoggingService

`LoggingService` wraps Monolog 3 and implements PSR-3-style methods `debug()`, `info()`, `notice()`,
`warning()`, `error()`, and `critical()`, plus the general `log()` method.

```yaml
logging:
    name: my-application
    handlers: [file]
    file:
        level: info
        path: /var/log/my-application/application.log
```

Supported handlers are:

- `null`, which deliberately discards records and is suitable for isolated examples;
- `file`, which uses Monolog's `StreamHandler`; and
- `mail`, which uses Monolog's `NativeMailerHandler` and the PHP native mail transport.

The `handlers` value may be a YAML list or comma-separated string. File and mail handlers require
their matching configuration blocks from `schemas/logging.json`. Mail-handler values are ordinary
strings, for example:

```yaml
logging:
    name: my-application
    handlers: [mail, file]
    mail:
        level: error
        subject: 'Application error: %message%'
        to: operations@example.test
        from: application@example.test
    file:
        level: info
        path: /var/log/my-application/application.log
```

Each record receives selected request context from `$_SERVER`. Passing
`include_post_request_data: true` to a logging method additionally reads at most 1001 bytes from the
request body and records it only when it is at most 1000 bytes. This option is `false` by default and
must not be enabled on credential, token, personal-data, or secret-bearing endpoints.

Logging writes to the configured handler and may send email. Handler setup and writes can throw when
paths, permissions, native mail, or configuration are invalid.

## CacheService

`CacheService` provides a namespaced Memcached client. It requires the PHP Memcached extension and a
reachable server:

```yaml
cache:
    memcached_host: 127.0.0.1
    memcached_port: 11211
    namespace: my-application
```

`namespace` is required and must be unique per application/security domain. Public operations are:

```php
set(string $key, mixed $value, int $expiration = 0): bool
add(string $key, mixed $value, int $expiration = 0): bool
increment(string $key, int $offset = 1, int $initial_value = 0, int $expiration = 0): int|false
get(string $key, &$value): bool
delete(string $key): bool
touch(string $key, int $expiration)
exists(string $key): bool
```

SlimApp enables Memcached's binary protocol before registering the server. This is required by the
PHP extension for atomic `increment()` calls that initialize a missing counter; deployments must
therefore permit the binary protocol on their private Memcached listener.

Non-zero expiration arguments are relative seconds at this API boundary. `add()` returns `false`
when the key already exists. `get()` returns `false` for a miss and sets its output value according
to Memcached. `delete()` returns `false` for an absent key. Unexpected Memcached result codes throw
`RuntimeException`; callers must not treat service failure as an ordinary miss or lock contention.

Memcached has no confidentiality or authentication guarantee supplied by SlimApp. Bind it to a
private interface, restrict network access, isolate namespaces, and do not store plaintext secrets
unless the deployment supplies an independently reviewed protection boundary.

## DatabaseService

`DatabaseService` creates a Doctrine DBAL connection. The current implementation is designed around
the MySQLi driver:

```yaml
database:
    driver: mysqli
    host: 127.0.0.1
    dbname: application
    user: application_user
    password: deployment-secret
    ssl: true
```

The PHP MySQLi extension and database server are deployment dependencies. The configuration key is
`driver`, not `drive`, and the controller container name is `db`, not `database`.

`DatabaseService` exposes the Doctrine connection as `$this->db->connection`. Queries, transactions,
parameter typing, authorization, migrations, and persistence boundaries remain application policy.
Use bound parameters for untrusted values. `ssl: true` adds `MYSQLI_CLIENT_SSL` when the driver is
exactly `mysqli`; certificate verification and database-server TLS policy must be configured and
tested at deployment.

Connection creation is lazy until `db` is first resolved. Driver, connection, statement, and
transaction failures are Doctrine exceptions and are not converted into ordinary empty results.

See the [Doctrine DBAL documentation](https://www.doctrine-project.org/projects/doctrine-dbal/en/4.4/index.html)
for connection and query APIs.

## LdapService

`LdapService` requires the PHP LDAP extension and this configuration:

```yaml
ldap:
    server_uri: ldaps://ldap.example.test:636
    timeout: 5
    base_dn: ou=People,dc=example,dc=test
    filter_login: '(uid=%s)'
    field_mapping:
        login: uid
        email: mail
        last_name: sn
        first_name: givenname
```

`field_mapping` is required by `schemas/ldap.json`; it may contain application-specific output
fields. The login value substituted into `filter_login` is escaped with `ldap_escape()` for the LDAP
filter context.

Public operations are:

- `authenticate(string $login, string $password): array|false`;
- `user_info(string $user_dn, ?string $password = null): array|false`; and
- `modify_attribute(string $user_dn, string $password, array $entry): array`.

Authentication and reads open a directory connection, bind as necessary, and return mapped LDAP
attributes. `modify_attribute()` changes directory state and then reads the updated entry. Expected
credential rejection returns `false`; malformed configuration, unavailable servers, ambiguous
searches, and modification failures throw `LDAPErrorException`.

Prefer LDAPS or a separately enforced TLS policy. Restrict writable attributes in application code,
avoid logging DNs and directory data unnecessarily, and never log supplied passwords.

## MailService

`MailService` requires `phpmailer/phpmailer:^7.5` for direct application email over SMTP or
local sendmail. LoggingService uses its own native mail handler.

```yaml
mail:
    transport: smtp
    sender_email: no-reply@example.test
    sender_name: Example application
    host: smtp.example.test
    port: 587
    encryption: tls
    smtp_auth: true
    username: application
    password: deployment-secret
```

When `transport` is `smtp`, the current schema requires `host`, `port`, `smtp_auth`, `username`, and
`password`. For `sendmail`, only `transport` and `sender_email` are required.

Public operations are:

```php
send($subject, $body, $to, $cc = null, $bcc = null, $replyto = null)
send_template(string $template, array $params, $to, $cc = null, $bcc = null, $replyto = null)
send_error_report(Throwable $e, string $class, string $email)
```

`send()` sends a plain-text UTF-8 message. Each of `$to`, `$cc`, and `$bcc` accepts a
comma-separated string, an array of addresses, or `null`. Supply at least one recipient across
the three lists. To and Cc appear in the delivered message. Blind-copy recipients receive the
message privately. With sendmail, the local mailer reads the Bcc header for delivery and must
strip it before forwarding. The optional `$replyto` sets a single Reply-To address.
PHPMailer raises an exception for invalid addresses or transport failures.
See the [local delivery tests](testing.md#mail-delivery).

`send_template()` requires `StringTemplate\SprintfEngine`, which is not included in this package's
Composer dependencies. It therefore throws `RuntimeException` in a normal installation unless the
application deliberately installs a compatible provider. `send_error_report()` includes exception
details and a stack trace; use it only with an approved recipient and data-disclosure policy.

## Secret and side-effect boundaries

Service credentials are literal configuration values; see [configuration](configuration.md) for
supported secret-loading approaches. Avoid committing real credentials or using documentation
values in production.

Cache, database, LDAP, mail, and durable logging all create external side effects. Applications must
define authorization, timeouts, retries, idempotency, transaction behavior, and user-visible failure
responses appropriate to their domain. SlimApp does not silently retry service operations.

## Tests and compatibility

Unit tests cover configuration, cache result semantics, logging setup, LDAP exception metadata, mail
configuration, and selected failure behavior. The default test suite does not connect to disposable
MySQL, LDAP, SMTP, or Memcached services. The testing guide covers the separate mail delivery
checks and remaining coverage gaps. See [external-service integration](testing.md#external-service-integration).

The service layer supports PHP 8.2 or newer. Configuration schemas are in `schemas/cache.json`,
`schemas/database.json`, `schemas/ldap.json`, `schemas/logging.json`, and `schemas/mail.json`.
