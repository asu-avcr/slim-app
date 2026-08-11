<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\ConfigService;


class ConfigServiceTest extends TestCase
// Unit tests for configuration loading, lookup, and validation.
{
    public function test_nested_values_defaults_and_debug_are_available(): void
    // Verify array configuration exposes nested values and documented defaults.
    {
        $config = new ConfigService([
            'application' => [
                'debug' => TRUE,
                'name' => 'test-app',
            ],
        ]);

        self::assertTrue($config->debug);
        self::assertSame('test-app', $config->get('application.name'));
        self::assertSame('fallback', $config->get('application.missing', 'fallback'));
    }


    public function test_subsection_returns_an_independent_configuration_view(): void
    // Verify subsections retain nested data without exposing unrelated settings.
    {
        $config = new ConfigService([
            'application' => [
                'debug' => FALSE,
            ],
            'cache' => [
                'namespace' => 'tests',
            ],
        ]);

        $cache_config = $config->subsection('cache');

        self::assertSame('tests', $cache_config->get('namespace'));
        self::assertNull($cache_config->get('application'));
    }


    public function test_default_schema_rejects_missing_application_configuration(): void
    // Verify the canonical configuration schema is enforced by default.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new ConfigService([]);
    }


    public function test_missing_configuration_file_is_rejected(): void
    // Verify a missing file fails before parsing or validation.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config file');

        new ConfigService(__DIR__ . '/missing-config.yaml');
    }


    public function test_custom_schema_reports_validation_failure(): void
    // Verify callers can validate the loaded projection against another schema.
    {
        $config = new ConfigService([
            'application' => [
                'debug' => FALSE,
            ],
        ], NULL);

        $result = $config->validate(json_encode([
            'type' => 'object',
            'required' => ['database'],
        ], JSON_THROW_ON_ERROR));

        self::assertFalse($result->isValid());
    }


    public function test_custom_schema_does_not_bypass_internal_schema(): void
    // Verify application validation still requires the shared application section.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new ConfigService([
            'feature' => [],
        ], __DIR__ . '/../../Fixtures/application-config.schema.json');
    }
}
