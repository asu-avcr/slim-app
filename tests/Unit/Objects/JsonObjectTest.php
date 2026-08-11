<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Objects;

use PHPUnit\Framework\TestCase;
use SlimApp\Objects\JsonObject;


class SchemaBackedObject extends JsonObject
// Schema-backed fixture used to exercise object hydration and serialization.
{
    protected const JSON_SCHEMA = __DIR__ . '/../../Fixtures/json-object.schema.json';

    protected $name;
    protected bool $enabled = TRUE;


    public function name_replace(mixed $name): void
    // Replace the fixture name so serialization validation can be tested independently.
    {
        $this->name = $name;
    }
}




class NestedChildObject extends JsonObject
// Nested child fixture for recursive hydration.
{
    protected string $name;
}




class NestedParentObject extends JsonObject
// Parent fixture containing another JsonObject.
{
    protected NestedChildObject $child;
}




class DateObject extends JsonObject
// Fixture containing a date, an optional default, and static metadata.
{
    protected \DateTime $date;
    protected ?string $note = NULL;
    protected static string $kind = 'date-fixture';
}




class JsonObjectTest extends TestCase
// Unit tests for reflective JSON object hydration and serialization.
{
    public function test_schema_backed_object_hydrates_and_serializes(): void
    // Verify valid JSON data populates protected properties and serializes consistently.
    {
        $object = SchemaBackedObject::create_from_json((object) [
            'name' => 'example',
            'enabled' => TRUE,
        ]);

        self::assertSame('example', $object->name);
        self::assertTrue($object->enabled);
        self::assertSame([
            'name' => 'example',
            'enabled' => TRUE,
        ], $object->jsonSerialize());
    }


    public function test_hydration_rejects_schema_violation(): void
    // Verify invalid input is rejected before reflective assignment.
    {
        $this->expectException(\Exception::class);

        SchemaBackedObject::create_from_json((object) [
            'name' => '',
            'enabled' => 'yes',
        ]);
    }


    public function test_subclass_schema_is_enforced_during_serialization(): void
    // Verify serialization uses the concrete object's schema instead of the base constant.
    {
        $object = SchemaBackedObject::create_from_json((object) [
            'name' => 'example',
            'enabled' => TRUE,
        ]);
        $object->name_replace(42);

        $this->expectException(\Exception::class);
        $object->jsonSerialize();
    }


    public function test_nested_objects_are_hydrated_recursively(): void
    // Verify typed JsonObject properties invoke recursive hydration.
    {
        $object = NestedParentObject::create_from_json((object) [
            'child' => (object) [
                'name' => 'nested',
            ],
        ]);

        self::assertInstanceOf(NestedChildObject::class, $object->child);
        self::assertSame('nested', $object->child->name);
        self::assertSame([
            'child' => [
                'name' => 'nested',
            ],
        ], $object->jsonSerialize());
    }


    public function test_missing_required_property_is_rejected(): void
    // Verify reflective hydration rejects incomplete projections.
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('missing property');

        NestedParentObject::create_from_json((object) []);
    }


    public function test_unknown_property_access_is_rejected(): void
    // Verify the read-only property facade rejects unknown names.
    {
        $object = SchemaBackedObject::create_from_json((object) [
            'name' => 'example',
            'enabled' => TRUE,
        ]);

        $this->expectException(\Exception::class);
        $object->missing;
    }


    public function test_defaults_and_static_properties_are_not_required_input(): void
    // Verify hydration only requires uninitialized instance state.
    {
        $object = DateObject::create_from_json((object) [
            'date' => '2026-08-11',
        ]);

        self::assertSame('2026-08-11', $object->date->format('Y-m-d'));
        self::assertNull($object->note);
        self::assertSame([
            'date' => $object->date,
            'note' => NULL,
        ], $object->jsonSerialize());
    }


    public function test_invalid_date_is_rejected_with_domain_error(): void
    // Verify impossible calendar dates cannot trigger a method call on false.
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('invalid date property');

        DateObject::create_from_json((object) [
            'date' => '2026-02-31',
        ]);
    }
}
