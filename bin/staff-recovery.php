<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminEmergencyResetService;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\PwnedPasswordChecker;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$options = getopt('', ['check', 'apply', 'email:', 'reason:', 'confirm-owner', 'send-now']);
$isCheck = isset($options['check']);
$isApply = isset($options['apply']);
$email = is_string($options['email'] ?? null) ? trim($options['email']) : '';
$reason = is_string($options['reason'] ?? null) ? trim($options['reason']) : '';
$confirmOwner = isset($options['confirm-owner']);
$sendNow = isset($options['send-now']);

if (($isCheck === $isApply) || $email === '')
{
  fwrite(
    STDERR,
    "Usage:\n"
      . "  php bin/staff-recovery.php --check --email=<email-superadmin>\n"
      . "  php bin/staff-recovery.php --apply --email=<email-superadmin> --reason=\"<alasan min 10 karakter>\" --confirm-owner [--send-now]\n"
  );
  exit(1);
}

try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  date_default_timezone_set('UTC');
  if (!AppConfig::boolean('BACKEND_ENABLED'))
  {
    throw new RuntimeException('Backend is disabled.');
  }
  $secret = AppConfig::get('SESSION_SECRET', '') ?? '';
  if (strlen($secret) < 32)
  {
    throw new RuntimeException('Session signing configuration is unavailable.');
  }
  $crypto = new SecretBoxCrypto(AppConfig::get('APP_KEY', '') ?? '', AppConfig::get('APP_KEY_PREVIOUS'));
  $connection = DatabaseConnection::get();
  $outbox = new AuthMailOutbox($connection, $crypto);
  $enrollment = new StaffEnrollmentService(
    $connection,
    $crypto,
    new PasswordPolicy(new PwnedPasswordChecker()),
    $outbox,
    $secret,
    AppConfig::get('APP_BASE_URL', '') ?? ''
  );
  $service = new SuperAdminEmergencyResetService($connection, $enrollment, new AuditLogService($connection));
  $transport = SmtpConfiguration::transport();

  if ($isCheck)
  {
    $snapshot = $service->inspect($email);
    echo json_encode([
      ...$snapshot,
      'smtpConfigured' => $transport !== null,
      'databaseChanges' => 0,
      'mailSent' => false,
    ], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
  }

  if ($transport === null)
  {
    throw new HttpException(
      503,
      'SMTP_UNAVAILABLE',
      'Konfigurasi SMTP belum aktif. Perbaiki SMTP terlebih dahulu agar tautan aktivasi 24 jam dapat dikirim.'
    );
  }

  $result = $service->reset($email, $reason, $confirmOwner);
  $sent = 0;
  if ($sendNow)
  {
    $hostname = parse_url(AppConfig::get('APP_BASE_URL', '') ?? '', PHP_URL_HOST) ?: null;
    while ($sent < 4 && $outbox->deliverNext($transport, $hostname))
    {
      $sent++;
    }
  }

  echo json_encode([
    'resetCompleted' => true,
    'status' => $result['status'],
    'mfaActive' => $result['mfaActive'],
    'sessionsRevoked' => $result['sessionsRevoked'],
    'codesCancelled' => $result['codesCancelled'],
    'recoveriesClosed' => $result['recoveriesClosed'],
    'auditId' => $result['auditId'],
    'activationQueued' => true,
    'mailSentNow' => $sent,
    'passwordsCreated' => 0,
    'nextStep' => $sent > 0
      ? 'Periksa inbox email SuperAdmin terdaftar dan buka tautan aktivasi 24 jam untuk menetapkan kata sandi serta MFA baru.'
      : 'Jalankan php bin/cron/notification-retry.php, lalu buka tautan aktivasi 24 jam dari email SuperAdmin terdaftar.',
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (HttpException $error)
{
  fwrite(STDERR, 'SuperAdmin emergency recovery refused: ' . $error->errorCode . '. ' . $error->getMessage() . "\n");
  exit(1);
}
catch (Throwable)
{
  fwrite(STDERR, "SuperAdmin emergency recovery unavailable. Periksa konfigurasi .env privat dan koneksi basis data.\n");
  exit(1);
}
