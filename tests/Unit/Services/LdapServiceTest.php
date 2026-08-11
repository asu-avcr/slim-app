<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use SlimApp\Services\LDAPErrorException;


class LdapServiceTest extends TestCase
// Unit tests for LDAP error metadata that do not require a server.
{
    public function test_error_preserves_soft_flag_and_previous_exception(): void
    // Verify PHP 8.2-compatible declared state and Throwable chaining.
    {
        $previous = new \RuntimeException('previous');
        $error = new LDAPErrorException('ldap_error', soft: TRUE, previous: $previous);

        self::assertTrue($error->soft);
        self::assertSame($previous, $error->getPrevious());
    }
}
