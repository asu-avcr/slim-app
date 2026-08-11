<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Utils;

use PHPUnit\Framework\TestCase;

use function SlimApp\Utils\base32_encode;
use function SlimApp\Utils\decrypt;
use function SlimApp\Utils\encrypt;
use function SlimApp\Utils\json_array_to_object;
use function SlimApp\Utils\json_decrypt;
use function SlimApp\Utils\json_encrypt;
use function SlimApp\Utils\random_string;
use function SlimApp\Utils\random_string_base32;
use function SlimApp\Utils\random_string_ci;
use function SlimApp\Utils\urlsafe_b64decode;
use function SlimApp\Utils\urlsafe_b64encode;


class UtilsTest extends TestCase
// Unit tests for reusable conversion, encoding, encryption, and random-value helpers.
{
    public function test_json_arrays_convert_to_objects_without_changing_lists(): void
    // Verify associative projections become objects while JSON lists remain arrays.
    {
        $result = json_array_to_object([
            'name' => 'root',
            'items' => [
                ['name' => 'first'],
                ['name' => 'second'],
            ],
        ]);

        self::assertSame('root', $result->name);
        self::assertIsArray($result->items);
        self::assertSame('first', $result->items[0]->name);
        self::assertSame('second', $result->items[1]->name);
    }


    public function test_urlsafe_base64_round_trip_preserves_binary_data(): void
    // Verify the URL-safe representation round-trips arbitrary bytes.
    {
        $payload = "binary\0payload\xff";

        self::assertSame($payload, urlsafe_b64decode(urlsafe_b64encode($payload)));
    }


    public function test_encryption_round_trip_preserves_plaintext(): void
    // Verify encrypted strings can be recovered with the same key.
    {
        $plaintext = 'sensitive test payload';
        $encrypted = encrypt($plaintext, 'test-key');

        self::assertNotSame($plaintext, $encrypted);
        self::assertSame($plaintext, decrypt($encrypted, 'test-key'));
    }


    public function test_json_encryption_round_trip_preserves_data(): void
    // Verify JSON encryption preserves strings, numbers, lists, and Unicode.
    {
        $data = [
            'name' => 'Příliš žluťoučký kůň',
            'count' => 3,
            'numeric_string' => '00123',
            'items' => ['one', 'two'],
        ];

        self::assertSame($data, json_decrypt(json_encrypt($data, 'test-key'), 'test-key'));
    }


    public function test_invalid_base64_is_rejected_during_decryption(): void
    // Verify malformed transport input produces a catchable validation error.
    {
        $this->expectException(\Exception::class);
        $this->expectExceptionMessage('invalid data');

        decrypt('not valid base64!', 'test-key');
    }


    public function test_random_helpers_honor_length_case_and_alphabet(): void
    // Verify generated values comply with each public helper's contract.
    {
        $mixed = random_string(24);
        $lower = random_string_ci(24);
        $upper = random_string_ci(24, TRUE);
        $base32 = random_string_base32(24);

        self::assertSame(24, strlen($mixed));
        self::assertMatchesRegularExpression('/^[0-9a-z]{24}$/', $lower);
        self::assertMatchesRegularExpression('/^[0-9A-Z]{24}$/', $upper);
        self::assertMatchesRegularExpression('/^[A-Z2-7]{24}$/', $base32);
    }


    public function test_base32_encoding_is_deterministic_and_uses_the_documented_alphabet(): void
    // Verify equal inputs yield a stable uppercase Base32-compatible representation.
    {
        $first = base32_encode('SlimApp');
        $second = base32_encode('SlimApp');

        self::assertSame($first, $second);
        self::assertMatchesRegularExpression('/^[A-Z2-7]+$/', $first);
    }
}
