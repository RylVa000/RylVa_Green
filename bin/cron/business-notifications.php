<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Notifications\NotificationJobs;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Mail\BusinessMailWorker;
use RylvaGreen\Infrastructure\Mail\SmtpConfiguration;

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
    throw new RuntimeException('Backend unavailable.');
  }
  $connection = DatabaseConnection::get();
  $transport = SmtpConfiguration::transport();
  if (in_array('--check', $argv, true))
  {
    $connection->query('SELECT id FROM notifikasi LIMIT 1');
    $connection->query('SELECT id FROM antrean_keluar LIMIT 1');
    $connection->query('SELECT sku_aktif FROM vw_stok_tersedia_checkout LIMIT 1');
    echo 'NOTIFIKASI_DATABASE=OK' . PHP_EOL;
    echo $transport === null ? 'NOTIFIKASI_SMTP=BELUM_SIAP' . PHP_EOL : 'NOTIFIKASI_SMTP=TERKONFIGURASI' . PHP_EOL;
    exit($transport === null ? 1 : 0);
  }
  $jobs = (new NotificationJobs($connection))->run();
  if ($transport === null)
  {
    throw new RuntimeException('SMTP unavailable.');
  }
  $worker = new BusinessMailWorker($connection, $transport, AppConfig::get('APP_BASE_URL', ''));
  $processed = 0;
  $deadline = microtime(true) + 40;
  while ($processed < 20 && microtime(true) < $deadline && $worker->deliverNext())
  {
    $processed++;
    // Jeda ringan antar pengiriman untuk menghindari batas burst koneksi SMTP shared hosting.
    if ($processed < 20 && microtime(true) < $deadline)
    {
      usleep(400000);
    }
  }
  echo json_encode([...$jobs, 'emailsProcessed' => $processed], JSON_THROW_ON_ERROR) . PHP_EOL;
}
catch (Throwable $error)
{
  // Mail exceptions can contain private SMTP settings. Log only the failure type.
  fwrite(STDERR, 'BUSINESS_NOTIFICATION_WORKER_UNAVAILABLE ' . get_class($error) . PHP_EOL);
  exit(1);
}
