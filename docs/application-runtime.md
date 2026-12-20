# Application runtime

## Purpose

`SlimApp\SlimApp` builds the service container, routes, application middleware, and the
top-level HTTP error boundary. `SlimApp\Controllers\AbstractController::make_url()` provides
absolute URLs for controller extensions using one configured, trusted origin.

Configuration loading, layered schemas, and secret-handling boundaries are documented in
[configuration](configuration.md). Shared container names and service initialization are documented
in [application services](services.md).

The request lifecycle follows the
[Slim 4 middleware documentation](https://www.slimframework.com/docs/v4/concepts/middleware.html).

## Error boundary and middleware order

Construction performs these phases in order:

1. configure container services;
2. add Twig support when configured;
3. register routes;
4. register application middleware;
5. add Slim error middleware.

Slim executes middleware last-in, first-out. Adding error middleware last therefore makes it
the outermost request boundary: it converts exceptions from routing, controllers, Twig, and
application middleware into HTTP error responses. Exceptions during application construction
remain startup failures and are not converted because no request is being handled.

An error response created by the outer boundary does not pass back through inner application
middleware. Headers that must also exist on error responses should be configured on the error
handler or at the web server/edge, rather than relying on an inner response-decorating
middleware.

Applications overriding `setup_error_handler(Slim\App $app)` must add their error middleware
inside that hook. `SlimApp` calls the hook after `middleware()`; overrides should not register
another error boundary earlier in application setup.

The built-in 404 page extends `templates/html-bootstrap5/html-bootstrap5.twig.html`.
This layout loads Bootstrap 5.3.9 (CSS and JavaScript bundle) and Bootstrap Icons 1.13.2
(stylesheet) from jsDelivr. The browser checks a SHA-384 integrity digest for each of the
three resources. Projects that self-host these assets can override the
`html_styles_bootstrap` and `html_body_scripts_bootstrap` Twig blocks in their templates.

## Canonical base URL

Configure the externally visible application origin and optional deployment path:

```yaml
application:
    base_url: https://accounts.example.test/portal
```

`application.base_url` is optional for applications that never generate an absolute URL. It is
required when a controller calls the protected extension method:

```php
protected function make_url(string $path): string;
```

The value must be an absolute `http` or `https` URL with a host. An optional port and base path
are supported. User information, a query, a fragment, malformed URLs, and control characters
are rejected with `RuntimeException`. The runtime validation is stricter than the shared schema
because it validates the complete authority only when the feature is used.

`$path` must be application-relative. Leading slashes are normalized, and its query or fragment
is preserved. Absolute URLs, network-path references, URI schemes, and control characters are
rejected with `InvalidArgumentException`:

```php
$reset_url = $this->make_url('/password/reset?token=' . rawurlencode($token));
// https://accounts.example.test/portal/password/reset?token=...
```

The request `Host`, scheme, `Forwarded`, and `X-Forwarded-*` fields are never consulted. This
prevents an attacker-controlled request authority from entering password-reset links, redirects,
or messages. Callers remain responsible for safely encoding dynamic path and query components.

## Compatibility and migration

Earlier `make_url()` behavior read `$_SERVER['REQUEST_SCHEME']` and `$_SERVER['HTTP_HOST']`.
Every application that calls this method must add `application.base_url` before deployment.
Choose the single public URL users should receive; for a subdirectory deployment, include that
base path. Applications with multiple public origins should select them through an explicit
application policy rather than request-header inference.

Changing middleware order means errors raised by application middleware are now consistently
handled, but inner response middleware no longer decorates responses created by the error
boundary. Verify required security and cache headers on 4xx and 5xx responses at deployment.

## Tests

`tests/Integration/Http/SlimAppTest.php` verifies that an application-middleware exception is
converted to HTTP 500. `tests/Unit/Controllers/AbstractControllerTest.php` covers base paths,
untrusted process request state, missing configuration, and origin-replacement attempts.
