# 04 — Network policy and reverse-proxy trust

## Purpose

This example demonstrates a complete network authorization boundary around a SlimApp:

- exact IPv4/IPv6 and CIDR client allow-listing with `IPRangeMiddleware`;
- direct-client operation that ignores spoofable forwarding headers;
- explicit reverse-proxy trust and right-to-left `X-Forwarded-For` resolution;
- canonical absolute links that never derive their origin from request headers;
- no-cache handling for ordinary and network-policy responses; and
- an outer Slim error boundary that catches downstream exceptions.

This is defense in depth, not a replacement for a firewall, private listener, VPN, or identity-based
authorization. Source IPs may represent NAT gateways or shared clients, and deployment routing can
change independently of application code.

## Structure and request flow

`public/index.php` loads `src/Application.php`. The application validates `conf/config.yaml`,
registers `NetworkController`, and adds the middleware in Slim's last-in, first-out order:

```text
request -> error middleware -> no-cache -> IP allow-list -> controller
```

`IPRangeMiddleware` resolves the authoritative client and rejects it before controller execution.
The status route independently uses the shared `ClientIpResolver` to display that normalized address;
it never reflects the raw `X-Forwarded-For` value.

Endpoints:

| Method | Path | Result |
| --- | --- | --- |
| `GET` | `/` | JSON policy status and canonical links, `200` for an allowed client |
| `GET` | `/demo/error` | Intentional exception converted by Slim to `500` |

Valid but disallowed clients receive `403`. A malformed forwarding field from a trusted proxy
receives `400`. A missing or invalid `REMOTE_ADDR` fails closed with `500`.

## Run the direct-client example

The PHP YAML extension is required. Start PHP so requests arrive directly from loopback, which is
explicitly present in `allowed_hosts`:

```bash
php -S 127.0.0.1:8084 -t examples/04-network-policy/public
```

In another terminal:

```bash
curl -i http://127.0.0.1:8084/
curl -i -H 'X-Forwarded-For: 203.0.113.44' http://127.0.0.1:8084/
curl -i http://127.0.0.1:8084/demo/error
```

The first two requests resolve to `127.0.0.1`: direct mode has no trusted proxies and therefore
ignores the supplied header. The error route exists only to illustrate middleware behavior; remove it
when adapting the example. Because error middleware is outermost, its generated `500` response does
not travel back through the inner no-cache middleware. Put mandatory cache and security headers on
the error handler or web-server/edge responses as described in
[application runtime](../../docs/application-runtime.md).

## Reverse-proxy mode

Copy `conf/config.reverse-proxy.yaml.example` to `conf/config.yaml`, then replace all documentation
addresses with the actual public origin, allowed client networks, and the exact proxy addresses seen
in PHP's `REMOTE_ADDR`. `203.0.113.0/24` and `2001:db8::/32` are reserved for documentation and must
not be treated as real production client networks.

The security invariant is:

> A forwarding field is authoritative only when the immediate network peer is trusted, and every
> trusted edge sanitizes untrusted inbound forwarding metadata.

For a single Nginx proxy on the same host, overwrite rather than append the client-supplied field:

```nginx
location / {
    proxy_pass http://127.0.0.1:8084;
    proxy_set_header Host network.example.test;
    proxy_set_header X-Forwarded-For $remote_addr;
}
```

Nginx documents `proxy_set_header` and `$remote_addr` in its
[HTTP proxy module reference](https://nginx.org/en/docs/http/ngx_http_proxy_module.html). Do not use
`$proxy_add_x_forwarded_for` at an internet-facing trust boundary unless another owned edge has
already established and sanitized the complete chain; it appends the incoming field.

For a single Apache reverse proxy, discard the inbound field early and let `mod_proxy` add the actual
peer address:

```apache
ProxyRequests Off
RequestHeader unset X-Forwarded-For early
ProxyAddHeaders On
ProxyPass / http://127.0.0.1:8084/
ProxyPassReverse / http://127.0.0.1:8084/
```

See Apache's [`RequestHeader` documentation](https://httpd.apache.org/docs/2.4/mod/mod_headers.html)
and [`ProxyAddHeaders` documentation](https://httpd.apache.org/docs/2.4/mod/mod_proxy.html). Required
modules and directive placement depend on the Apache packaging and virtual-host layout.

With multiple owned proxies, list every address range that may appear on the trusted right-hand end
of the chain. Never trust a broad network merely because application clients also use it. Verify the
result through the real load balancer, proxy, and PHP integration: an in-process application test
cannot prove that an edge overwrites attacker-controlled headers.

## Production checklist

- publish only `public/` and keep `conf/` outside the document root;
- set `debug: false` and configure durable operational logging;
- use the exact external HTTPS `base_url`, including any deployment base path;
- keep the backend listener private and reachable only by declared proxies;
- use explicit IP/CIDR literals—hostnames and wildcards are rejected;
- test allowed, denied, malformed, and spoofed requests through the deployed proxy;
- decide whether health checks and administration need dedicated allow-list entries; and
- apply mandatory headers at the edge when they must also decorate generated error responses.

The canonical behavior and migration details are in
[IP range middleware](../../docs/ip-range-middleware.md) and
[application runtime](../../docs/application-runtime.md). Configuration schema and secret-loading
boundaries are documented in [configuration](../../docs/configuration.md). Slim's execution model is
described in the
[Slim 4 middleware documentation](https://www.slimframework.com/docs/v4/concepts/middleware.html).
