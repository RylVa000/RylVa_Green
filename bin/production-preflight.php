<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\System\ProductionPreflightService;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

/**
 * Gerbang baca-saja pemeriksaan kesiapan produksi/staging RylVa Green.
 * Penggunaan:
 *   php bin/production-preflight.php [--mode=production|staging] [--env=/path/to/.env] [--web-root=/path/to/webroot] [--allow-sandbox-payment]
 * Kode keluar: 0 = lulus, 2 = ada kegagalan gerbang, 1 = kesalahan eksekusi.
 */
if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}

$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';

$mode = 'production';
$envFile = getenv('RYLVA_ENV_FILE') ?: ($root . '/config/.env');
$webRoot = null;
$allowSandboxPayment = false;

foreach (array_slice($argv, 1) as $arg)
{
  if (str_starts_with($arg, '--mode='))
  {
    $mode = substr($arg, 7);
  }
  elseif (str_starts_with($arg, '--env='))
  {
    $envFile = substr($arg, 6);
  }
  elseif (str_starts_with($arg, '--web-root='))
  {
    $webRoot = substr($arg, 11);
  }
  elseif ($arg === '--allow-sandbox-payment')
  {
    $allowSandboxPayment = true;
  }
}

try
{
  if (is_file($envFile))
  {
    AppConfig::boot($envFile);
  }
  date_default_timezone_set('UTC');

  $connection = null;
  try
  {
    $connection = DatabaseConnection::get();
  }
  catch (Throwable)
  {
    $connection = null;
  }

  $report = (new ProductionPreflightService($root, $connection, $webRoot))->evaluate($mode, [
    'allowSandboxPayment' => $allowSandboxPayment,
  ]);
  echo json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
  exit($report['passed'] ? 0 : 2);
}
catch (Throwable $error)
{
  fwrite(STDERR, 'PRODUCTION_PREFLIGHT_ERROR ' . get_class($error) . PHP_EOL);
  exit(1);
}
