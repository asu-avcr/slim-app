<?php

declare(strict_types=1);

namespace SlimApp\Services;


final class CurlTlsClientConfig
// Describe the trust store and client identity for one mutually authenticated TLS request.
{
    public function __construct(
        public readonly string $ca_file,
        public readonly string $certificate_file,
        public readonly string $private_key_file,
        public readonly ?string $certificate_password = NULL,
        public readonly ?string $private_key_password = NULL
    )
    // Validate all certificate paths before an outbound connection can be opened.
    {
        foreach ([$ca_file, $certificate_file, $private_key_file] as $file) {
            if (!is_file($file) || !is_readable($file)) {
                throw new CurlException("Curl TLS file is missing or unreadable: {$file}");
            }
        }
    }
}
