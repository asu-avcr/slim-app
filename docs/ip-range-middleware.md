# IP range middleware

## Purpose

`SlimApp\Middleware\IPRangeMiddleware` restricts a Slim route stack to explicitly allowed
client IPv4 or IPv6 addresses and CIDR ranges. It treats the immediate network peer separately
from the originating client reported by a reverse proxy.

The middleware follows the [Slim 4 middleware contract](https://www.slimframework.com/docs/v4/concepts/middleware.html)
and is created from an application so it can use the configured container and response factory:

```php
use SlimApp\Middleware\IPRangeMiddleware;

$app->add(IPRangeMiddleware::create($app));
```

## Configuration

The shared application schema defines these optional `application` properties:

See [configuration](configuration.md) for the configuration service, layered application schemas,
and secret-handling boundary.

| Property | Type and default | Purpose |
| --- | --- | --- |
| `allowed_hosts` | list of strings, `[]` | Exact client IP addresses and client CIDR ranges allowed to continue. |
| `trusted_proxies` | list of strings, `[]` | Exact peer IP addresses and peer CIDR ranges permitted to report forwarding metadata. |
| `client_ip_header` | `X-Forwarded-For` or `null`, `null` | Enables forwarded client resolution. |

Despite its historical name, `allowed_hosts` is an IP client allow-list. Each `allowed_hosts`
and `trusted_proxies` item must be one IPv4 address, IPv6 address, or matching-family CIDR.
Hostnames and `*` are invalid because DNS and wildcard expansion do not provide a static network
authorization boundary. Empty `allowed_hosts` denies every request handled by this middleware.

### Direct-client deployment

When PHP receives the client connection directly, configure only the client allow-list:

```yaml
application:
    allowed_hosts:
        - 192.0.2.25
        - 2001:db8:1200::/48
```

The middleware uses the PSR-7 request's `REMOTE_ADDR` server parameter. `SERVER_ADDR` does not
grant access and is not part of the decision. Loopback clients therefore require explicit rules
such as `127.0.0.1` or `::1` when they are intended consumers.

### Reverse-proxy deployment

Trust the proxy separately and explicitly enable its forwarding header:

```yaml
application:
    allowed_hosts:
        - 192.0.2.0/24
        - 2001:db8:1200::/48
    trusted_proxies:
        - 127.0.0.1
        - 10.20.0.0/16
    client_ip_header: X-Forwarded-For
```

The reverse proxy must overwrite untrusted inbound forwarding metadata or append the actual
network peer in the conventional `X-Forwarded-For` order. Adding a proxy to `trusted_proxies`
asserts that it maintains that invariant.

`trusted_proxies` alone does not activate a header. Likewise, `client_ip_header` never makes a
header authoritative when the immediate `REMOTE_ADDR` is not trusted. This prevents a direct
client from granting itself access by sending an allowed address in `X-Forwarded-For`.

## Client-address resolution

`SlimApp\Http\ClientIpResolver` is the shared resolver used by `IPRangeMiddleware` and by
`AbstractLoginController` when `LOGIN_ATTEMPTS_TRACKING` is enabled. This keeps network
authorization and login throttling on the same client identity and proxy trust boundary.
Its public interface is `__construct(object $config)` followed by
`resolve(ServerRequestInterface $request): PhpIP\IP`. The configuration object must provide
`get(string $path, mixed $default = null)`. Construction validates the proxy policy; resolution
can throw `RuntimeException` for missing peer state or `DomainException` for malformed trusted
forwarding metadata. It performs no external side effects.

The authorization algorithm is:

1. Validate and normalize the request's immediate `REMOTE_ADDR` as an IP literal.
2. Use that peer directly unless `client_ip_header` is enabled and the peer matches
   `trusted_proxies`.
3. Parse one `X-Forwarded-For` field as a comma-separated list of IP literals.
4. Walk the chain from right to left while the current address is a trusted proxy.
5. Treat the first untrusted address as the originating client and ignore any values to its
   left, which that client could have supplied.
6. Match the resolved client against `allowed_hosts`.

Forwarded hostnames, ports, bracketed values, zone identifiers, obfuscated identifiers, empty
hops, and malformed IPs are rejected. The field is limited to 2048 bytes and 32 hops. Multiple
field instances are rejected as ambiguous; proxies should emit one conventional comma-separated
field.

## Responses, errors, and side effects

- An allowed request is passed unchanged to the next `RequestHandlerInterface`. Downstream
  exceptions are not converted by this middleware and remain the application's error boundary.
- A valid but disallowed client receives HTTP 403 and the standard forbidden page. The
  downstream handler is not invoked.
- Invalid forwarding metadata received from a trusted proxy produces HTTP 400.
- Missing or invalid `REMOTE_ADDR` and unexpected processing failures produce HTTP 500 and remain
  fail-closed. Unsupported header configuration and invalid allow-list or proxy rules throw
  `RuntimeException` while `IPRangeMiddleware::create()` constructs the middleware, before the
  application begins handling requests.
- Internal failures are written to the configured logger with rule sets, resolved client IP when
  available, and exception metadata. Forwarding-header contents are not logged.

The middleware performs no DNS queries and changes no request, session, or persistent state.

## Login throttling

`AbstractLoginController` resolves the client from the PSR-7 request through
`ClientIpResolver`; it does not read `$_SERVER` directly. Failed password/input and TOTP
submissions share one per-client counter. The cache key contains a SHA-256 digest of the
normalized address rather than the address itself.

When `LOGIN_ATTEMPTS_TRACKING` is true, the first failed submission atomically creates a counter
at one with `LOGIN_ATTEMPTS_INTERVAL` expiry. Later failures atomically increment it without
extending the original expiry, producing a fixed window. A request that reaches
`LOGIN_ATTEMPTS_MAX` receives HTTP 429, and subsequent requests remain blocked until expiry.
A fully successful login deletes the counter. Cache service failures and malformed stored
counters fail closed with HTTP 500 through controller or application error handling.

All application instances must share the same Memcached namespace for a deployment-wide limit.
The limit remains a combined per-client policy rather than a per-account lockout, so large NAT
populations can share one budget. Account-specific throttling, adaptive delays, and distributed
attack detection remain application policy outside this component.

## Compatibility and migration

This contract intentionally changes earlier behavior:

- `SERVER_ADDR === REMOTE_ADDR` no longer grants automatic localhost access.
- Reverse-proxy deployments must configure both `trusted_proxies` and `client_ip_header` before
  forwarded client addresses are used.
- `allowed_hosts` no longer accepts `*` or hostnames. Replace them with explicit addresses or
  CIDRs; omit this middleware when unrestricted access is intended.
- IPv6 addresses and CIDRs are now supported.
- Access denials return HTTP 403 instead of HTTP 401.
- Address resolution uses the PSR-7 request server parameters rather than process-global
  `$_SERVER` values, so constructed and proxied requests share the same contract.
- Login-attempt cache keys now use the resolved client identity and a hashed key. Counters from
  the earlier raw-`REMOTE_ADDR` key format are not migrated and expire under their old TTL.

Before deployment, inventory every reverse-proxy hop, configure only owned proxy networks as
trusted, ensure the edge proxy sanitizes forwarding headers, and test a disallowed external
address. Health checks and local administrative traffic must be added explicitly if required.

## Tests

`tests/Unit/Middleware/IPRangeMiddlewareTest.php` covers direct authorization, the removed
localhost bypass, trusted and untrusted forwarding metadata, multiple proxy hops, spoofed chain
entries, malformed fields, IPv6 CIDRs, and invalid wildcard/hostname rules. Deployment tests
should additionally exercise the real proxy and PHP server configuration because application
tests cannot prove that an edge proxy sanitizes inbound headers.

`tests/Unit/Controllers/AbstractLoginControllerTest.php` covers the atomic attempt boundary,
trusted forwarded client identity, successful reset, and cache failure behavior.
