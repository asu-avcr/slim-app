<?php

declare(strict_types=1);

namespace SlimApp\Tests\Unit\Services;

use Monolog\Handler\TestHandler;
use Monolog\Level;
use Monolog\Logger;
use PHPUnit\Framework\TestCase;
use SlimApp\Services\ConfigService;
use SlimApp\Services\LoggingService;


class LoggingServiceTest extends TestCase
// Unit tests for logging configuration and context forwarding.
{
    private function logger_get(LoggingService $service): Logger
    // Read the internal logger for handler contract assertions.
    {
        $property = new \ReflectionProperty(LoggingService::class, 'logger');
        return $property->getValue($service);
    }


    private function logger_replace(LoggingService $service, Logger $logger): void
    // Replace the internal logger with an in-memory test logger.
    {
        $property = new \ReflectionProperty(LoggingService::class, 'logger');
        $property->setValue($service, $logger);
    }


    public function test_file_handler_uses_file_level(): void
    // Verify unrelated mail settings cannot alter file log filtering.
    {
        $service = new LoggingService(new ConfigService([
            'name' => 'test',
            'handlers' => ['file'],
            'file' => [
                'level' => 'info',
                'path' => '/tmp/slim-app-logging-test.log',
            ],
            'mail' => [
                'level' => 'critical',
                'subject' => 'test',
                'to' => 'to@example.test',
                'from' => 'from@example.test',
            ],
        ], NULL));

        $handler = $this->logger_get($service)->getHandlers()[0];

        self::assertSame(Level::Info, $handler->getLevel());
    }


    public function test_level_helpers_forward_post_data_option(): void
    // Verify helper methods preserve explicit request-body logging requests.
    {
        $service = new LoggingService(new ConfigService([
            'name' => 'test',
            'handlers' => ['null'],
        ], NULL));
        $handler = new TestHandler();
        $logger = new Logger('test', [$handler]);
        $this->logger_replace($service, $logger);
        $original_length = $_SERVER['CONTENT_LENGTH'] ?? NULL;
        $_SERVER['CONTENT_LENGTH'] = 0;

        try {
            $service->info('test message', include_post_request_data: TRUE);
        } finally {
            if ($original_length === NULL) {
                unset($_SERVER['CONTENT_LENGTH']);
            } else {
                $_SERVER['CONTENT_LENGTH'] = $original_length;
            }
        }

        self::assertArrayHasKey('post_data', $handler->getRecords()[0]->context);
    }


    public function test_comma_separated_handlers_match_documented_contract(): void
    // Verify the schema and implementation accept the documented compact form.
    {
        $service = new LoggingService(new ConfigService([
            'name' => 'test',
            'handlers' => 'null',
        ], NULL));

        self::assertCount(1, $this->logger_get($service)->getHandlers());
    }
}
