<?php
declare(strict_types=1);

namespace RylvaGreen\Infrastructure\Mail;

use RylvaGreen\Config\AppConfig;

final class SmtpConfiguration
{
  public static function settings(): array
  {
    return [
      'host' => AppConfig::get('SMTP_HOST', ''),
      'port' => (int) AppConfig::get('SMTP_PORT', '587'),
      'username' => AppConfig::get('SMTP_USER', ''),
      'password' => AppConfig::get('SMTP_PASSWORD', ''),
      'fromAddress' => AppConfig::get('EMAIL_FROM', ''),
      'encryption' => AppConfig::get('SMTP_ENCRYPTION', 'tls'),
    ];
  }

  public static function transport(): ?SmtpMailTransport
  {
    $settings = self::settings();
    if ($settings['host'] === '' || $settings['username'] === '' || $settings['password'] === ''
      || $settings['fromAddress'] === '')
    {
      return null;
    }
    try
    {
      return new SmtpMailTransport($settings);
    }
    catch (\RuntimeException)
    {
      // Invalid mail settings must not block reading a profile or logging into an existing account.
      return null;
    }
  }
}
