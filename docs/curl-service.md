# cURL service

## Purpose

`SlimApp\Services\CurlService` is the shared outbound HTTP client registered as `curl` in every
SlimApp container. It provides one bounded transport policy for integrations that would otherwise
configure PHP cURL independently. This service is unrelated to Slim's inbound PSR-7 request and
middleware lifecycle, documented by the
[Slim 4 request documentation](https://www.slimframework.com/docs/v4/objects/request.html).

The service performs synchronous external network I/O. Applications remain responsible for
deciding when that side effect is allowed, whether a business operation is idempotent, and how a
provider failure is presented to callers.

## Configuration

The optional top-level `curl` subsection accepts:

```yaml
curl:
    connect_timeout_seconds: 3
    request_timeout_seconds: 15
    max_response_bytes: 1048576
    get_retries: 1
```

`connect_timeout_seconds` is limited to 1–30, `request_timeout_seconds` to 1–120,
`max_response_bytes` to 1–10485760, and `get_retries` to 0–3. The displayed values are the defaults.
Configuration is validated against `schemas/curl.json` when the lazy service is first resolved.

## Public interface

```php
get(string $url, array $headers = []): CurlResponse
post_form(
    string $url,
    array $fields,
    array $headers = [],
    ?CurlTlsClientConfig $tls_client = null
): CurlResponse
post_json(string $url, array $payload, array $headers = []): CurlResponse
get_json(string $url, array $headers = []): array
post_json_response(string $url, array $payload, array $headers = []): array
```

`get()` may retry retryable transport failures up to `get_retries`. POST requests are never retried
because doing so could duplicate an external write. `post_form()` applies
`application/x-www-form-urlencoded`; `post_json()` applies `application/json` and throws before
network access when encoding fails.

`CurlResponse` exposes readonly `status_code` and `body` properties plus `successful(): bool`.
The base request methods return non-2xx responses normally so provider adapters can interpret their
own HTTP contract. JSON convenience methods require a 2xx response and a JSON object or array.

## Mutual TLS

Construct `CurlTlsClientConfig` with absolute, readable paths:

```php
$tls = new CurlTlsClientConfig(
    ca_file: '/run/secrets/provider-ca.pem',
    certificate_file: '/run/secrets/client-cert.pem',
    private_key_file: '/run/secrets/client-key.pem',
    certificate_password: null,
    private_key_password: null
);

$response = $curl->post_form($url, $fields, tls_client: $tls);
```

The constructor rejects missing or unreadable files before network access. Passwords are passed to
cURL but are never included in `CurlException` messages. File permissions, certificate rotation,
key formats, and secret delivery remain deployment responsibilities.

## Security and errors

Only HTTPS URLs without embedded user credentials are accepted. The service resolves the host,
rejects private/reserved results, pins accepted IPv4 and IPv6 addresses with `CURLOPT_RESOLVE`,
disables redirects, permits only HTTPS, verifies the peer and hostname, and rejects malformed or
line-breaking request headers. This SSRF boundary means the service is not suitable for intentional
calls to loopback, private networks, or reserved test ranges.

Response bodies are retained only up to `max_response_bytes`. `CurlException` reports validation,
encoding, response-limit, DNS, and transport failures without including request secrets or response
content. Its readonly `retryable` property is transport-policy metadata used internally by GET.

The service does not log. Callers may log provider identity, status, and safe operational metadata,
but must not log authorization headers, certificate passwords, private keys, complete sensitive
payloads, or untrusted response bodies.

## Tests and compatibility

`tests/Unit/Services/CurlServiceTest.php` covers configuration bounds, URL/header rejection, JSON
semantics, response classification, mTLS file validation, and request encoding without outbound
traffic.
`tests/Integration/Http/SlimAppTest.php` verifies that one lazy shared instance is available through
the application container. PHP 8.2+, the PHP cURL extension, and libcurl HTTPS support are required.
