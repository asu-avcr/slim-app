# 02 — JSON REST API

## Purpose

This example demonstrates the current JSON-oriented SlimApp contracts:

- `BodyJsonParserMiddleware` for `application/json` and structured `+json` bodies;
- PSR-7 request and response handling;
- a JSON-only controller with meaningful HTTP status codes;
- `JsonObject` schema validation and explicit read/write projections;
- canonical absolute discovery links from `application.base_url`;
- no-cache response middleware and structured, non-sensitive validation logging.

It deliberately does not include authentication or persistence. `POST /api/widgets/validate`
validates and normalizes a representation, but does not save it or claim to create a resource. A real
application should inject a persistence service and test its transaction/failure behavior.

## Structure and request flow

`public/index.php` loads `src/Application.php`. The application validates `conf/config.yaml`, adds
JSON parsing and no-cache middleware, and registers `WidgetController`. The controller passes a
decoded JSON object to `Widget`, whose schema constrains values while its projection constants
control which PHP properties may be written or exposed.

JSON schemas cannot contain comments, so their roles are:

- `src/schemas/config.json` requires the canonical API origin;
- `src/schemas/widget.json` accepts only `name` and `quantity`, with bounded values.

Endpoints:

| Method | Path | Success | Validation failure |
| --- | --- | --- | --- |
| `GET` | `/` | API discovery document with canonical absolute links, `200` | — |
| `GET` | `/api/widgets` | Demonstration collection, `200` | — |
| `POST` | `/api/widgets/validate` | Normalized representation, `200` | `400` for a non-object body; `422` for an invalid document |

## Run it

The PHP YAML extension is required:

```bash
php -S 127.0.0.1:8082 -t examples/02-rest-api/public
```

In another terminal:

```bash
curl http://127.0.0.1:8082/api/widgets

curl -i \
    -H 'Content-Type: application/json' \
    -d '{"name":"Example widget","quantity":3}' \
    http://127.0.0.1:8082/api/widgets/validate
```

Update `application.base_url` whenever the public scheme, host, port, or base path changes. Never
derive it from an incoming `Host` or forwarding header. Set `debug: false` and configure durable
logging for production.

See [JSON object projections](../../docs/json-object.md),
[configuration](../../docs/configuration.md),
[application runtime](../../docs/application-runtime.md), and the
[Slim 4 response documentation](https://www.slimframework.com/docs/v4/objects/response.html).
