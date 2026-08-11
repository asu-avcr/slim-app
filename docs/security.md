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

## Compatibility

Production code and dependency constraints target PHP 8.2 or newer. The test dependency is
PHPUnit 11.5. A PHP 8.2 grammar parse is part of the review evidence, but the complete suite
must also run on a real PHP 8.2 runtime in CI.

## Open security decisions requiring approval

These items were not changed because each affects architecture, authorization policy, token
format, or a public extension contract.

1. **Medium — middleware exception boundary:** `SlimApp` registers error middleware before
   application middleware. Because Slim executes middleware last-in, first-out, exceptions
   raised by later middleware can sit outside the error handler. Reordering initialization is
   an application lifecycle change.
2. **Medium — URL authority:** `AbstractController::make_url()` builds absolute URLs from
   `HTTP_HOST`. A configured canonical base URL is needed to eliminate Host-header poisoning;
   adding that required configuration changes consumers.
3. **Medium — reflective hydration:** `JsonObject::create_from_json()` assigns every protected
   or public instance property. Classes without a restrictive JSON schema can therefore expose
   unintended writable state. An explicit writable-property contract would change subclasses.
4. **Medium — IP login throttling:** the IP-based get-then-set attempt counter is not atomic.
   Challenge-specific TOTP attempts are atomic and a valid password no longer resets the IP
   counter before TOTP succeeds, but a complete correction still needs a policy decision about
   password-stage and TOTP-stage IP keys.
5. **Medium — incomplete public paths:** `MailService::send_template()` reports that the
   undeclared `StringTemplate\SprintfEngine` dependency is absent, so the method cannot render
   templates in a normal installation. `HttpAuthSessionMiddleware` also has no response
   transport for a newly created JWT. Defining template syntax/dependency policy and JWT
   response semantics are public API decisions.
Database SSL trust roots, LDAP certificate verification, Memcached network isolation, and
mail transport trust remain deployment responsibilities. External-service integration tests
are not currently implemented; see `docs/testing.md`.
