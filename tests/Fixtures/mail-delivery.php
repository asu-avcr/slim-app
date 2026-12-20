<?php

declare(strict_types=1);

use PHPMailer\PHPMailer\Exception;
use SlimApp\Services\ConfigService;
use SlimApp\Services\MailService;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

// accept only the two local transports used by the delivery test
$transport = $argv[1];
$settings = ['sender_email' => 'sender@example.test', 'transport' => $transport];
if ($transport === 'smtp') {
    $settings += [
        'host' => '127.0.0.1',
        'port' => 11025,
        'smtp_auth' => false,
        'username' => '',
        'password' => '',
    ];
} elseif ($transport !== 'sendmail' || ini_get('sendmail_path') !== __DIR__ . '/sendmail') {
    throw new RuntimeException('The local sendmail test adapter is required.');
}

// distinguish a delivery exception from configuration and process failures
$service = new MailService(new ConfigService($settings, null));
try {
    $service->send(
        'Delivery test',
        'Message body',
        $argv[2],
        'cc@example.test, cc2@example.test',
        ['blind@example.test', ' blind2@example.test '],
        'reply@example.test'
    );
} catch (Exception $error) {
    fwrite(STDERR, $error->getMessage() . PHP_EOL);
    exit(3);
}
