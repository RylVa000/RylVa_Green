<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Accounts\Services\InitialStaffOwners;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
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
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check-owners', '--check', '--apply', '--resend-pending'], true) || count($argv) > 2)
{
  fwrite(STDERR, "Usage: php bin/staff-bootstrap.php [--check-owners|--check|--apply|--resend-pending]\n");
  exit(1);
}
try
{
  $path = $root . '/config/staff-bootstrap.local.json';
  if (!is_file($path))
  {
    throw new RuntimeException('Private owner configuration is unavailable.');
  }
  $source = preg_replace('/^\xEF\xBB\xBF/', '', file_get_contents($path));
  $input = json_decode($source, true, 8, JSON_THROW_ON_ERROR);
  $owners = InitialStaffOwners::validate($input['owners'] ?? []);
  if ($mode === '--check-owners')
  {
    echo json_encode(['configurationValid' => true, 'ownerCount' => count($owners),
      'distinctEmails' => true, 'databaseChanges' => 0, 'networkRequestsMade' => 0, 'mailSent' => false],
      JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
  }
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  date_default_timezone_set('UTC');
  if (!AppConfig::boolean('BACKEND_ENABLED') || SmtpConfiguration::transport() === null)
  {
    throw new RuntimeException('Account backend and SMTP must be configured before bootstrap.');
  }
  $secret = AppConfig::get('SESSION_SECRET', '') ?? '';
  if (strlen($secret) < 32)
  {
    throw new RuntimeException('Session signing configuration is unavailable.');
  }
  $crypto = new SecretBoxCrypto(AppConfig::get('APP_KEY', '') ?? '', AppConfig::get('APP_KEY_PREVIOUS'));
  $connection = DatabaseConnection::get();
  if ($mode === '--check')
  {
    $existing = (int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN'")->fetchColumn();
    $read = $connection->prepare('SELECT COUNT(*) FROM akun_pengguna WHERE email IN (?, ?)');
    $read->execute(array_column($owners, 'email'));
    echo json_encode(['configurationValid' => true, 'ownerCount' => 2, 'existingSuperAdmins' => $existing,
      'initialBootstrapAvailable' => $existing === 0 && (int) $read->fetchColumn() === 0,
      'databaseChanges' => 0, 'mailSent' => false], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
  }
  $service = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(new PwnedPasswordChecker()),
    new AuthMailOutbox($connection, $crypto), $secret, AppConfig::get('APP_BASE_URL', '') ?? '');
  $result = $service->bootstrap($owners, $mode === '--resend-pending');
  echo json_encode(['queuedInvitations' => $result['queued'], 'resendPending' => $result['resendPending'],
    'passwordsCreated' => 0, 'activeAccountsCreated' => 0, 'mailSent' => false,
    'nextStep' => 'Run the account email worker, then complete activation and MFA for both owners.'],
    JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (HttpException $error)
{
  fwrite(STDERR, 'Staff bootstrap refused: ' . $error->errorCode . ". No credentials were printed.\n");
  exit(1);
}
catch (Throwable)
{
  fwrite(STDERR, "Staff bootstrap unavailable. Check private owner/environment configuration and database health. No credentials were printed.\n");
  exit(1);
}
