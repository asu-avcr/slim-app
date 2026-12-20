<?php

namespace SlimApp\Services;

use PHPMailer\PHPMailer\PHPMailer;
use Opis\JsonSchema\Errors\ErrorFormatter;

class MailService
// MailService provides SMTP cpmmunication and delivering of emails.
{
    const CONFIG_SCHEMA = 'schemas/mail.json';

    protected ?ConfigService $mail_conf;


    public function __construct(?ConfigService $mail_conf)
    // Retain an isolated mail configuration subsection.
    {
        $this->mail_conf = $mail_conf;

        if ($mail_conf) {
            $schema_path = realpath(__DIR__ . '/../../' . static::CONFIG_SCHEMA);
            if (!$schema_path) {
                throw new \RuntimeException('Configuration schema for '.static::class.' is missing.');
            }
            $schema_json = file_get_contents($schema_path);
            if ($schema_json === FALSE) {
                throw new \RuntimeException('Configuration schema for '.static::class.' cannot be read.');
            }
            $result = $mail_conf->validate($schema_json);
            if (!$result->isValid()) {
                throw new \RuntimeException('Invalid config for '.static::class.': '.implode(';',(new ErrorFormatter())->formatFlat($result->error())));
            }
        }
    }


    public function send($subject, $body, $to, $cc=NULL, $bcc=NULL, $replyto=NULL)
    // Send a plain-text message. Each recipient list accepts a comma-separated string, array or null.
    // Reply-To is a single address used for replies, independent of the delivery recipients.
    {
        // require mail settings before constructing the transport
        if (!$this->mail_conf) {
            throw new \RuntimeException("SlimApp\Services\MailService has been used without configuration");
        }

        // select the configured transport and prepare the message content
        $email = new PHPMailer(TRUE);
        $email->CharSet = "UTF-8";
        if ($this->mail_conf->get('transport') == 'smtp') {
            $email->isSMTP(); // send using SMTP
            $email->Host       = $this->mail_conf->get('host');
            $email->Port       = $this->mail_conf->get('port') ?? 587;
            $email->SMTPAuth   = boolval($this->mail_conf->get('smtp_auth') ?? FALSE);
            $email->Username   = $this->mail_conf->get('username');
            $email->Password   = $this->mail_conf->get('password');
            $email->SMTPSecure = $this->mail_conf->get('encryption') ?? '';
        } else {
            $email->isSendmail();
        }
        $email->setFrom($this->mail_conf->get('sender_email'), $this->mail_conf->get('sender_name') ?? '');
        $email->Subject= $subject;
        $email->Body = str_replace("\0", "", $body)."\n";    // remove null bytes

        // preserve each recipient's role so blind copies stay out of the visible address lists
        if (!empty($to)) {
            $list = is_array($to) ? $to : explode(',',$to);
            foreach ($list as $addr) {
                $email->addAddress(trim($addr));
            }
        }
        if (!empty($cc)) {
            $list = is_array($cc) ? $cc : explode(',',$cc);
            foreach ($list as $addr) {
                $email->addCC(trim($addr));
            }
        }
        if (!empty($bcc)) {
            $list = is_array($bcc) ? $bcc : explode(',',$bcc);
            foreach ($list as $addr) {
                $email->addBCC(trim($addr));
            }
        }
        if ($replyto) {
            $email->addReplyTo($replyto);
        }

        // deliver only after PHPMailer has validated all supplied addresses
        $email->send();
    }


    public function send_template(string $template, array $params, $to, $cc=NULL, $bcc=NULL, $replyto=NULL) 
    // Render and send a StringTemplate message when the optional engine is available.
    {
        if (!class_exists(\StringTemplate\SprintfEngine::class)) {
            throw new \RuntimeException('send_template requires StringTemplate\\SprintfEngine');
        }

        // separate headers and body
        list($headers, $body) = explode("\n\n", $template, 2);
        // parse header 'key: value' pairs (must be on a single line)
        $headers_parsed = array_reduce(explode(PHP_EOL,$headers), function ($result, $item) {
            list($key, $val) = explode(":", $item, 2);
            $result[strtolower(trim($key))] = trim($val);
            return $result;
        }, array());

        $tmpl_engine = new \StringTemplate\SprintfEngine;
        $this->send(
            $tmpl_engine->render($headers_parsed['subject'], $params), 
            $tmpl_engine->render($body, $params), 
            $to, $cc, $bcc, $replyto
        );
    }


    public function send_error_report(\Throwable $e, string $class, string $email) 
    // Format a and send an exception error report to given email.
    {
        $this->send(
            'Error report - ' . $e::class, 
            "Error: " . $e->getMessage() . "\n" .
            "Class: " . $class . "\n" .
            "\n" .
            "File: " . $e->getFile() . "\n" .
            "Line: " . $e->getLine() . "\n" .
            "\n" .
            $e->getTraceAsString() .
            "\n",
            $email
        );
    }

}
