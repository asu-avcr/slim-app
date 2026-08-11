<?php

declare(strict_types=1);

namespace SlimApp\Services;


class CurlException extends \RuntimeException
// Report a rejected or failed outbound HTTP request without exposing response content.
{
    public function __construct(
        string $message,
        public readonly bool $retryable = FALSE,
        int $code = 0,
        ?\Throwable $previous = NULL
    )
    // Retain whether an idempotent request may safely retry this transport failure.
    {
        parent::__construct($message, $code, $previous);
    }
}
