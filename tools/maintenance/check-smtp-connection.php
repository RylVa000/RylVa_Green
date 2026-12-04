<?php
declare(strict_types=1);

// Connects with TLS and authenticates only. No message, recipient or SMTP DATA command is sent.
use RylvaGreen\Infrastructure\Mail\SmtpMailTransport;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
ini_set('display_errors', '0');
ini_set('log_errors', '0');
$report = ['checkedAt' => gmdate(DATE_ATOM), 'environment' => 'development-client',
  'configured' => false, 'tlsAuthenticated' => false, 'messagesSent' => 0, 'hostingConnectionTested' => false];
try
{
  $configuration = json_decode(file_get_contents($root . '/config/backend.local.json'), true, 32, JSON_THROW_ON_ERROR);
  $transport = new SmtpMailTransport($configuration['smtp'] ?? []);
  $report['configured'] = true;
  $transport->verifyConnection();
  $report['tlsAuthenticated'] = true;
}
catch (Throwable)
{
  $report['errorCode'] = $report['configured'] ? 'SMTP_CONNECTION_CHECK_FAILED' : 'SMTP_CONFIGURATION_INVALID';
}
$directory = $root . '/storage/reports/staging';
if (!is_dir($directory))
{
  mkdir($directory, 0700, true);
}
file_put_contents($directory . '/smtp-connection.json', json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR) . PHP_EOL;
exit($report['tlsAuthenticated'] ? 0 : 1);
