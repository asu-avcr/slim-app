<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\ConfigService;
use SlimApp\Services\CurlException;
use SlimApp\Services\CurlResponse;
use SlimApp\Services\CurlService;
use SlimApp\Services\CurlTlsClientConfig;
use SlimApp\Tests\Support\RecordingCurlService;


class CurlServiceTest extends TestCase
// Unit tests for bounded outbound request policy without network access.
{
    private function service(array $config = []): RecordingCurlService
    // Construct a recording client with one isolated configuration subsection.
    {
        $service = new RecordingCurlService(new ConfigService($config, NULL));
        $service->response = new CurlResponse(200, 'OK');
        return $service;
    }


    public function test_constructs_with_default_transport_policy(): void
    // Verify applications need no curl subsection when the documented defaults are suitable.
    {
        self::assertInstanceOf(CurlService::class, $this->service());
    }


    public function test_invalid_transport_limit_is_rejected(): void
    // Verify unsafe timeout values fail service resolution before network activity.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        $this->service(['request_timeout_seconds' => 121]);
    }


    public function test_form_post_is_encoded_and_never_retried(): void
    // Verify form normalization preserves values and forbids implicit write retries.
    {
        $service = $this->service();

        $response = $service->post_form(
            'https://provider.example.test/send',
            ['number' => '+420123456789', 'text' => 'A&B']
        );

        self::assertSame(200, $response->status_code);
        self::assertSame('POST', $service->request_arguments['method']);
        self::assertSame(0, $service->request_arguments['retries']);
        self::assertSame(
            'number=%2B420123456789&text=A%26B',
            $service->request_arguments['body']
        );
        self::assertContains(
            'Content-Type: application/x-www-form-urlencoded',
            $service->request_arguments['headers']
        );
    }


    public function test_json_post_encoding_failure_prevents_request(): void
    // Verify invalid JSON values fail locally without invoking the transport method.
    {
        $service = $this->service();

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('cannot be encoded');

        $service->post_json('https://provider.example.test/send', ['invalid' => NAN]);
    }


    public function test_json_response_requires_success_status(): void
    // Verify JSON helpers do not treat structured error responses as successful data.
    {
        $service = $this->service();

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('HTTP 503');

        $service->response_json_decode_test(new CurlResponse(503, '{"error":"busy"}'));
    }


    public function test_json_response_requires_object_or_array(): void
    // Verify scalar JSON cannot escape the documented structured-response contract.
    {
        $service = $this->service();

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('object or array');

        $service->response_json_decode_test(new CurlResponse(200, 'true'));
    }


    public function test_non_https_url_is_rejected_before_dns(): void
    // Verify clear-text destinations are rejected without resolving their host.
    {
        $service = $this->service();
        $method = new \ReflectionMethod(CurlService::class, 'url_validate');

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('HTTPS');

        $method->invoke($service, 'http://provider.example.test/send');
    }


    public function test_private_address_is_rejected(): void
    // Verify an explicit loopback destination cannot bypass the public-address boundary.
    {
        $service = $this->service();
        $method = new \ReflectionMethod(CurlService::class, 'url_validate');

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('private or reserved');

        $method->invoke($service, 'https://127.0.0.1/send');
    }


    public function test_header_injection_is_rejected(): void
    // Verify line breaks cannot create a second outbound request header.
    {
        $service = $this->service();
        $method = new \ReflectionMethod(CurlService::class, 'headers_validate');

        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('header is invalid');

        $method->invoke($service, ["Authorization: token\r\nX-Injected: yes"]);
    }


    public function test_tls_client_rejects_missing_files(): void
    // Verify mTLS configuration fails before an outbound connection can be opened.
    {
        $this->expectException(CurlException::class);
        $this->expectExceptionMessage('missing or unreadable');

        new CurlTlsClientConfig(
            '/missing/ca.pem',
            '/missing/certificate.pem',
            '/missing/key.pem'
        );
    }


    public function test_response_success_boundary(): void
    // Verify only 2xx statuses are classified as successful transport responses.
    {
        self::assertFalse((new CurlResponse(199, ''))->successful());
        self::assertTrue((new CurlResponse(200, ''))->successful());
        self::assertTrue((new CurlResponse(299, ''))->successful());
        self::assertFalse((new CurlResponse(300, ''))->successful());
    }
}
