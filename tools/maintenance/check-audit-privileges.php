<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Infrastructure\Database\AuditPrivilegeInspector;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
try
{
  $options = getopt('', ['mode:']);
  AppConfig::boot(getenv('RYLVA_ENV_FILE') ?: dirname(__DIR__, 2) . '/config/.env');
  $result = AuditPrivilegeInspector::inspect(DatabaseConnection::get(), $options['mode'] ?? 'runtime');
  echo json_encode($result, JSON_THROW_ON_ERROR) . PHP_EOL;
  exit($result['safe'] ? 0 : 2);
}
catch (Throwable)
{
  fwrite(STDERR, "Audit privilege inspection unavailable. Check the private environment and database connection.\n");
  exit(1);
}
