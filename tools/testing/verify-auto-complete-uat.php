<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;

if (PHP_SAPI !== 'cli' || $argc !== 4)
{
  exit(2);
}

[$script, $root, $withComplaint, $withoutComplaint] = $argv;
$withComplaint = trim($withComplaint);
$withoutComplaint = trim($withoutComplaint);
if (!preg_match('/^RV-[A-Z0-9-]{1,17}$/D', $withComplaint)
  || !preg_match('/^RV-[A-Z0-9-]{1,17}$/D', $withoutComplaint) || $withComplaint === $withoutComplaint)
{
  fwrite(STDERR, "Masukkan dua nomor pesanan UAT yang berbeda.\n");
  exit(2);
}

$rollback = new RuntimeException('ROLLBACK_UAT');
$errorMessage = 'Uji gagal. Periksa rilis, konfigurasi, dan database UAT.';
try
{
  require $root . '/vendor/autoload.php';
  AppConfig::boot($root . '/config/.env');
  if (AppConfig::get('APP_ENV') !== 'staging'
    || rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id'
    || !AppConfig::boolean('BACKEND_ENABLED'))
  {
    $errorMessage = 'Skrip ini hanya berjalan pada aplikasi staging https://uat.rylvagreen.biz.id.';
    throw new RuntimeException();
  }
  $database = DatabaseConnection::get();
  $tables = $database->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND ENGINE = 'InnoDB'
      AND TABLE_NAME IN ('pesanan', 'komplain', 'produk', 'riwayat_status_pesanan', 'log_audit')")->fetchColumn();
  if ((int) $tables !== 5)
  {
    $errorMessage = 'Tabel yang diperlukan harus memakai InnoDB agar perubahan bisa dibatalkan.';
    throw new RuntimeException();
  }

  try
  {
    (new AuditLogService($database))->run(function (PDO $db, callable $audit) use
      ($withComplaint, $withoutComplaint, $rollback, &$errorMessage): void
    {
      $orders = $db->prepare('SELECT id, nomor_pesanan, status_pesanan FROM pesanan
        WHERE nomor_pesanan IN (?, ?) ORDER BY id FOR UPDATE');
      $orders->execute([$withComplaint, $withoutComplaint]);
      $byReference = array_column($orders->fetchAll(PDO::FETCH_ASSOC), null, 'nomor_pesanan');
      $first = $byReference[$withComplaint] ?? null;
      $second = $byReference[$withoutComplaint] ?? null;
      $controlStatus = $second['status_pesanan'] ?? null;
      if (($first['status_pesanan'] ?? null) !== 'TERKIRIM'
        || !in_array($controlStatus, ['DIKIRIM', 'TERKIRIM'], true))
      {
        $errorMessage = 'Pesanan pertama harus Terkirim dan pesanan pembanding harus Dikirim atau Terkirim.';
        throw new RuntimeException();
      }

      $complaints = $db->prepare('SELECT status_komplain FROM komplain WHERE pesanan_id = ?');
      $complaints->execute([$first['id']]);
      $open = array_intersect($complaints->fetchAll(PDO::FETCH_COLUMN), ['DIAJUKAN', 'DALAM_TINJAUAN', 'DIESKALASI']);
      $complaints->execute([$second['id']]);
      if ($open === [] || $complaints->fetchColumn() !== false)
      {
        $errorMessage = 'Pesanan pertama harus memiliki komplain yang menunggu keputusan dan pesanan kedua belum pernah memiliki komplain.';
        throw new RuntimeException();
      }

      $db->prepare('UPDATE pesanan SET waktu_batas_jendela_komplain = UTC_TIMESTAMP() - INTERVAL 1 MINUTE
        WHERE id IN (?, ?)')->execute([$first['id'], $second['id']]);
      if ($controlStatus === 'DIKIRIM')
      {
        $db->prepare("UPDATE pesanan SET status_pesanan = 'TERKIRIM', waktu_terkirim = UTC_TIMESTAMP()
          WHERE id = ?")->execute([$second['id']]);
      }
      $fulfillment = new OrderFulfillment($db);
      $firstCompleted = $fulfillment->completeExpiredOrder((int) $first['id'], $audit);
      $secondCompleted = $fulfillment->completeExpiredOrder((int) $second['id'], $audit);
      $orders->execute([$withComplaint, $withoutComplaint]);
      $after = array_column($orders->fetchAll(PDO::FETCH_ASSOC), 'status_pesanan', 'nomor_pesanan');
      if ($firstCompleted || !$secondCompleted || ($after[$withComplaint] ?? null) !== 'TERKIRIM'
        || ($after[$withoutComplaint] ?? null) !== 'SELESAI')
      {
        $errorMessage = 'Hasil tidak sesuai. Pesanan berkomplain harus tertahan dan pembanding harus selesai.';
        throw new RuntimeException();
      }
      throw $rollback;
    });
  }
  catch (Throwable $exception)
  {
    if ($exception !== $rollback || $database->inTransaction())
    {
      throw $exception;
    }
  }
  printf("%s=TERKIRIM (komplain terbuka)\n%s=SELESAI (pembanding, selama simulasi)\n",
    $withComplaint, $withoutComplaint);
  echo "UJI_CRON=OK\nROLLBACK=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, $errorMessage . PHP_EOL);
  exit(1);
}
