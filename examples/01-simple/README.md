# 01 — Basic web application

## Purpose

This is the smallest intended SlimApp website. It demonstrates:

- a public front controller;
- YAML configuration and a no-op logger;
- one controller registering two routes;
- Twig layout inheritance and escaped controller data;
- PSR-7 request access without exposing `$_SERVER` to templates.

Every source and template contains comments explaining its role. The application is intentionally
small; it does not include sessions, authentication, persistence, or external services.

## Request flow

`public/index.php` loads `src/Application.php` and runs the app. `Application` configures Twig and
delegates route registration to `HomeController`. Slim's Twig middleware attaches the view to the
request, and each controller method renders one child template into the PSR-7 response.

Endpoints:

| Method | Path | Purpose |
| --- | --- | --- |
| `GET` | `/` | Render the landing page. |
| `GET` | `/example` | Render selected PSR-7 request data and controller values. |

## Run it

The PHP YAML extension is required because `ConfigService` reads `conf/config.yaml`:

```bash
php -S 127.0.0.1:8081 -t examples/01-simple/public
```

Open `http://127.0.0.1:8081/`. Apache users can use the commented `.htaccess` rewrite.

The source first looks for `vendor/autoload.php` inside a copied project and then falls back to
this repository's dependencies. After copying the example elsewhere, run `composer install` in
that project. Set `application.debug` to `false` before production deployment.

See the [Slim 4 request lifecycle](https://www.slimframework.com/docs/v4/objects/request.html)
and the repository's [configuration](../../docs/configuration.md) and
[application runtime](../../docs/application-runtime.md) contracts.
