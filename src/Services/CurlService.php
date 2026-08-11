<?php

declare(strict_types=1);

namespace SlimApp\Services;


class CurlService extends AbstractService
// Execute bounded outbound HTTPS requests using one application-wide transport policy.
{
    const CONFIG_SCHEMA = 'schemas/curl.json';

    protected int $connect_timeout;
    protected int $request_timeout;
    protected int $max_response_bytes;
    protected int $get_retries;


    protected function initialize(): void
    // Retain validated transport limits, applying documented defaults when omitted.
    {
        $this->connect_timeout = $this->config->get('connect_timeout_seconds', 3);
        $this->request_timeout = $this->config->get('request_timeout_seconds', 15);
        $this->max_response_bytes = $this->config->get('max_response_bytes', 1048576);
        $this->get_retries = $this->config->get('get_retries', 1);
    }


    public function get(string $url, array $headers = []): CurlResponse
    // Send one idempotent GET request and retry only retryable transport failures.
    {
        return $this->request('GET', $url, $headers, NULL, $this->get_retries);
    }


    public function post_form(
        string $url,
        array $fields,
        array $headers = [],
        ?CurlTlsClientConfig $tls_client = NULL
    ): CurlResponse
    // Send one non-retried URL-encoded form POST with optional mutual-TLS credentials.
    {
        $headers[] = 'Content-Type: application/x-www-form-urlencoded';
        return $this->request(
            'POST',
            $url,
            $headers,
            http_build_query($fields),
            0,
            $tls_client
        );
    }


    public function post_json(string $url, array $payload, array $headers = []): CurlResponse
    // Send one non-retried JSON POST after locally encoding the payload.
    {
        try {
            $body = json_encode($payload, JSON_THROW_ON_ERROR | JSON_PRESERVE_ZERO_FRACTION);
        } catch (\JsonException $e) {
            throw new CurlException('Curl JSON request payload cannot be encoded.', FALSE, 0, $e);
        }

        $headers[] = 'Content-Type: application/json';
        return $this->request('POST', $url, $headers, $body, 0);
    }


    public function get_json(string $url, array $headers = []): array
    // Return a successful GET response decoded as a JSON object or array.
    {
        return $this->response_json_decode($this->get($url, $headers));
    }


    public function post_json_response(string $url, array $payload, array $headers = []): array
    // Return a successful JSON POST response decoded as a JSON object or array.
    {
        return $this->response_json_decode($this->post_json($url, $payload, $headers));
    }


    protected function request(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        int $retries,
        ?CurlTlsClientConfig $tls_client = NULL
    ): CurlResponse
    // Validate request metadata and execute it within the configured retry policy.
    {
        $this->headers_validate($headers);
        $resolved_host = $this->url_validate($url);
        $attempt = 0;

        do {
            try {
                return $this->request_perform(
                    $method,
                    $url,
                    $headers,
                    $body,
                    $resolved_host,
                    $tls_client
                );
            } catch (CurlException $e) {
                if (!$e->retryable || $attempt >= $retries) throw $e;
                $attempt++;
                usleep(100000 * $attempt);
            }
        } while (TRUE);
    }


    protected function request_perform(
        string $method,
        string $url,
        array $headers,
        ?string $body,
        array $resolved_host,
        ?CurlTlsClientConfig $tls_client
    ): CurlResponse
    // Apply the fixed transport profile and retain at most the configured response size.
    {
        $handle = curl_init();
        if ($handle === FALSE) throw new CurlException('Curl client cannot be initialized.');

        $response = '';
        $response_too_large = FALSE;
        $max_response_bytes = $this->max_response_bytes;

        try {
            curl_setopt_array($handle, [
                CURLOPT_URL => $url,
                CURLOPT_RETURNTRANSFER => FALSE,
                CURLOPT_HTTPHEADER => $headers,
                CURLOPT_HTTP_VERSION => CURL_HTTP_VERSION_1_1,
                CURLOPT_CONNECTTIMEOUT => $this->connect_timeout,
                CURLOPT_TIMEOUT => $this->request_timeout,
                CURLOPT_FOLLOWLOCATION => FALSE,
                CURLOPT_MAXREDIRS => 0,
                CURLOPT_ENCODING => '',
                CURLOPT_SSL_VERIFYPEER => TRUE,
                CURLOPT_SSL_VERIFYHOST => 2,
                CURLOPT_PROTOCOLS => CURLPROTO_HTTPS,
                CURLOPT_RESOLVE => $resolved_host,
                CURLOPT_WRITEFUNCTION => static function ($handle, string $chunk) use (
                    &$response,
                    &$response_too_large,
                    $max_response_bytes
                ): int {
                    if (strlen($response) + strlen($chunk) > $max_response_bytes) {
                        $response_too_large = TRUE;
                        return 0;
                    }
                    $response .= $chunk;
                    return strlen($chunk);
                },
            ]);

            if ($method === 'POST') {
                curl_setopt_array($handle, [CURLOPT_POST => TRUE, CURLOPT_POSTFIELDS => $body]);
            }
            if ($tls_client) $this->tls_client_apply($handle, $tls_client);

            $result = curl_exec($handle);
            if ($response_too_large) {
                throw new CurlException('Curl response exceeds the configured size limit.');
            }
            if ($result === FALSE) {
                throw new CurlException(
                    'Curl request failed with error ' . curl_errno($handle) . '.',
                    TRUE
                );
            }

            return new CurlResponse(
                (int) curl_getinfo($handle, CURLINFO_RESPONSE_CODE),
                $response
            );
        } finally {
            curl_close($handle);
        }
    }


    protected function tls_client_apply(\CurlHandle $handle, CurlTlsClientConfig $tls_client): void
    // Apply one validated CA bundle, client certificate, and private key to the request.
    {
        curl_setopt($handle, CURLOPT_CAINFO, $tls_client->ca_file);
        curl_setopt($handle, CURLOPT_SSLCERT, $tls_client->certificate_file);
        curl_setopt($handle, CURLOPT_SSLKEY, $tls_client->private_key_file);
        if ($tls_client->certificate_password !== NULL) {
            curl_setopt($handle, CURLOPT_SSLCERTPASSWD, $tls_client->certificate_password);
        }
        if ($tls_client->private_key_password !== NULL) {
            curl_setopt($handle, CURLOPT_SSLKEYPASSWD, $tls_client->private_key_password);
        }
    }


    protected function response_json_decode(CurlResponse $response): array
    // Require a successful response containing a JSON object or array.
    {
        if (!$response->successful()) {
            throw new CurlException("Curl request returned HTTP {$response->status_code}.");
        }

        try {
            $decoded = json_decode($response->body, TRUE, 512, JSON_THROW_ON_ERROR);
        } catch (\JsonException $e) {
            throw new CurlException(
                "Curl response at HTTP {$response->status_code} is not valid JSON.",
                FALSE,
                0,
                $e
            );
        }
        if (!is_array($decoded)) {
            throw new CurlException(
                "Curl response at HTTP {$response->status_code} must be a JSON object or array."
            );
        }
        return $decoded;
    }


    protected function url_validate(string $url): array
    // Restrict requests to public HTTPS destinations and return pinned DNS entries for cURL.
    {
        $parts = parse_url($url);
        $scheme = is_array($parts) ? ($parts['scheme'] ?? NULL) : NULL;
        $host = is_array($parts) ? ($parts['host'] ?? NULL) : NULL;
        if (!is_string($scheme)
            || strtolower($scheme) !== 'https'
            || !is_string($host)
            || $host === ''
            || isset($parts['user'])
            || isset($parts['pass'])) {
            throw new CurlException('Curl URL must be an HTTPS URL without user credentials.');
        }

        $addresses = $this->host_public_addresses(strtolower($host));
        $port = isset($parts['port']) ? (int) $parts['port'] : 443;
        return array_map(
            static fn(string $address): string => sprintf(
                '%s:%d:%s',
                $host,
                $port,
                str_contains($address, ':') ? "[{$address}]" : $address
            ),
            $addresses
        );
    }


    protected function host_public_addresses(string $host): array
    // Resolve and accept only public addresses so DNS rebinding cannot target an internal service.
    {
        $addresses = filter_var($host, FILTER_VALIDATE_IP) !== FALSE
            ? [$host]
            : (gethostbynamel($host) ?: []);

        if (filter_var($host, FILTER_VALIDATE_IP) === FALSE && function_exists('dns_get_record')) {
            $ipv6_records = dns_get_record($host, DNS_AAAA);
            if (is_array($ipv6_records)) {
                foreach ($ipv6_records as $record) {
                    if (isset($record['ipv6']) && is_string($record['ipv6'])) {
                        $addresses[] = $record['ipv6'];
                    }
                }
            }
        }

        $addresses = array_values(array_unique($addresses));
        if ($addresses === []) throw new CurlException('Curl URL host cannot be resolved.');
        foreach ($addresses as $address) {
            if (filter_var(
                $address,
                FILTER_VALIDATE_IP,
                FILTER_FLAG_NO_PRIV_RANGE | FILTER_FLAG_NO_RES_RANGE
            ) === FALSE) {
                throw new CurlException('Curl URL host resolves to a private or reserved address.');
            }
        }
        return $addresses;
    }


    protected function headers_validate(array $headers): void
    // Reject non-string or injectable request headers before network activity.
    {
        foreach ($headers as $header) {
            if (!is_string($header)
                || str_contains($header, "\r")
                || str_contains($header, "\n")
                || !str_contains($header, ':')) {
                throw new CurlException('Curl request header is invalid.');
            }
        }
    }
}
