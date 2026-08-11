<?php

declare(strict_types=1);

namespace SlimApp\Services;


final class CurlResponse
// Retain the bounded response body and HTTP status returned by one outbound request.
{
    public function __construct(
        public readonly int $status_code,
        public readonly string $body
    )
    // Create one immutable response value.
    {
    }


    public function successful(): bool
    // Return whether the response status belongs to the HTTP success range.
    {
        return $this->status_code >= 200 && $this->status_code < 300;
    }
}
