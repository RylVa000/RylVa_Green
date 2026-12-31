<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Stock\Services;

use PDO;
use RylvaGreen\Http\HttpException;

/**
 * Pengalokasi batch stok produk berbasis FEFO (First Expired First Out)
 * sesuai Spesifikasi v2.6 untuk produk yang wajib mencatat batch/kedaluwarsa
 * (pupuk, nutrisi, benih/bibit).
 */
final class FefoBatchAllocatorService
{
  public function __construct(private readonly PDO $connection)
  {
  }

  /**
   * Menghitung total stok batch aktif layak jual (belum kedaluwarsa & belum ditarik)
   * pada satu lokasi, dikurangi reservasi aktif yang sedang menahan stok lokasi tersebut.
   */
  public function saleableAvailable(int $productId, ?int $variantId, int $locationId): int
  {
    $held = StockReservationService::heldSql('r.');
    $stmt = $this->connection->prepare(
      "SELECT COALESCE(SUM(b.jumlah_tersisa_batch), 0)
       FROM batch_persediaan b
       WHERE b.produk_id = ? AND b.varian_produk_id <=> ? AND b.lokasi_stok_id = ?
         AND b.status_batch = 'AKTIF' AND b.jumlah_tersisa_batch > 0
         AND (b.tanggal_kedaluwarsa IS NULL OR b.tanggal_kedaluwarsa >= UTC_DATE())"
    );
    $stmt->execute([$productId, $variantId, $locationId]);
    $batchTotal = (int) $stmt->fetchColumn();

    $resStmt = $this->connection->prepare(
      "SELECT COALESCE(SUM(r.kuantitas_direservasi), 0)
       FROM reservasi_stok_pesanan r
       WHERE r.produk_id = ? AND r.varian_produk_id <=> ? AND r.lokasi_stok_id = ? AND {$held}"
    );
    $resStmt->execute([$productId, $variantId, $locationId]);
    $reserved = (int) $resStmt->fetchColumn();

    return max(0, $batchTotal - $reserved);
  }

  /**
   * Mengalokasikan kuantitas dari batch aktif layak jual dengan urutan FEFO
   * (tanggal kedaluwarsa terdekat terlebih dahulu, tanpa tanggal di akhir, lalu ID terkecil).
   * Memerlukan transaksi aktif; mengunci baris batch dengan FOR UPDATE.
   *
   * @return list<array{batchId:int, quantity:int}>
   */
  public function allocate(int $productId, ?int $variantId, int $locationId, int $quantity): array
  {
    if ($quantity < 1)
    {
      return [];
    }

    $stmt = $this->connection->prepare(
      "SELECT id, jumlah_tersisa_batch
       FROM batch_persediaan
       WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ?
         AND status_batch = 'AKTIF' AND jumlah_tersisa_batch > 0
         AND (tanggal_kedaluwarsa IS NULL OR tanggal_kedaluwarsa >= UTC_DATE())
       ORDER BY (tanggal_kedaluwarsa IS NULL) ASC, tanggal_kedaluwarsa ASC, id ASC
       FOR UPDATE"
    );
    $stmt->execute([$productId, $variantId, $locationId]);
    $batches = $stmt->fetchAll(PDO::FETCH_ASSOC);

    $remaining = $quantity;
    $allocations = [];
    foreach ($batches as $batch)
    {
      if ($remaining <= 0)
      {
        break;
      }
      $available = (int) $batch['jumlah_tersisa_batch'];
      if ($available <= 0)
      {
        continue;
      }
      $take = min($available, $remaining);
      $allocations[] = [
        'batchId' => (int) $batch['id'],
        'quantity' => $take,
      ];
      $remaining -= $take;
    }

    if ($remaining > 0)
    {
      throw new HttpException(409, 'INSUFFICIENT_BATCH_STOCK', 'Sisa batch layak jual tidak mencukupi.');
    }

    return $allocations;
  }
}
