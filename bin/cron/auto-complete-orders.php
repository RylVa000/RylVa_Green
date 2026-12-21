<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Orders\OrderComplaints;
use RylvaGreen\Domain\Orders\OrderFulfillment;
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
  if (!AppConfig::boolean('BACKEND_ENABLED'))
  {
    throw new RuntimeException('Backend tidak aktif.');
  }
  $connection = DatabaseConnection::get();
  $complaints = new OrderComplaints($connection);
  $escalated = $complaints->escalateOverdue();
  $resolved = $complaints->settleDecisions();
  $completed = (new OrderFulfillment($connection))->completeExpired();
  $evidence = new CatalogMediaStorage(CatalogMediaStorage::complaintEvidenceDirectory($root), '');
  $pruned = $evidence->pruneComplaints($connection);
  echo json_encode(['complaintsEscalated' => $escalated, 'complaintsUpdated' => $resolved,
    'ordersCompleted' => $completed, 'uploadsRemoved' => $pruned['removed']],
    JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable)
{
  fwrite(STDERR, "Penyelesaian otomatis pesanan gagal. Periksa konfigurasi dan database.\n");
  exit(1);
}
