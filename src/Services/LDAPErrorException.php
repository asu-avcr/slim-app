<?php

declare(strict_types=1);

namespace SlimApp\Services;


class LDAPErrorException extends \Exception
// Error raised for LDAP connectivity, query, or credential failures.
{
    public bool $soft;


    public function __construct(string $message, ?array $params=NULL, bool $soft=FALSE, int $code=0, ?\Throwable $previous=NULL)
    // Create an LDAP exception while retaining whether the failure is recoverable.
    {
        if (!empty($params)) {
            $message .= '('.json_encode($params, JSON_THROW_ON_ERROR).')';
        }

        parent::__construct($message, $code, $previous);
        $this->soft = $soft;
    }
}
