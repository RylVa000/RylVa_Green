<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use PDO;

final class StockReservationService
{
  public const SANDBOX_PREFIX = 'midtrans-sandbox:';

  public function __construct(private readonly PDO $connection)
  {
  }

  public static function heldSql(string $alias = '', string $now = 'UTC_TIMESTAMP()'): string
  {
    // A sandbox attempt whose outcome is unknown keeps its hold until the gateway confirms it is closed.
    return "{$alias}status_reservasi = 'ACTIVE' AND ({$alias}waktu_kedaluwarsa > $now
      OR {$alias}kunci_idempotensi LIKE '" . self::SANDBOX_PREFIX . "%')";
  }

  public function reserve(int $orderId, int $itemId, array $item, int $locationId, string $method, string $expires): void
  {
    $this->connection->prepare('INSERT INTO reservasi_stok_pesanan
      (pesanan_id, item_pesanan_id, produk_id, varian_produk_id, lokasi_stok_id, metode_pembayaran,
        kuantitas_direservasi, kunci_idempotensi, waktu_kedaluwarsa)
      VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?)')
      ->execute([$orderId, $itemId, $item['productId'], $item['variantId'], $locationId, $method,
        $item['quantity'], self::SANDBOX_PREFIX . $orderId . ':' . $itemId, $expires]);
  }

  public function release(int $orderId, bool $expired, string $reason): void
  {
    $this->connection->prepare("UPDATE reservasi_stok_pesanan SET status_reservasi = ?,
      waktu_dilepas = UTC_TIMESTAMP(), alasan_pelepasan = ? WHERE pesanan_id = ? AND status_reservasi = 'ACTIVE'")
      ->execute([$expired ? 'EXPIRED' : 'RELEASED', $reason, $orderId]);
  }
}
