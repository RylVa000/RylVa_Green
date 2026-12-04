<?php
declare(strict_types=1);

use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

/**
 * Pekerja untuk tools/testing/verify-stock-concurrency.cjs: setiap proses PHP terpisah memakai
 * koneksi database sendiri sehingga kunci baris InnoDB benar-benar berlomba.
 *
 * Mode: setup | sell <produk> <lokasi> <nomor> | receive <produk> <lokasi> <nomor>
 *       | replay <produk> <lokasi> | verify <json id>
 */
require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$mode = $argv[1] ?? '';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new StockLedgerService($connection);
$insert = static function (string $sql, array $values) use ($connection): int
{
  $statement = $connection->prepare($sql);
  $statement->execute($values);
  return (int) $connection->lastInsertId();
};
$scalar = static function (string $sql, array $values = []) use ($connection): mixed
{
  $statement = $connection->prepare($sql);
  $statement->execute($values);
  return $statement->fetchColumn();
};
$movement = static fn (int $productId, int $locationId, string $type, int $delta, string $key): array => [
  'productId' => $productId, 'locationId' => $locationId, 'type' => $type, 'delta' => $delta,
  'referenceType' => 'UJI_KONKURENSI', 'idempotencyKey' => $key, 'reason' => 'Pengujian konkurensi stok',
];
$attempt = static function (array $entry) use ($service): array
{
  try
  {
    $result = $service->record($entry);
    return ['outcome' => $result['replayed'] ? 'REPLAYED' : 'APPLIED'];
  }
  catch (HttpException $error)
  {
    return ['outcome' => $error->errorCode];
  }
};
if ($mode === 'setup')
{
  $sql = preg_replace('/^\s*--[^\r\n]*$/m', '', file_get_contents($fixture['root'] . '/database/migrations/0004_stock_balance_guards.sql'));
  foreach (explode(';', $sql) as $statement)
  {
    if (trim($statement) !== '')
    {
      $connection->exec($statement);
    }
  }
  $categoryId = $insert('INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain) VALUES (?, ?, ?, ?)',
    ['UJI-KONKURENSI', 'Kategori Uji Konkurensi', 'kategori-uji-konkurensi', 'TANAMAN_HIAS']);
  $location = static fn (string $code): int => $insert(
    'INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi) VALUES (?, ?)', [$code, 'Lokasi ' . $code]);
  $product = static fn (string $sku): int => $insert(
    'INSERT INTO produk (sku, nama_produk, slug_produk, kategori_utama_id, deskripsi_produk, harga_dasar_rupiah, berat_gram,
      panjang_milimeter, lebar_milimeter, tinggi_milimeter) VALUES (?, ?, ?, ?, ?, 25000, 500, 100, 100, 200)',
    [$sku, 'Produk ' . $sku, 'produk-' . strtolower($sku), $categoryId, 'Produk uji konkurensi']);
  $ids = ['l1' => $location('KON-LOK-1'), 'l2' => $location('KON-LOK-2'), 'last' => $product('KON-STOK-TERAKHIR'),
    'receive' => $product('KON-TERIMA'), 'replay' => $product('KON-ULANG'), 'mixed' => $product('KON-CAMPUR')];
  $service->record($movement($ids['last'], $ids['l1'], 'BARANG_MASUK', 5, 'konkurensi-setup-terakhir'));
  $service->record($movement($ids['mixed'], $ids['l1'], 'BARANG_MASUK', 10, 'konkurensi-setup-campur'));
  echo json_encode($ids, JSON_THROW_ON_ERROR) . PHP_EOL;
}
elseif ($mode === 'sell' || $mode === 'receive')
{
  $productId = (int) $argv[2];
  $locationId = (int) $argv[3];
  $number = (int) $argv[4];
  $entry = $mode === 'sell'
    ? $movement($productId, $locationId, 'PENJUALAN', -1, 'konkurensi-jual-' . $productId . '-' . $number)
    : $movement($productId, $locationId, 'BARANG_MASUK', 1, 'konkurensi-masuk-' . $productId . '-' . $number);
  echo json_encode($attempt($entry), JSON_THROW_ON_ERROR) . PHP_EOL;
}
elseif ($mode === 'replay')
{
  echo json_encode($attempt($movement((int) $argv[2], (int) $argv[3], 'BARANG_MASUK', 1, 'konkurensi-kunci-sama-0001')),
    JSON_THROW_ON_ERROR) . PHP_EOL;
}
elseif ($mode === 'verify')
{
  $ids = json_decode($argv[2], true, 8, JSON_THROW_ON_ERROR);
  $rows = static fn (int $productId, int $locationId): int => (int) $scalar(
    'SELECT COUNT(*) FROM stok_varian_produk WHERE produk_id = ? AND varian_produk_id IS NULL AND lokasi_stok_id = ?', [$productId, $locationId]);
  $balance = static fn (int $productId, int $locationId): int => (int) $scalar(
    'SELECT COALESCE(SUM(jumlah_stok_saldo), 0) FROM stok_varian_produk WHERE produk_id = ? AND lokasi_stok_id = ?', [$productId, $locationId]);
  $counter = static fn (int $productId): int => (int) $scalar('SELECT jumlah_stok_jual FROM produk WHERE id = ?', [$productId]);
  $ledger = static fn (int $productId): int => (int) $scalar('SELECT COUNT(*) FROM riwayat_perubahan_stok_produk WHERE produk_id = ?', [$productId]);
  echo json_encode([
    'lastBalance' => $balance($ids['last'], $ids['l1']), 'lastCounter' => $counter($ids['last']), 'lastLedger' => $ledger($ids['last']),
    'receiveRows' => $rows($ids['receive'], $ids['l2']), 'receiveBalance' => $balance($ids['receive'], $ids['l2']),
    'receiveCounter' => $counter($ids['receive']), 'receiveLedger' => $ledger($ids['receive']),
    'replayBalance' => $balance($ids['replay'], $ids['l1']), 'replayLedger' => $ledger($ids['replay']),
    'mixedBalance' => $balance($ids['mixed'], $ids['l1']), 'mixedCounter' => $counter($ids['mixed']),
    'integrity' => $service->verifyIntegrity(),
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
}
else
{
  throw new InvalidArgumentException('Unknown stock concurrency mode.');
}
