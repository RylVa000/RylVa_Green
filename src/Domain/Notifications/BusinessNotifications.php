<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Notifications;

use PDO;
use RylvaGreen\Infrastructure\Database\TransactionManager;

final class BusinessNotifications
{
  public const STAFF = ['ADMIN', 'SUPERADMIN'];
  public const SUPERVISORS = ['SUPERADMIN'];
  public const ORDER_QUEUE = '/pages/staff/orders-queue.html';
  public const PAYMENT_QUEUE = '/pages/superadmin/payment-reconciliation.html';

  public function __construct(private readonly PDO $connection)
  {
  }

  public function rows(string $sql, array $values = []): array
  {
    $query = $this->connection->prepare($sql);
    $query->execute($values);
    return $query->fetchAll(PDO::FETCH_ASSOC);
  }

  public function staff(string $key, string $code, string $title, string $message, string $target,
    array $roles = self::STAFF, bool $email = true): void
  {
    $recipients = $this->rows("SELECT id, email FROM akun_pengguna WHERE status_akun = 'AKTIF'
      AND peran IN (" . implode(',', array_fill(0, count($roles), '?')) . ') ORDER BY id', $roles);
    foreach ($recipients as $recipient)
    {
      $this->publish($recipient, $key, $code, $title, $message, $target, $email);
    }
  }

  public function order(int $id, string $key, string $code, string $title, string $message,
    array $roles = [], ?string $staffTitle = null, ?string $staffMessage = null, ?string $staffCode = null): void
  {
    $order = $this->rows("SELECT o.nomor_pesanan, o.total_tagihan_rupiah, o.waktu_batas_pembayaran,
      o.waktu_batas_jendela_komplain, a.id, a.email, a.status_akun FROM pesanan o
      JOIN akun_pengguna a ON a.id = o.akun_pengguna_id WHERE o.id = ?", [$id])[0] ?? null;
    if ($order === null)
    {
      return;
    }
    $reference = $order['nomor_pesanan'];
    $customerMessage = $message;
    if (in_array($code, ['N_03', 'N_06'], true))
    {
      $customerMessage .= ' Total pesanan Rp ' . number_format((int) $order['total_tagihan_rupiah'], 0, ',', '.') . '.';
    }
    if (in_array($code, ['N_03', 'N_04', 'N_11'], true))
    {
      $deadline = $code === 'N_11' ? $order['waktu_batas_jendela_komplain'] : $order['waktu_batas_pembayaran'];
      if ($deadline !== null)
      {
        $local = (new \DateTimeImmutable($deadline, new \DateTimeZone('UTC')))->setTimezone(new \DateTimeZone('Asia/Jakarta'));
        $customerMessage .= ' Batas waktu ' . $local->format('d/m/Y H:i') . ' WIB.';
      }
    }
    if ($title === 'Pesanan dikirim')
    {
      $shipment = $this->rows('SELECT nomor_resi_atau_referensi FROM pengiriman WHERE pesanan_id = ?
        ORDER BY nomor_urut_pengiriman DESC LIMIT 1', [$id])[0] ?? [];
      $waybill = $shipment['nomor_resi_atau_referensi'] ?? '';
      if (preg_match('/^[A-Za-z0-9.-]{1,80}$/D', $waybill) === 1)
      {
        $customerMessage .= ' Resi ' . $waybill . '.';
      }
    }
    if ($order['status_akun'] === 'AKTIF')
    {
      $this->publish($order, $key, $code, $title, "Pesanan $reference. $customerMessage",
        '/pages/customer/order-detail.html?orderId=' . $id);
    }
    if ($roles !== [])
    {
      $this->staff($key, $staffCode ?? $code, $staffTitle ?? $title, "Pesanan $reference. " . ($staffMessage ?? $message),
        self::ORDER_QUEUE . '?order=' . rawurlencode($reference), $roles);
    }
  }

  public function publish(array $recipient, string $event, string $code, string $title, string $message,
    string $target, bool $email = true): void
  {
    $key = 'business:' . hash('sha256', $event . ':' . $recipient['id']);
    $operation = function () use ($recipient, $key, $code, $title, $message, $target, $email): void
    {
      // The outbox unique key serializes repeated event delivery and dashboard insertion.
      $insert = $this->connection->prepare("INSERT INTO antrean_keluar
        (kode_templat_notifikasi, kanal_pengiriman, akun_penerima_id, alamat_tujuan, subjek_pesan,
          muatan_data_json, kunci_idempotensi_kirim, status_pengiriman_pesan)
        VALUES (?, ?, ?, ?, ?, JSON_OBJECT('purpose', 'business'), ?, ?)
        ON DUPLICATE KEY UPDATE id = LAST_INSERT_ID(id)");
      $insert->execute([$code, $email ? 'EMAIL' : 'DASBOR_INTERNAL', $recipient['id'], $recipient['email'],
        $title, $key, $email ? 'MENUNGGU_KIRIM' : 'TERKIRIM']);
      $outboxId = (int) $this->connection->lastInsertId();
      if (!$this->rows('SELECT id FROM notifikasi WHERE antrean_keluar_id = ? FOR UPDATE', [$outboxId]))
      {
        $this->connection->prepare("INSERT INTO notifikasi
          (akun_pengguna_id, antrean_keluar_id, kode_notifikasi, kanal_notifikasi, judul_notifikasi,
            isi_ringkasan, tautan_tujuan_internal, status_kirim)
          VALUES (?, ?, ?, ?, ?, ?, ?, ?)")->execute([$recipient['id'], $outboxId, $code,
          $email ? 'EMAIL' : 'DASBOR_INTERNAL', $title, mb_substr($message, 0, 500), $target,
          $email ? 'DIANTREKAN' : 'TERKIRIM']);
      }
    };
    if ($this->connection->inTransaction())
    {
      $operation();
      return;
    }
    (new TransactionManager($this->connection))->run($operation);
  }
}
