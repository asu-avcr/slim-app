<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use PHPUnit\Framework\TestCase;
use PHPUnit\Framework\Attributes\TestWith;
use PHPMailer\PHPMailer\Exception;
use SlimApp\Services\ConfigService;
use SlimApp\Services\MailService;


class MailServiceTest extends TestCase
// Unit tests for mail service failure behavior without external delivery.
{
    public function test_send_without_configuration_throws_runtime_exception(): void
    // Verify missing configuration produces a catchable service error.
    {
        $service = new MailService(NULL);

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('without configuration');

        $service->send('subject', 'body', 'recipient@example.test');
    }


    public function test_invalid_smtp_configuration_is_rejected_before_delivery(): void
    // Verify required transport settings are validated without opening a connection.
    {
        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('Invalid config');

        new MailService(new ConfigService([
            'transport' => 'smtp',
            'sender_email' => 'sender@example.test',
        ], NULL));
    }


    public function test_valid_sendmail_configuration_is_accepted(): void
    // Verify the local sendmail transport needs only sender identity.
    {
        $service = new MailService(new ConfigService([
            'transport' => 'sendmail',
            'sender_email' => 'sender@example.test',
        ], NULL));

        self::assertInstanceOf(MailService::class, $service);
    }


    #[TestWith(['invalid', null])]
    #[TestWith([null, 'invalid'])]
    public function test_invalid_copy_address_fails_before_delivery(?string $cc, ?string $bcc): void
    // Verify invalid addresses are rejected for either copy list before opening the transport.
    {
        // provide a valid primary recipient so the error identifies the invalid copy
        $service = new MailService(new ConfigService([
            'transport' => 'sendmail',
            'sender_email' => 'sender@example.test',
        ], null));

        $this->expectException(Exception::class);
        $this->expectExceptionMessage('Invalid address');
        $service->send('subject', 'body', 'to@example.test', $cc, $bcc);
    }


    public function test_missing_template_engine_is_reported_as_runtime_error(): void
    // Verify the optional template path fails predictably before delivery.
    {
        $service = new MailService(new ConfigService([
            'transport' => 'sendmail',
            'sender_email' => 'sender@example.test',
        ], NULL));

        $this->expectException(\RuntimeException::class);
        $this->expectExceptionMessage('StringTemplate');

        $service->send_template("Subject: Test\n\nBody", [], 'recipient@example.test');
    }
}
