# JSON object projections

## Purpose

`SlimApp\Objects\JsonObject` maps decoded JSON objects to typed PHP objects and implements
`JsonSerializable`. Hydration and serialization use separate explicit projections so reflected
internal state is never writable or readable merely because a property exists.

## Public extension contract

A subclass declares protected constants containing ordered property-name lists:

```php
class AccountInput extends JsonObject
{
    protected const JSON_SCHEMA = __DIR__ . '/account.schema.json';
    protected const JSON_WRITABLE_PROPERTIES = ['display_name', 'birthday'];
    protected const JSON_READABLE_PROPERTIES = ['display_name', 'birthday', 'status'];

    protected string $display_name;
    protected \DateTime $birthday;
    protected string $status = 'pending';
}
```

- `JSON_WRITABLE_PROPERTIES` is the complete input allow-list used by
  `public static function create_from_json(object $json): static`.
- `JSON_READABLE_PROPERTIES` is the complete output allow-list used by
  `public function jsonSerialize(): mixed`.
- Both defaults are empty. A subclass that declares neither accepts only an empty object and
  serializes to an empty array.
- Names must be unique, non-empty strings that resolve to protected or public, non-static
  instance properties. Unknown, private, static, duplicate, and malformed declarations throw
  `LogicException` when the projection is used.

Input keys outside the writable projection throw `UnexpectedValueException`. Every writable
property without a declared default is required. A missing property with a default retains that
default. PHP property types remain the final assignment boundary.

Named properties whose type extends `JsonObject` are hydrated recursively from JSON objects.
`DateTime` properties accept exact `Y-m-d` strings and reject impossible dates. Nullable named
class properties accept `null`. Unsupported object values and invalid dates throw
`UnexpectedValueException`.

Serialization emits properties in readable-projection order. An uninitialized readable
property throws `UnexpectedValueException`; nested `JsonSerializable` values are serialized
recursively. The operation changes no external state.

## Schema interaction and authorization

When `JSON_SCHEMA` is set, input is validated before hydration and output is validated after
the readable projection is built. Missing or unreadable schemas throw `RuntimeException`; schema
violations throw `Exception` containing the formatted validator errors.

A JSON schema constrains data shape and values. It is not an authorization boundary. The
writable projection decides which application properties an input may change, while the
readable projection decides which properties an output may disclose. Schema `required` and
`additionalProperties` rules must describe the relevant input and output projections if the
same schema is used for both operations.

The inherited `__get()` convenience accessor is separate from JSON serialization and can expose
an existing property to trusted PHP code. Do not pass arbitrary user-selected property names to
it.

## Compatibility and migration

This is a breaking, fail-closed extension-contract change. Earlier versions reflected every
protected and public instance property for both hydration and serialization. Existing subclasses
must inventory their external JSON contract and add both projection constants before accepting
or emitting fields again.

Keep authorization flags, role assignments, ownership identifiers, secrets, and persistence-only
metadata out of `JSON_WRITABLE_PROPERTIES`. Keep secrets and backend-only state out of
`JSON_READABLE_PROPERTIES`. Prefer distinct input and output classes when their schemas or
lifecycle differ substantially.

## Tests

`tests/Unit/Objects/JsonObjectTest.php` covers schema validation, nested objects, dates, defaults,
missing input, fail-closed defaults, invalid declarations, separate read/write projections, and
rejection of an attempted authorization-state overwrite.

