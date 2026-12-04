<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

// Delivers account emails and encrypted N-19 catalog price alerts; not all N-01–N-20 triggers.
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  date_default_timezone_set('UTC');
  if (!AppConfig::boolean('BACKEND_ENABLED'))
  {
    throw new RuntimeException('Account backend is disabled.');
  }
  $transport = SmtpConfiguration::transport();
  if ($transport === null)
  {
    throw new RuntimeException('Account SMTP is not configured.');
  }
  $hostname = parse_url(AppConfig::get('APP_BASE_URL', ''), PHP_URL_HOST);
  $outbox = new AuthMailOutbox(DatabaseConnection::get(),
    new SecretBoxCrypto(AppConfig::get('APP_KEY', ''), AppConfig::get('APP_KEY_PREVIOUS')));
  $processed = 0;
  $deadline = microtime(true) + 45;
  while ($processed < 20 && microtime(true) < $deadline && $outbox->deliverNext($transport, $hostname))
  {
    $processed++;
  }
  echo json_encode(['processed' => $processed, 'scope' => 'account-email'], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  // SMTP/provider exceptions can contain connection details. Keep cron output non-sensitive.
  fwrite(STDERR, "Account email worker unavailable. Check private configuration and service health.\n");
  exit(1);
}
