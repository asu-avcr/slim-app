<?php

namespace SlimApp\Services;


use Monolog\Logger;
use Monolog\Handler\NullHandler;
use Monolog\Handler\StreamHandler;
use Monolog\Handler\NativeMailerHandler;



class LoggingService extends AbstractService
// Logging service based on Monolog library.
// It can do whatever Monolog can.
{
    const CONFIG_SCHEMA = 'schemas/logging.json';

    protected Logger $logger;


    protected function initialize() 
    // Build the configured Monolog handlers.
    {
        // create logger
        $this->logger = new Logger($this->config->get('name') ?? 'SLIMAPP');

        // read handlers from the config
        // - either an array or comma-separated string may be given
        $handlers = (is_array($this->config->get('handlers') ?? []))
            ? $this->config->get('handlers') ?? []
            : array_map('trim', explode(',', $this->config->get('handlers')));

        // create each handler and set its params based on the config
        foreach($handlers as $handler) {
            $h = NULL;
            switch ($handler) {
                case 'null': 
                    $h = new NullHandler(); 
                    break;
                case 'file': 
                    if (!$this->config->get('file')) throw new \RuntimeException('Configuration is required for '.static::class.' (file handler)');
                    $h = new StreamHandler(
                        $this->config->get('file.path'),
                        level:$this->config->get('file.level') ?? 'error'
                    ); 
                    break;
                case 'mail': 
                    if (!$this->config->get('mail')) throw new \RuntimeException('Configuration is required for '.static::class.' (mail handler)');
                    $h = new NativeMailerHandler(
                        to:$this->config->get('mail.to'), subject:$this->config->get('mail.subject'),
                        from:$this->config->get('mail.from'),
                        level:$this->config->get('mail.level') ?? 'error'
                    );
                    break;
                default:
                    throw new \RuntimeException("Unsupported log handler: $handler");
            }
            // assign the handler to the logger
            $this->logger->pushHandler($h);
        }
    }


    public function log($level, string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write one log record with bounded request and exception context.
    {
        if (isset($e)) {
            $context['exception_class'] = $e::class;
            $context['exception_message'] = $e->getMessage();
            $context['exception_code'] = $e->getCode();
            $context['exception_file'] = $e->getFile();
            $context['exception_line'] = $e->getLine();
            $context['exception_trace'] = $e->getTrace();
        }
        $context['client_ip_address'] = $_SERVER['REMOTE_ADDR'] ?? '';
        $context['client_referer_url'] = $_SERVER['HTTP_REFERER'] ?? '';
        $context['client_request_uri'] = $_SERVER['REQUEST_URI'] ?? '';

        if ($include_post_request_data) {
            // cap reads even when Content-Length is absent or untrusted
            $post_data = file_get_contents('php://input', FALSE, NULL, 0, 1001);
            $context['post_data'] = is_string($post_data) && strlen($post_data) <= 1000
                ? $post_data
                : '(data too big)';
        }
        
        $this->logger->log($level, $message, $context);
    }


    public function debug(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write a debug record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Debug, $message, $context, $e, $include_post_request_data);
    }


    public function info(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write an informational record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Info, $message, $context, $e, $include_post_request_data);
    }


    public function notice(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write a notice record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Notice, $message, $context, $e, $include_post_request_data);
    }


    public function warning(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write a warning record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Warning, $message, $context, $e, $include_post_request_data);
    }


    public function error(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write an error record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Error, $message, $context, $e, $include_post_request_data);
    }


    public function critical(string|\Stringable $message, array $context = [], ?\Throwable $e = NULL, bool $include_post_request_data=FALSE): void
    // Write a critical record with optional exception and request context.
    {
        $this->log(\Monolog\Level::Critical, $message, $context, $e, $include_post_request_data);
    }


}
