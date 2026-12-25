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
  $service = new OperationalMaintenanceService(DatabaseConnection::get());
  $orders = $service->expireOrders(50);
  $reservations = $service->expireStaleReservations(200);
  echo json_encode([...$orders, ...$reservations], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable $error)
{
  fwrite(STDERR, 'EXPIRE_ORDERS_FAILED ' . get_class($error) . PHP_EOL);
  exit(1);
}
