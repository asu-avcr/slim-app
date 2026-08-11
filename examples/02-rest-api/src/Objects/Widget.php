<?php

declare(strict_types=1);

namespace SlimAppExample\RestApi\Objects;

use SlimApp\Objects\JsonObject;


class Widget extends JsonObject
// Define the API's validated input and output projection for one widget.
{
    protected const JSON_SCHEMA = __DIR__ . '/../schemas/widget.json';

    // Only these client-supplied fields may be assigned during hydration.
    protected const JSON_WRITABLE_PROPERTIES = ['name', 'quantity'];

    // Only these fields may be exposed when JsonSerializable produces output.
    protected const JSON_READABLE_PROPERTIES = ['name', 'quantity'];

    protected string $name;
    protected int $quantity;
}
