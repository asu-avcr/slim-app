<?php

declare(strict_types=1);

namespace SlimApp\Tests\Support;

use SlimApp\Services\CurlResponse;
use SlimApp\Services\CurlService;
use SlimApp\Services\CurlTlsClientConfig;


class RecordingCurlService extends CurlService
// Record normalized request arguments without opening an outbound connection.
{
    public array $request_arguments = [];
    public CurlResponse $response;


    protected function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $retries,
        ?CurlTlsClientConfig $tls_client = NULL
    ): CurlResponse
    // Capture one request after public convenience methods normalize it.
    {
        $this->request_arguments = [
            'method' => $method,
            'url' => $url,
            'headers' => $headers,
            'body' => $body,
            'retries' => $retries,
            'tls_client' => $tls_client,
        ];
        return $this->response;
    }


    public function response_json_decode_test(CurlResponse $response): array
    // Expose protected JSON response parsing for isolated contract tests.
    {
        return $this->response_json_decode($response);
    }
}
