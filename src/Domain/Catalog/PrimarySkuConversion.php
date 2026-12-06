<?php
declare(strict_types=1);

namespace RylvaGreen\Domain\Catalog;

use PDO;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

final class PrimarySkuConversion
{
  private readonly StockLedgerService $ledger;

  public function __construct(private readonly PDO $connection)
  {
    $this->ledger = new StockLedgerService($connection);
  }

  public function validate(?array $product, array $input, array $oldVariants): void
  {
    if ($product === null || (bool) $product['memiliki_varian'] || $oldVariants !== []
      || !$input['hasVariants'] || count($input['variants']) < 2)
    {
      throw new HttpException(409, 'PRIMARY_SKU_CONVERSION_UNAVAILABLE',
        'Pilih minimal dua kombinasi untuk mengubah produk yang masih memakai satu SKU utama.');
    }
    $destination = $input['variants'][0];
    if ($destination['id'] !== null || !$destination['active']
      || $destination['sku'] !== $product['sku'] || $destination['unit'] !== $product['satuan_jual'])
    {
      throw new HttpException(422, 'PRIMARY_SKU_DESTINATION_REQUIRED',
        'Varian pertama harus aktif serta memakai SKU dan satuan jual dari produk lama.');
    }
    if ($input['batchRequired'] || (bool) $product['wajib_pencatatan_batch']
      || $input['stockPolicy'] !== 'BUKAN_PAKET' || $product['kebijakan_stok_paket'] !== 'BUKAN_PAKET'
      || $input['type'] === 'BUKET_KUSTOM' || $product['jenis_produk'] === 'BUKET_KUSTOM')
    {
      throw new HttpException(409, 'PRIMARY_SKU_CONVERSION_UNAVAILABLE',
        'Konversi SKU utama tersedia untuk produk jual biasa tanpa pelacakan batch.');
    }
    $productId = (int) $product['id'];
    $this->requireNoRows("SELECT id FROM komponen_paket_berkebun
      WHERE produk_komponen_id = ? AND varian_komponen_id IS NULL LIMIT 1 FOR UPDATE", $productId,
      'PRIMARY_SKU_USED_BY_PACKAGE', 'Lepaskan pemakaian SKU utama sebagai komponen paket sebelum mengubahnya menjadi varian.');
    $this->requireNoRows('SELECT id FROM batch_persediaan WHERE produk_id = ? LIMIT 1 FOR UPDATE', $productId,
      'PRIMARY_SKU_CONVERSION_UNAVAILABLE', 'SKU utama memiliki riwayat batch. Konversi ini hanya mendukung stok tanpa batch.');
    $this->requireNoRows("SELECT id FROM reservasi_stok_pesanan
      WHERE produk_id = ? AND status_reservasi = 'ACTIVE' LIMIT 1 FOR UPDATE", $productId,
      'PRIMARY_SKU_RESERVED', 'Selesaikan pesanan dengan reservasi aktif, lalu simpan ulang perubahan varian.');
  }

  public function takePrimaryBalance(int $productId, int $expectedBalance, int $actorId): array
  {
    $statement = $this->connection->prepare('SELECT lokasi_stok_id, jumlah_stok_saldo, jumlah_stok_direservasi
      FROM stok_varian_produk WHERE produk_id = ? AND varian_produk_id IS NULL ORDER BY lokasi_stok_id FOR UPDATE');
    $statement->execute([$productId]);
    $balances = $statement->fetchAll(PDO::FETCH_ASSOC);
    if ((int) array_sum(array_column($balances, 'jumlah_stok_saldo')) !== $expectedBalance
      || (int) array_sum(array_column($balances, 'jumlah_stok_direservasi')) !== 0)
    {
      throw new HttpException(409, 'PRIMARY_SKU_BALANCE_MISMATCH',
        'Saldo atau reservasi di lokasi belum sesuai dengan SKU utama. Periksa buku besar stok sebelum konversi.');
    }
    foreach ($balances as $row)
    {
      $balance = (int) $row['jumlah_stok_saldo'];
      if ($balance > 0)
      {
        $this->record($productId, null, (int) $row['lokasi_stok_id'], -$balance, $actorId);
      }
    }
    return $balances;
  }

  public function assignToVariant(int $productId, int $variantId, array $balances, int $actorId): void
  {
    foreach ($balances as $row)
    {
      $balance = (int) $row['jumlah_stok_saldo'];
      if ($balance > 0)
      {
        $this->record($productId, $variantId, (int) $row['lokasi_stok_id'], $balance, $actorId);
      }
    }
    $this->connection->prepare("UPDATE item_keranjang_belanja i JOIN keranjang k ON k.id = i.keranjang_id
      SET i.varian_produk_id = ? WHERE i.produk_id = ? AND i.varian_produk_id IS NULL
      AND k.status_keranjang = 'AKTIF'")->execute([$variantId, $productId]);
  }

  private function requireNoRows(string $sql, int $productId, string $code, string $message): void
  {
    $statement = $this->connection->prepare($sql);
    $statement->execute([$productId]);
    if ($statement->fetchColumn() !== false)
    {
      throw new HttpException(409, $code, $message);
    }
  }

  private function record(int $productId, ?int $variantId, int $locationId, int $delta, int $actorId): void
  {
    $this->ledger->record([
      'productId' => $productId, 'variantId' => $variantId, 'locationId' => $locationId,
      'type' => $variantId === null ? 'TRANSFER_KELUAR' : 'TRANSFER_MASUK', 'delta' => $delta,
      'referenceType' => 'KONVERSI_VARIAN', 'referenceId' => $productId,
      'idempotencyKey' => 'konversi-varian:' . $productId . ':' . ($variantId ?? 0) . ':' . $locationId,
      'actorId' => $actorId, 'reason' => 'Saldo awal dipindahkan dari SKU utama ke ukuran yang dipilih.'
    ]);
  }
}
