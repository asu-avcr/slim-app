# Security contracts and source review

## Scope

This document records the security-relevant public behavior and the review of PHP files
under `src/` completed on 2026-08-11. Files whose basename begins with `x-` were explicitly
excluded. The review covered authorization and session transport, login processing,
configuration, JSON handling, logging, mail, LDAP, database/cache integration, utility
cryptography, PHP 8.2 syntax, and dependency advisories.

Slim middleware ordering and request/response behavior follow the
[Slim 4 middleware documentation](https://www.slimframework.com/docs/v4/concepts/middleware.html).

## Implemented requirements

### Session transport

The complete object, middleware, configuration, error, and compatibility contracts are documented
in [sessions and transports](sessions.md).

- `CookieSessionMiddleware` reads `ServerRequestInterface::getCookieParams()` and writes the
  refreshed token to the returned PSR-7 response. It never reads `$_COOKIE` or calls
  `setcookie()`.
- Session cookies are host-only because no `Domain` attribute is emitted. They always use
  `Path=/`, `Secure`, `HttpOnly`, and `SameSite=Strict`. Cookie names that are not valid HTTP
  tokens are rejected with `InvalidArgumentException` during middleware construction.
- `HttpAuthSessionMiddleware` accepts zero or one `Authorization` field value. Multiple field
  values produce HTTP 400 rather than being treated as a server failure.
- New `MemcachedSession` identifiers contain 256 bits of input from `random_bytes()`, encoded
  as 64 lowercase hexadecimal characters. Previously issued identifiers remain readable
  until their Memcached entries expire.
- JWT Bearer scheme matching is case-insensitive. JWT signatures and configured algorithms
  are verified by `firebase/php-jwt` 7.x. HS256 keys require at least 32 bytes; HS512 keys,
  including the default algorithm, require at least 64 bytes. Existing tokens remain valid
  when their signing key meets the version 7 minimum.

### Input, configuration, and output

- JSON request parsing accepts `application/json` and structured `+json` media types. Prefix
  lookalikes such as `application/jsonp` are not parsed.
- Controller JSON responses use `application/json` and throw `JsonException` if a value
  cannot be encoded; they do not emit a silently empty body.
- Full application configuration is validated against the shared schema and, when supplied,
  the application schema. Service subsections are then validated against their service
  schemas. Invalid YAML roots and unreadable schema files fail before service side effects.
- LDAP connections accept only `ldap` and `ldaps` URIs with a host. Empty bind passwords are
  rejected before calling LDAP, including when assertions are disabled.
- Mail configuration is validated before delivery. PHPMailer exceptions are enabled so
  validation and transport failures are observable to callers.
- Absolute URL generation uses only validated `application.base_url`; request authority and
  forwarding headers cannot select links emitted by controllers. The lifecycle and migration
  contract is in [Application runtime](application-runtime.md).
- `JsonObject` input and output fields are separate explicit allow-lists. Undeclared subclasses
  accept and emit no reflected state. See [JSON object projections](json-object.md).

### Application error boundary

- Slim error middleware is added after routes and application middleware, making it the
  outermost last-in, first-out request boundary. Exceptions from routing, controllers, Twig,
  and application middleware are converted to error responses.
- Construction failures remain startup errors. Responses created by the outer boundary do not
  traverse inner response-decorating middleware; required error-response headers must be set by
  the error handler or deployment edge. See [Application runtime](application-runtime.md).

### Network address authorization

- `IPRangeMiddleware` never grants access merely because `SERVER_ADDR` equals `REMOTE_ADDR`.
  Loopback clients must be explicitly allowed.
- Forwarded client addresses are used only when `client_ip_header` is enabled and the immediate
  peer matches `trusted_proxies`. The middleware walks proxy chains right-to-left and stops at
  the first untrusted address, preventing a direct client from selecting an allowed identity.
- Client and proxy rules accept exact IPv4/IPv6 addresses and CIDRs. Hostnames and `*` are
  rejected. Denials return HTTP 403; malformed trusted forwarding metadata returns HTTP 400.
- The complete configuration, resolution, error, deployment, and migration contract is in
  [IP range middleware](ip-range-middleware.md).

### Secret handling and logs

Configuration values are literal and SlimApp supplies no built-in secret-provider interpolation.
See [configuration](configuration.md) and [application services](services.md) for deployment and
side-effect boundaries.

- Login error logs omit passwords, login challenges, legacy encrypted login tokens, TOTP codes,
  and TOTP secrets.
  User data passed to the TOTP template has its `totp_secret` field removed.
- Request-body logging remains explicit through `include_post_request_data: TRUE` and reads at
  most 1001 bytes. Bodies longer than 1000 bytes are represented as `(data too big)`.
  Callers must not enable this option for routes carrying credentials, tokens, or sensitive
  personal data.

### Two-factor login challenge

- When `AbstractLoginController::LOGIN_USE_2FA` is true, successful password authentication
  creates a 256-bit random `login_challenge`. The browser receives only its 64-character
  lowercase hexadecimal representation. The password is neither placed in that value nor
  retained in the cache.
- The shared cache record contains the authenticated user array, login, language, and explicit
  expiry needed to complete the TOTP stage. It therefore contains the user's `totp_secret` and
  must receive the same access control and network isolation as other authentication state.
  Cache keys contain a SHA-256 digest of the bearer challenge rather than the bearer value.
- `LOGIN_CHALLENGE_TTL` controls the cache and application lifetime and defaults to 300 seconds.
  `LOGIN_CHALLENGE_ATTEMPTS_MAX` defaults to five TOTP submissions. Attempts are incremented
  atomically; an exhausted challenge is revoked even when IP-based attempt tracking is disabled.
- A verified challenge is atomically claimed before `session_start()` runs. Its authenticated
  state and attempt counter are then deleted while a replay marker remains until expiry. A
  missing, malformed, expired, exhausted, or replayed challenge cannot create a session.
- TOTP forms must submit `login_challenge` and `tfa_totp_code`. Invalid or expired challenges
  return HTTP 400, exhausted challenges return HTTP 429, and cache-operation failures fail
  closed. Invalid TOTP codes re-render the TOTP template while attempts remain.
- This change intentionally provides no compatibility path for `login_token`; challenges issued
  by an older deployment stop working during deployment. All application instances serving a
  login flow must share the configured cache namespace. See the
  [Slim 4 request documentation](https://www.slimframework.com/docs/v4/objects/request.html)
  for parsed form handling.

### Login session completion

- Successful password-only and password-plus-TOTP flows both call `session_start()` before
  resetting the login-attempt counter, logging success, or returning the redirect. A session
  persistence exception returns HTTP 500 and cannot be presented as a successful login.
- Subclasses implement this extension contract:

  ```php
  protected function session_start(
      ServerRequestInterface $request,
      array $user,
      object $post,
      \OTPHP\TOTP|null $totp
  ): void;
  ```

- `$totp === NULL` explicitly means that `LOGIN_USE_2FA` was false and password authentication
  completed successfully. A `TOTP` instance means the configured second factor was verified.
  `NULL` never represents a failed TOTP attempt because failures do not reach `session_start()`.
- `$post` is a cloned session projection. `password`, legacy `login_token`, `login_challenge`,
  and `tfa_totp_code` are removed before the hook runs. Other validated form context such as
  `login` and `lang` remains available. The authenticated `$user` projection may still contain
  backend-only attributes, so implementations must select rather than persist it wholesale.
- A typical implementation obtains the session attached by session middleware and calls
  `AbstractSession::new()`. Session data should record assurance explicitly, for example
  `authentication_method: password` with `mfa_verified: false`, or
  `authentication_method: password+totp` with `mfa_verified: true`. The TOTP object and its
  secret should not be persisted.
- This is a breaking extension-contract change: subclasses must accept the nullable TOTP
  parameter and declare the `void` return type. When a TOTP challenge was already consumed and
  session persistence then fails, the request fails closed and the user must restart login.
- `tests/Unit/Controllers/AbstractLoginControllerTest.php` covers both authentication modes and
  persistence failure. `tests/Integration/Http/LoginSessionTest.php` verifies that password-only
  login reaches `AbstractSession::new()` and emits the resulting secure session cookie through
  the Slim middleware stack.

### Login attempt throttling

- Failed login submissions use `CacheService::increment()` as one atomic fixed-window operation;
  concurrent failures cannot overwrite each other's increments. The fourth failure is blocked
  under the default `LOGIN_ATTEMPTS_MAX` value of four.
- The limiter uses the same trusted-proxy-aware `ClientIpResolver` as `IPRangeMiddleware` and
  hashes the normalized address in its cache key. Success deletes the counter. Unexpected cache
  results throw and login processing fails closed instead of silently disabling throttling.
- Password/input and TOTP failures intentionally share one per-client-IP budget. The complete
  operational and migration contract is in [IP range middleware](ip-range-middleware.md).

## Compatibility

Production code supports PHP 8.2 or newer. The Composer minimums for Slim, Slim PSR-7,
OTPHP and Twig exclude older releases affected by published advisories. SlimApp declares Twig
directly because it uses Twig filters and functions and ships templates. Consumer applications
can check their resolved versions with `composer audit --locked`. The [testing guide](testing.md)
describes the PHPUnit branches supported on each PHP runtime.

## Open security decisions requiring approval

This remaining item was not changed because it requires a separate public API decision.

1. **Medium — incomplete public paths:** `MailService::send_template()` reports that the
   undeclared `StringTemplate\SprintfEngine` dependency is absent, so the method cannot render
   templates in a normal installation. `HttpAuthSessionMiddleware` also has no response
   transport for a newly created JWT. Defining template syntax/dependency policy and JWT
   response semantics are public API decisions.
Database SSL trust roots, LDAP certificate verification, Memcached network isolation, and
mail transport trust remain deployment responsibilities. The [testing guide](testing.md#external-service-integration)
covers local mail delivery checks and the remaining external-service test gaps.
