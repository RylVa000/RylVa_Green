<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Notifications;

use PDO;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository;

final class MaterialStockAlerts
{
  public function __construct(private readonly PDO $connection)
  {
  }

  public function run(): int
  {
    $repository = new MaterialInventoryRepository($this->connection);
    $notifications = new BusinessNotifications($this->connection);
    $date = MaterialInventoryRepository::today();
    $count = 0;
    foreach ($repository->availability() as $row)
    {
      $low = MaterialInventoryRepository::minor($row['available']) <= MaterialInventoryRepository::minor($row['minimum']);
      $expired = MaterialInventoryRepository::minor($row['expired']) > 0;
      if (!$low && !$expired)
      {
        continue;
      }
      $unit = array_search($row['unit'], MaterialInventoryRepository::UNITS, true) ?: strtolower($row['unit']);
      $target = '/pages/staff/production-materials.html?material=' . $row['id'] . '&tab=batches';
      if ($low)
      {
        $count += $this->publish($notifications, 'material-low:' . $row['id'] . ':' . $date, 'Stok bahan produksi menipis',
          $row['name'] . ' (' . $row['code'] . '). Tersedia ' . $row['available'] . ' ' . $unit . ', ambang ' . $row['minimum'] . '.',
          $target);
      }
      if ($expired)
      {
        $count += $this->publish($notifications, 'material-expired:' . $row['id'] . ':' . $date, 'Batch bahan melewati batas pakai',
          $row['name'] . '. Ada ' . $row['expired'] . ' ' . $unit . ' melewati batas pakai. Periksa batch sebelum produksi.',
          $target);
      }
    }
    return $count;
  }

  private function publish(BusinessNotifications $notifications, string $key, string $title, string $message, string $target): int
  {
    $recipients = $notifications->rows("SELECT a.id, a.email FROM akun_pengguna a WHERE a.status_akun = 'AKTIF' AND a.peran IN ('ADMIN', 'SUPERADMIN')
      AND NOT EXISTS (SELECT 1 FROM antrean_keluar q WHERE q.kunci_idempotensi_kirim = CONCAT('business:', SHA2(CONCAT(?, ':', a.id), 256)))", [$key]);
    foreach ($recipients as $recipient)
    {
      $notifications->publish($recipient, $key, 'N_19', $title, $message, $target, false);
    }
    return count($recipients);
  }
}
