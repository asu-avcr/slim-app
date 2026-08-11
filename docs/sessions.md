# Sessions and transports

## Purpose

SlimApp separates logical session state from HTTP transport:

- `AbstractSession` defines lifetime, refresh, value, encoding, and validation;
- `MemcachedSession` stores state on the server and transports an opaque identifier;
- `JWTSession` signs self-contained state for Bearer authorization; and
- session middleware reads a transport, attaches the session to the PSR-7 request, and optionally
  writes refreshed state to the response.

The middleware follows Slim's
[PSR-15 middleware lifecycle](https://www.slimframework.com/docs/v4/concepts/middleware.html).
Applications remain responsible for selecting a safe session projection, authorization policy,
issuance flow, revocation behavior, and logout semantics.

## Common session contract

Construct a concrete session with an optional transported value and the complete application
configuration:

```php
new MemcachedSession(?string $session_token, ConfigService $config);
new JWTSession(?string $authorization_value, ConfigService $config);
```

Common configuration is:

```yaml
application:
    session:
        ttl: 600
        autorefresh: false
```

`ttl` is a positive lifetime in seconds. The base default is 600 seconds; `JWTSession` overrides its
default to 120 seconds. `autorefresh` defaults to `false`. Invalid types and non-positive lifetimes
throw `RuntimeException` during construction.

The public session interface is:

```php
$session->new(array $value);
$session->validate();
$session->content_encode();
$session->content_decode($transported_value);

$session->null;
$session->value;
$session->ttl;
$session->refresh;
$session->user_id; // reads a matching key from the session value
```

`new()` replaces the logical value, creates a token, and marks the session for response refresh.
Unknown dynamic property reads throw `Exception`. Applications should deliberately construct a
minimal value containing only data required on later requests; never copy submitted credentials,
TOTP secrets, or complete user records into session state.

## Server-side Memcached sessions

`MemcachedSession` generates a 64-character hexadecimal identifier from 32 random bytes. The browser
or caller receives only that identifier; the value is stored under
`{cache.namespace}/session/{identifier}` with the configured session TTL.

```yaml
application:
    session:
        ttl: 900
        autorefresh: false

cache:
    memcached_host: 127.0.0.1
    memcached_port: 11211
    namespace: accounts
```

The PHP Memcached extension and reachable server are required. A missing namespace, invalid endpoint,
read failure, or write failure throws. A missing record produces an invalid session.

Memcached sessions are the intended browser-authentication representation because server-side data
can expire independently of the browser token. However, the current public session abstraction has
no delete/revoke method and the cookie middleware has no logout operation. Applications requiring
logout or administrator revocation must add a reviewed server-side deletion contract and expire the
browser cookie; a redirect alone is not logout.

All application instances participating in one login flow must share the same private Memcached
endpoint and namespace. See [application services](services.md) for the network and confidentiality
boundary.

## Signed JWT sessions

`JWTSession` uses `firebase/php-jwt` version 7 and supports only HMAC algorithms `HS256` and `HS512`:

```yaml
application:
    session:
        jwt_algorithm: HS512
        jwt_secret_key: replace-with-at-least-64-random-bytes
        ttl: 120
        autorefresh: false
```

HS256 keys must contain at least 32 bytes. HS512 keys must contain at least 64 bytes. The default
algorithm is HS512, so omitting `jwt_algorithm` still requires a 64-byte key. Store the key outside
version control and rotate it through an explicit deployment procedure.

New tokens add `iat` and `exp` claims. Incoming content must be one `Bearer <token>` authorization
value; the signature, selected algorithm, and expiration are validated before state is accepted.

JWT payloads are signed, not encrypted. Anyone holding a token can read its claims. JWT sessions also
have no built-in per-token revocation, issuer/audience policy, key identifier, or refresh-token flow.
Use only a minimal non-secret claim projection and prefer short lifetimes. Choose server-side sessions
when immediate logout, account disabling, or token revocation is required.

`JWTSession` is designed for `HttpAuthSessionMiddleware`. It is not compatible with
`CookieSessionMiddleware`: cookie transport stores a raw encoded value, while `JWTSession` requires a
`Bearer` representation when decoding.

## Cookie transport

Create cookie middleware with a concrete session class, optional ignored paths, and an explicit
cookie name:

```php
use SlimApp\Middleware\AuthCookieSessionMiddleware;
use SlimApp\Objects\MemcachedSession;

$app->add(AuthCookieSessionMiddleware::create(
    $app,
    MemcachedSession::class,
    ['/login'],
    cookie_name: 'application-session',
    redirect_path: '/login'
));
```

`CookieSessionMiddleware` reads `ServerRequestInterface::getCookieParams()`. When a session is marked
for refresh, it emits one host-only cookie with:

- `Secure`;
- `HttpOnly`;
- `SameSite=Strict`;
- `Path=/`;
- `Expires` and `Max-Age` derived from the session TTL; and
- no `Domain` attribute.

The cookie name is validated against the HTTP token grammar during application setup. HTTPS is
required because the cookie is always secure. The middleware does not derive scope from the request
`Host` header.

Ignored paths are case-insensitive path patterns. They receive a newly constructed empty session so
a login controller can call `$session->new()`. A valid session is attached to the request under the
`session` attribute. Controllers retrieve it with:

```php
$session = $request->getAttribute('session');
```

`CookieSessionMiddleware` returns HTTP 400 for an invalid session. Its authorization subclass,
`AuthCookieSessionMiddleware`, instead returns HTTP 302 to `redirect_path`, or HTTP 401 when no
redirect path is configured, for a well-formed but unauthenticated request.

## Authorization-header transport

`HttpAuthSessionMiddleware` accepts zero or one `Authorization` field value. Multiple field values
are ambiguous and produce HTTP 400. It is normally paired with `JWTSession`:

```php
use SlimApp\Middleware\HttpAuthSessionMiddleware;
use SlimApp\Objects\JWTSession;

$app->add(HttpAuthSessionMiddleware::create($app, JWTSession::class, ['/token']));
```

The middleware reads and validates incoming Bearer state but deliberately does not add an
authorization header or token to the response. A token-issuance endpoint must explicitly return the
result of `JWTSession::content_encode()` after calling `new()`. Do not assume that session middleware
automatically delivers a newly issued JWT.

The base middleware returns HTTP 400 for a missing/invalid protected session or malformed token.
Applications that want HTTP 401 and a `WWW-Authenticate` challenge need a deliberate authentication
response policy; it is not supplied by `HttpAuthSessionMiddleware` today.

## Errors and side effects

Application setup rejects an invalid session class, invalid cookie name, or unknown middleware
option with `InvalidArgumentException`. During a request:

- malformed or undecodable transported content produces HTTP 400;
- an invalid logical session follows the selected middleware's invalid-session response;
- unexpected storage failures are logged and produce HTTP 500; and
- exceptions raised by the downstream handler are currently caught by session middleware, logged,
  and converted to HTTP 500 before they reach Slim's outer error boundary.

Memcached encoding reads or writes external state. JWT encoding has no external persistence but signs
and exposes the supplied claim projection. Cookie transport adds a response header only when the
session is non-null and marked for refresh.

## Authentication flow

[Example 03](../examples/03-authentication/README.md) is the canonical interactive browser flow. It
uses a short-lived server-side login challenge, atomic throttling, one-time TOTP challenge
consumption, a deliberately selected session value, and `MemcachedSession` behind a secure cookie.

Authentication success alone does not decide which user fields may enter the session. Each
application must override `session_start()` and `user_authenticate()` with an explicit identity and
authorization policy. See [security contracts](security.md) for the current login invariants.

## Tests and compatibility

- `tests/Unit/Middleware/SessionMiddlewareTest.php` covers header ambiguity, PSR-7 cookie input,
  cookie flags, and setup validation.
- `tests/Unit/Objects/JWTSessionTest.php` covers Bearer parsing, signatures, algorithms, key lengths,
  and expiry-bearing state.
- `tests/Unit/Objects/MemcachedSessionTest.php` covers identifier strength and endpoint validation.
- `tests/Integration/Http/LoginSessionTest.php` proves password-only login state reaches cookie
  response transport.
- `tests/Integration/Examples/ExamplesTest.php` exercises the password/TOTP Memcached flow with
  isolated test doubles.

The supported runtime is PHP 8.2 or newer. JWT configuration is validated by
`schemas/jwt-session.json`.
