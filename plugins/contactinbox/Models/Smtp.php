<?php

namespace Plugins\contactinbox\Models;

use PHPMailer\PHPMailer\PHPMailer;
use Typemill\Models\Settings;

final class Smtp
{
    private string $password = '';

    public function __construct(private array $settings, ?Settings $secrets = null)
    {
        if (!empty($settings['mailsmtpauth'])) {
            try {
                $this->password = (string) ($secrets ?? new Settings())->getSecret('mailpassword');
            } catch (\Throwable $e) {
                // Broken mail settings must not prevent administrators reading the inbox.
                error_log('Contact Inbox: could not read SMTP credentials.');
            }
        }
    }

    public function configured(): bool
    {
        $s = $this->settings;
        return class_exists(PHPMailer::class) && extension_loaded('openssl')
            && !empty($s['mailsmtp']) && in_array($s['mailsmtpsecure'] ?? '', ['ssl', 'tls'], true)
            && is_string($s['mailhost'] ?? null) && filter_var($s['mailhost'], FILTER_VALIDATE_DOMAIN, FILTER_FLAG_HOSTNAME)
            && filter_var($s['mailport'] ?? '', FILTER_VALIDATE_INT, ['options' => ['min_range' => 1, 'max_range' => 65535]])
            && is_string($s['mailfrom'] ?? null) && Submission::validAddress($s['mailfrom'])
            && (empty($s['mailsmtpauth']) || (!empty($s['mailusername']) && $this->password !== ''));
    }

    private function client(): PHPMailer
    {
        $s = $this->settings;
        $mail = new PHPMailer(true);
        $mail->isSMTP();
        $mail->Host = $s['mailhost'];
        $mail->Hostname = substr(strrchr($s['mailfrom'], '@'), 1);
        $mail->Port = (int) $s['mailport'];
        $mail->SMTPSecure = $s['mailsmtpsecure'];
        $mail->SMTPAuth = !empty($s['mailsmtpauth']);
        $mail->Username = $s['mailusername'] ?? '';
        $mail->Password = $this->password;
        $mail->Timeout = 6;
        $mail->getSMTPInstance()->Timelimit = 10;
        $mail->CharSet = PHPMailer::CHARSET_UTF8;
        $mail->Encoding = PHPMailer::ENCODING_BASE64;
        $mail->setFrom($s['mailfrom'], $s['mailfromname'] ?? '');
        return $mail;
    }

    /** Exercise TLS and configured authentication without sending a message. */
    public function probe(): bool
    {
        if (!$this->configured()) { return false; }
        try {
            $mail = $this->client();
            return $mail->smtpConnect();
        } finally {
            if (isset($mail)) { $mail->smtpClose(); }
        }
    }

    /** Return a safe diagnostic only. SMTP replies can contain addresses or message content. */
    public function send(array $row): ?string
    {
        if (!$this->configured()) { return 'configuration'; }
        $mail = $this->client();
        $mail->addAddress($row['recipient']);
        if (isset($row['email'])) { $mail->addReplyTo($row['email']); }
        $mail->MessageID = '<contact.' . $row['id'] . '@' . $mail->Hostname . '>';
        $mail->Subject = 'Contact [' . $row['target'] . '] ' . $row['id'];
        $mail->Body = $row['name'] . "\n" . ($row['email'] ?? '') . "\n";
        if (($row['subject'] ?? '') !== '') { $mail->Subject .= ' — ' . $row['subject']; }
        foreach ($row['extra'] ?? [] as $field) {
            $mail->Body .= $field['label'] . ': ' . $field['value'] . "\n";
        }
        $mail->Body .= "\n" . $row['message'];
        try {
            return $mail->send() ? null : 'smtp';
        } catch (\PHPMailer\PHPMailer\Exception $e) {
            $code = (int) ($mail->getSMTPInstance()->getError()['smtp_code'] ?? 0);
            return $code >= 400 && $code < 600 ? 'smtp ' . $code : 'smtp';
        }
    }
}
