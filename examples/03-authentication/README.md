# 03 — Password and TOTP authentication

## Purpose

This example demonstrates SlimApp's current interactive authentication contracts end to end:

- a password stage followed by a short-lived server-side TOTP challenge;
- atomic per-client login throttling using the trusted client-IP resolver;
- one-time challenge consumption before session creation;
- a server-side `MemcachedSession` referenced by a secure, host-only cookie;
- explicit authentication assurance in a deliberately selected session projection;
- protected account routing and no-cache responses.

The configured user is intentionally a public demonstration identity. It is not a model for user
storage: production applications should replace `user_authenticate()` with a password-hash store,
LDAP, or another reviewed identity backend. Passwords, TOTP codes, challenges, and the TOTP secret
are not copied into session data.

## Components and request flow

1. `public/index.php` loads and runs `Application`.
2. `AuthCookieSessionMiddleware` attaches an empty session on `/login` and protects other paths.
3. `LoginController` validates the password against the configured hash.
4. SlimApp stores authenticated transition state in Memcached and gives the browser only a random
   `login_challenge`.
5. `LoginController` verifies the TOTP and atomically consumes the challenge.
6. `session_start()` selects safe identity fields and starts a `MemcachedSession`.
7. Cookie middleware emits only the unpredictable session identifier with `Secure`, `HttpOnly`,
   `SameSite=Strict`, host-only scope, and `Path=/`.
8. The authenticated request can render `/account` from the safe session projection.

Routes:

| Method | Path | Access | Purpose |
| --- | --- | --- | --- |
| `GET` | `/login` | Public | Render password form. |
| `POST` | `/login` | Public | Process either password or TOTP stage. |
| `GET` | `/` | Session required | Redirect to `/account`. |
| `GET` | `/account` | Session required | Render authentication assurance. |

The example has no logout endpoint because the current session abstraction does not expose a
public invalidation contract. Production applications must add reviewed server-side revocation
and cookie expiry behavior rather than implementing logout as a cosmetic redirect.

## Requirements

- PHP 8.2 or newer with YAML and Memcached extensions;
- a Memcached server reachable through the `cache` configuration;
- HTTPS, because SlimApp intentionally always emits secure session cookies.

Start Memcached using your operating system or a disposable development container. All instances
of the application must share the same cache namespace for challenges, throttling, and sessions.

The built-in PHP server is HTTP-only, so place it behind a local TLS reverse proxy. For example,
run the application internally on port 8083 and expose the configured HTTPS origin on port 8443:

```bash
php -S 127.0.0.1:8083 -t examples/03-authentication/public
```

Configure your TLS proxy to forward to `127.0.0.1:8083`, overwrite inbound forwarding headers,
and then update `trusted_proxies` plus `client_ip_header` only if the PHP request's `REMOTE_ADDR`
is that proxy. The default direct-development configuration trusts no forwarding header.

## Demonstration credentials

- Login: `demo`
- Password: `demo-password`
- TOTP secret: `JBSWY3DPEHPK3PXP`

Generate the current demonstration code from the repository root:

```bash
php -r "require 'vendor/autoload.php'; echo OTPHP\\TOTP::create('JBSWY3DPEHPK3PXP')->now(), PHP_EOL;"
```

The password hash and TOTP secret are public test data. Replace them before any real deployment.
Generate password hashes with `password_hash()` and provision a unique random Base32 TOTP secret
through a secure enrollment process.

## Configuration and security notes

`src/schemas/config.json` documents machine-validated example requirements; JSON itself does not
permit comments. `conf/config.yaml` comments explain each concrete setting. Before production:

- set `application.debug` to `false`;
- set the exact canonical HTTPS `base_url`;
- use a unique cache namespace and restrict Memcached to a private authenticated network;
- configure only owned proxy ranges as trusted and sanitize forwarding metadata at the edge;
- replace the no-op logger with an operational handler that does not record credentials;
- replace the demonstration identity backend and add account lifecycle/revocation behavior.

See [Security contracts](../../docs/security.md),
[sessions and transports](../../docs/sessions.md),
[application services](../../docs/services.md),
[IP range middleware and throttling](../../docs/ip-range-middleware.md), and the
[Slim 4 middleware documentation](https://www.slimframework.com/docs/v4/concepts/middleware.html).
