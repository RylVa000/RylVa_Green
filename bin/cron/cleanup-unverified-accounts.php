<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\System\OperationalMaintenanceService;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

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
    throw new RuntimeException('Backend tidak aktif.');
  }
  $result = (new OperationalMaintenanceService(DatabaseConnection::get()))->cleanupUnverifiedAccounts();
  echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable $error)
{
  fwrite(STDERR, 'CLEANUP_UNVERIFIED_ACCOUNTS_FAILED ' . get_class($error) . PHP_EOL);
  exit(1);
}
