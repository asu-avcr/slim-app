<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\ConfigService;


class ConfigServiceTest extends TestCase
// Unit tests for configuration loading, lookup, and validation.
{
    public function test_config_service_loads_utility_dependency_without_application_bootstrap(): void
    // Verify array configuration validation does not depend on constructing SlimApp first.
    {
        $config = new ConfigService(['application' => ['debug' => FALSE]], NULL);

        self::assertFalse($config->debug);
    }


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


    public function test_network_trust_configuration_is_accepted_by_shared_schema(): void
    // verify the canonical proxy and client allow-list properties accept their documented shape.
    {
        $config = new ConfigService([
            'application' => [
                'allowed_hosts' => ['192.0.2.0/24'],
                'trusted_proxies' => ['127.0.0.1'],
                'client_ip_header' => 'X-Forwarded-For',
            ],
        ]);

        self::assertSame(
            ['127.0.0.1'],
            $config->get('application.trusted_proxies')
        );
    }


    public function test_unknown_client_ip_header_is_rejected_by_shared_schema(): void
    // verify a misspelled or unsupported forwarding header cannot silently become trusted.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new ConfigService([
            'application' => [
                'client_ip_header' => 'Forwarded',
            ],
        ]);
    }


    public function test_non_http_canonical_base_url_is_rejected_by_shared_schema(): void
    // Verify canonical absolute URLs cannot select an unsupported protocol.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new ConfigService([
            'application' => [
                'base_url' => 'ftp://app.example.test',
            ],
        ]);
    }
}
