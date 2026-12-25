<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Notifications;

use PDO;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class NotificationJobs
{
  private readonly BusinessNotifications $notifications;

  public function __construct(private readonly PDO $connection)
  {
    $this->notifications = new BusinessNotifications($connection);
  }

  public function run(): array
  {
    return ['paymentReminders' => $this->paymentReminders(), 'overdueCases' => $this->overdueCases(),
      'stockAlerts' => $this->stockAlerts(), 'storeUpdates' => (new StoreUpdateNotifications($this->connection))->run(),
      'materialAlerts' => (new MaterialStockAlerts($this->connection))->run()];
  }

  public function runPaymentReminders(): int
  {
    return $this->paymentReminders();
  }

  public function runOverdueCases(): int
  {
    return $this->overdueCases();
  }

  private function paymentReminders(): int
  {
    $missing = " NOT EXISTS (SELECT 1 FROM notifikasi n WHERE n.akun_pengguna_id = p.akun_pengguna_id
      AND n.kode_notifikasi = 'N_04' AND n.tautan_tujuan_internal = CONCAT('/pages/customer/order-detail.html?orderId=', p.id))";
    $rows = $this->notifications->rows("SELECT p.id FROM pesanan p JOIN akun_pengguna a ON a.id = p.akun_pengguna_id
      WHERE p.status_pesanan = 'MENUNGGU_PEMBAYARAN' AND a.status_akun = 'AKTIF'
      AND p.status_pembayaran = 'MENUNGGU' AND p.waktu_pengingat_bayar_terkirim IS NULL
      AND p.waktu_batas_pembayaran > UTC_TIMESTAMP()
      AND p.waktu_batas_pembayaran <= TIMESTAMPADD(MINUTE, 15, UTC_TIMESTAMP()) AND " . $missing .
      ' ORDER BY p.waktu_batas_pembayaran LIMIT 100');
    $sent = 0;
    foreach ($rows as $row)
    {
      $id = (int) $row['id'];
      $sent += (int) (new TransactionManager($this->connection))->run(function () use ($id, $missing): bool
      {
        $eligible = $this->notifications->rows("SELECT p.id FROM pesanan p WHERE p.id = ?
          AND p.status_pesanan = 'MENUNGGU_PEMBAYARAN' AND p.status_pembayaran = 'MENUNGGU'
          AND p.waktu_pengingat_bayar_terkirim IS NULL AND p.waktu_batas_pembayaran > UTC_TIMESTAMP() AND " . $missing . ' FOR UPDATE', [$id]);
        if ($eligible === [])
        {
          return false;
        }
        $this->notifications->order($id, 'payment-reminder:' . $id, 'N_04', 'Batas pembayaran mendekat',
          'Jika pembayaran belum selesai, buka Detail Pesanan sebelum batas pembayaran berakhir.');
        return true;
      });
    }
    return $sent;
  }

  private function overdueCases(): int
  {
    $rows = $this->notifications->rows("SELECT id, nomor_pesanan, kode_perlu_penanganan, batas_waktu_tindakan_awal_ph,
      batas_waktu_keputusan_ph FROM pesanan WHERE status_pesanan = 'PERLU_PENANGANAN'
      AND (batas_waktu_tindakan_awal_ph <= UTC_TIMESTAMP() OR batas_waktu_keputusan_ph <= UTC_TIMESTAMP())");
    foreach ($rows as $row)
    {
      $deadline = $row['batas_waktu_keputusan_ph'] ?? $row['batas_waktu_tindakan_awal_ph'];
      $this->notifications->staff('overdue-case:' . $row['id'] . ':' . $deadline, 'N_19', 'Kasus pesanan lewat tenggat',
        'Pesanan ' . $row['nomor_pesanan'] . ' perlu segera ditindaklanjuti.',
        BusinessNotifications::ORDER_QUEUE . '?order=' . rawurlencode($row['nomor_pesanan']), BusinessNotifications::SUPERVISORS);
    }
    return count($rows);
  }

  private function stockAlerts(): int
  {
    $stocks = $this->notifications->rows('SELECT sku_aktif, nama_produk, nama_varian, stok_tersedia_untuk_checkout
      FROM vw_stok_tersedia_checkout WHERE stok_tersedia_untuk_checkout <= ambang_stok_rendah
      ORDER BY stok_tersedia_untuk_checkout, sku_aktif');
    if ($stocks === [])
    {
      return 0;
    }
    $examples = array_map(static fn (array $row): string => $row['sku_aktif'] . ' (' . $row['stok_tersedia_untuk_checkout'] . ')',
      array_slice($stocks, 0, 5));
    $date = (new \DateTimeImmutable('now', new \DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
    $this->notifications->staff('low-stock:' . $date, 'N_19', 'Ringkasan stok rendah',
      count($stocks) . ' SKU mencapai ambang stok rendah. ' . implode(', ', $examples) . '. Periksa Produk & Varian.',
      '/pages/staff/products.html');
    return count($stocks);
  }
}
