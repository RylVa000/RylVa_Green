<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Orders;

use PDO;
use RylvaGreen\Domain\Notifications\NotificationEvents;

final class OrderHistory
{
  public static function append(PDO $connection, int $id, string $transition, ?string $before, string $after,
    string $payment, string $actor, ?int $actorId, string $reason, ?string $case = null): void
  {
    $connection->prepare('INSERT INTO riwayat_status_pesanan
      (pesanan_id, kode_transisi, status_pesanan_asal, status_pesanan_tujuan, status_pembayaran_saat_itu,
        jenis_pelaku, pelaku_akun_id, alasan_transisi, kode_ph_terkait, dibuat_pada)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP())')
      ->execute([$id, $transition, $before, $after, $payment, $actor, $actorId, $reason, $case]);
    (new NotificationEvents($connection))->history($id, (int) $connection->lastInsertId(), $transition, $payment);
  }
}
