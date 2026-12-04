<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use PHPMailer\PHPMailer\PHPMailer;
use RuntimeException;

final class SmtpMailTransport implements MailTransportInterface
{
  public function __construct(private readonly array $settings)
  {
    if (empty($settings['host']) || empty($settings['username']) || empty($settings['password'])
      || !filter_var($settings['fromAddress'] ?? '', FILTER_VALIDATE_EMAIL)
      || !in_array($settings['encryption'] ?? '', ['tls', 'smtps'], true)
      || (int) ($settings['port'] ?? 0) < 1 || (int) $settings['port'] > 65535
      || !preg_match('/^[a-zA-Z0-9.-]+$/D', $settings['host']))
    {
      throw new RuntimeException('Transactional email has not been configured.');
    }
  }

  public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void
  {
    $mail = $this->mailer();
    try
    {
      $mail->addAddress($recipient);
      $mail->Subject = $subject;
      if ($htmlBody !== null)
      {
        $mail->isHTML(true);
        $mail->Body = $htmlBody;
        $mail->AltBody = $body;
      }
      else
      {
        $mail->Body = $body;
      }
      $mail->MessageID = $messageId;
      $mail->send();
    }
    finally
    {
      $mail->smtpClose();
    }
  }

  public function verifyConnection(): void
  {
    $mail = $this->mailer();
    try
    {
      if (!$mail->smtpConnect())
      {
        throw new RuntimeException('SMTP connection could not be verified.');
      }
    }
    finally
    {
      $mail->smtpClose();
    }
  }

  private function mailer(): PHPMailer
  {
    $mail = new PHPMailer(true);
    $mail->isSMTP();
    $mail->SMTPDebug = 0;
    $mail->Host = $this->settings['host'];
    $mail->Port = (int) $this->settings['port'];
    $mail->SMTPAuth = true;
    $mail->Username = $this->settings['username'];
    $mail->Password = $this->settings['password'];
    $mail->SMTPSecure = $this->settings['encryption'] === 'smtps' ? PHPMailer::ENCRYPTION_SMTPS : PHPMailer::ENCRYPTION_STARTTLS;
    $mail->Timeout = 10;
    $mail->CharSet = PHPMailer::CHARSET_UTF8;
    $mail->setFrom($this->settings['fromAddress'], 'RylVa Green');
    return $mail;
  }
}
