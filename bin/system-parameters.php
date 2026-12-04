<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Settings\SystemParameterService;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli')
{
  http_response_code(404);
  exit;
}
$root = dirname(__DIR__);
require $root . '/vendor/autoload.php';
$mode = $argv[1] ?? '--check';
if (!in_array($mode, ['--check', '--initialize'], true) || count($argv) > 2)
{
  fwrite(STDERR, 'Use --check or --initialize.' . PHP_EOL);
  exit(1);
}
try
{
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: $root . '/config/.env');
  $settings = require $root . '/config/security.php';
  $service = new SystemParameterService(DatabaseConnection::get(), $settings);
  $snapshot = $service->list()['parameters'];
  if ($mode === '--check')
  {
    echo json_encode(['configurationValid' => true, 'parameters' => count($snapshot),
      'persisted' => count(array_filter($snapshot, static fn (array $item): bool => $item['persisted'])),
      'operationalEditable' => count(array_filter($snapshot, static fn (array $item): bool => !$item['readonly'])),
      'databaseChanges' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
    exit;
  }
  if (!in_array(AppConfig::get('APP_ENV'), ['development', 'testing', 'staging'], true))
  {
    throw new RuntimeException('Initialization requires a reviewed production cutover.');
  }
  echo json_encode($service->initialize(), JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  fwrite(STDERR, 'PARAMETER_SETUP_FAILED: Periksa database, definisi parameter dan audit sebelum melanjutkan.' . PHP_EOL);
  exit(1);
}
