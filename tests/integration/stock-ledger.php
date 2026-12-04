<?php
declare(strict_types=1);

use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new StockLedgerService($connection);
$guardSql = preg_replace('/^\s*--[^\r\n]*$/m', '', file_get_contents($fixture['root'] . '/database/migrations/0004_stock_balance_guards.sql'));
foreach (explode(';', $guardSql) as $statement)
{
  if (trim($statement) !== '')
  {
    $connection->exec($statement);
  }
}
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, $message . ' (got ' . $error->errorCode . ')');
    return;
  }
  throw new RuntimeException($message);
};
$invalid = static function (callable $operation, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (InvalidArgumentException)
  {
    $check(true, $message);
    return;
  }
  throw new RuntimeException($message);
};
$insert = static function (string $sql, array $values) use ($connection): int
{
  $statement = $connection->prepare($sql);
  $statement->execute($values);
  return (int) $connection->lastInsertId();
};
$categoryId = $insert('INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain) VALUES (?, ?, ?, ?)',
  ['UJI-STOK', 'Kategori Uji Stok', 'kategori-uji-stok', 'TANAMAN_HIAS']);
$location = static fn (string $code, string $status = 'AKTIF'): int => $insert(
  'INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES (?, ?, ?)', [$code, 'Lokasi ' . $code, $status]);
$product = static fn (string $sku, bool $variants = false, bool $batch = false): int => $insert(
  'INSERT INTO produk (sku, nama_produk, slug_produk, kategori_utama_id, deskripsi_produk, memiliki_varian,
    wajib_pencatatan_batch, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter)
   VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)',
  [$sku, 'Produk ' . $sku, 'produk-' . strtolower($sku), $categoryId, 'Produk uji stok', $variants ? 1 : 0,
    $batch ? 1 : 0, 25000, 500, 100, 100, 200]);
$variant = static fn (int $productId, string $sku): int => $insert(
  'INSERT INTO varian_produk (produk_id, sku_varian, nama_varian, harga_rupiah, berat_gram, panjang_milimeter,
    lebar_milimeter, tinggi_milimeter) VALUES (?, ?, ?, ?, ?, ?, ?, ?)',
  [$productId, $sku, 'Varian ' . $sku, 25000, 500, 100, 100, 200]);
$batch = static fn (int $productId, int $locationId, string $code): int => $insert(
  'INSERT INTO batch_persediaan (produk_id, lokasi_stok_id, nomor_kode_batch, jumlah_awal_batch) VALUES (?, ?, ?, 100)',
  [$productId, $locationId, $code]);
$move = static fn (int $productId, int $locationId, string $type, int $delta, string $key, array $extra = []): array => [...[
  'productId' => $productId, 'locationId' => $locationId, 'type' => $type, 'delta' => $delta,
  'referenceType' => 'PENGUJIAN', 'idempotencyKey' => $key, 'reason' => 'Pengujian layanan stok',
], ...$extra];
$scalar = static function (string $sql, array $values = []) use ($connection): mixed
{
  $statement = $connection->prepare($sql);
  $statement->execute($values);
  return $statement->fetchColumn();
};
$ledgerCount = static fn (int $productId): int => (int) $scalar('SELECT COUNT(*) FROM riwayat_perubahan_stok_produk WHERE produk_id = ?', [$productId]);
$productCounter = static fn (int $productId): int => (int) $scalar('SELECT jumlah_stok_jual FROM produk WHERE id = ?', [$productId]);
$variantCounter = static fn (int $variantId): int => (int) $scalar('SELECT jumlah_stok_varian FROM varian_produk WHERE id = ?', [$variantId]);
$balanceRows = static fn (int $productId, ?int $variantId, int $locationId): int => (int) $scalar(
  'SELECT COUNT(*) FROM stok_varian_produk WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ?',
  [$productId, $variantId, $locationId]);
$balanceAt = static fn (int $productId, ?int $variantId, int $locationId): ?int => ($value = $scalar(
  'SELECT jumlah_stok_saldo FROM stok_varian_produk WHERE produk_id = ? AND varian_produk_id <=> ? AND lokasi_stok_id = ?',
  [$productId, $variantId, $locationId])) === false ? null : (int) $value;
$batchState = static function (int $batchId) use ($connection): array
{
  $statement = $connection->prepare('SELECT jumlah_tersisa_batch, status_batch FROM batch_persediaan WHERE id = ?');
  $statement->execute([$batchId]);
  $row = $statement->fetch(PDO::FETCH_NUM);
  return [(int) $row[0], (string) $row[1]];
};
$l1 = $location('GDG-UTAMA');
$l2 = $location('TOKO-DUA');
$inactive = $location('GDG-NONAKTIF', 'NONAKTIF');
$p1 = $product('SKU-STOK-1');
$entry = $service->record($move($p1, $l1, 'BARANG_MASUK', 10, 'uji-masuk-0001'));
$check($entry['balanceAfter'] === 10 && $entry['replayed'] === false && $balanceRows($p1, null, $l1) === 1
  && $productCounter($p1) === 10 && $ledgerCount($p1) === 1, 'Receiving stock writes the location balance, the product counter and one ledger entry');
$ledger = $connection->prepare('SELECT perubahan_kuantitas, saldo_setelah_mutasi, jenis_mutasi_stok, kunci_idempotensi FROM riwayat_perubahan_stok_produk WHERE id = ?');
$ledger->execute([$entry['ledgerId']]);
$ledgerRow = $ledger->fetch(PDO::FETCH_NUM);
$check([(int) $ledgerRow[0], (int) $ledgerRow[1], $ledgerRow[2], $ledgerRow[3]] === [10, 10, 'BARANG_MASUK', 'uji-masuk-0001'],
  'The ledger entry records quantity, balance after, type and idempotency key');
$sale = $service->record($move($p1, $l1, 'PENJUALAN', -3, 'uji-jual-00001'));
$check($sale['balanceAfter'] === 7 && $productCounter($p1) === 7, 'A sale decreases the balance and the counter');
$replay = $service->record($move($p1, $l1, 'PENJUALAN', -3, 'uji-jual-00001'));
$check($replay['replayed'] === true && $replay['ledgerId'] === $sale['ledgerId'] && $ledgerCount($p1) === 2 && $productCounter($p1) === 7,
  'Replaying the same idempotency key changes nothing and returns the original entry');
$rejects(static fn () => $service->record($move($p1, $l1, 'PENJUALAN', -4, 'uji-jual-00001')), 'STOCK_IDEMPOTENCY_CONFLICT',
  'The same idempotency key with a different quantity is refused');
$rejects(static fn () => $service->record($move($p1, $l1, 'PENJUALAN', -8, 'uji-jual-00002')), 'INSUFFICIENT_STOCK',
  'Selling more than the location balance is refused');
$check($productCounter($p1) === 7 && $ledgerCount($p1) === 2 && $balanceAt($p1, null, $l1) === 7, 'A refused sale leaves balance, counter and ledger untouched');
$rejects(static fn () => $service->record($move($p1, $l2, 'PENJUALAN', -1, 'uji-jual-00003')), 'INSUFFICIENT_STOCK',
  'Selling from a location that holds no stock is refused');
$check($balanceRows($p1, null, $l2) === 0, 'Refusing a sale does not create an empty balance row');
$rejects(static fn () => $service->record($move($p1, $inactive, 'BARANG_MASUK', 1, 'uji-masuk-0002')), 'LOCATION_INACTIVE',
  'An inactive location cannot receive stock');
$rejects(static fn () => $service->record($move($p1, 999999, 'BARANG_MASUK', 1, 'uji-masuk-0003')), 'LOCATION_NOT_FOUND', 'An unknown location is refused');
$rejects(static fn () => $service->record($move(999999, $l1, 'BARANG_MASUK', 1, 'uji-masuk-0004')), 'STOCK_ITEM_NOT_FOUND', 'An unknown product is refused');
$customerId = (int) $scalar("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'");
$orderId = $insert("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, snapshot_alamat_pengiriman,
  kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  VALUES ('RV-STOCK-TEST', ?, '{}', 'MOCK', 'MOCK', 1000, 0, 1000)", [$customerId]);
$insert("INSERT INTO reservasi_stok_pesanan (pesanan_id, produk_id, lokasi_stok_id, metode_pembayaran, kuantitas_direservasi,
  kunci_idempotensi, waktu_kedaluwarsa) VALUES (?, ?, ?, 'QRIS', 5, 'uji-reservasi-aktif', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))",
  [$orderId, $p1, $l1]);
$availability = $service->availability($p1);
$view = (int) $scalar('SELECT stok_tersedia_untuk_checkout FROM vw_stok_tersedia_checkout WHERE produk_id = ? AND varian_produk_id IS NULL', [$p1]);
$check($availability === ['balance' => 7, 'reserved' => 5, 'available' => 2] && $view === 2,
  'Availability subtracts active reservations and matches vw_stok_tersedia_checkout');
$rejects(static fn () => $service->record($move($p1, $l1, 'PENYESUAIAN', -3, 'uji-adj-00001')), 'STOCK_RESERVED',
  'An adjustment cannot cut into reserved stock');
$service->record($move($p1, $l1, 'PENYESUAIAN', -2, 'uji-adj-00002'));
$rejects(static fn () => $service->record($move($p1, $l1, 'BARANG_RUSAK_BUANG', -1, 'uji-rusak-0001')), 'STOCK_RESERVED',
  'Discarding stock cannot cut into reserved stock either');
$rejects(static fn () => $service->record($move($p1, $l1, 'PENJUALAN', -3, 'uji-jual-tanpa-reservasi')), 'STOCK_RESERVED',
  'A sale cannot consume another order reservation simply by naming the sale type');
$connection->exec("UPDATE reservasi_stok_pesanan SET kuantitas_direservasi = 3 WHERE kunci_idempotensi = 'uji-reservasi-aktif'");
$reservationId = (int) $scalar("SELECT id FROM reservasi_stok_pesanan WHERE kunci_idempotensi = 'uji-reservasi-aktif'");
$committed = $service->record($move($p1, $l1, 'PENJUALAN', -3, 'uji-jual-00004',
  ['reservationId' => $reservationId, 'referenceType' => 'PESANAN', 'referenceId' => $orderId]));
$check($committed['balanceAfter'] === 2, 'Committing a sale consumes its own reservation instead of being blocked by it');
$connection->exec("UPDATE reservasi_stok_pesanan SET status_reservasi = 'COMMITTED' WHERE kunci_idempotensi = 'uji-reservasi-aktif'");
$check($service->availability($p1) === ['balance' => 2, 'reserved' => 0, 'available' => 2], 'A committed reservation no longer reduces availability');
$service->record($move($p1, $l2, 'BARANG_MASUK', 4, 'uji-masuk-0005'));
$service->record($move($p1, $l2, 'BARANG_MASUK', 1, 'uji-masuk-0006'));
$check($balanceRows($p1, null, $l2) === 1 && $balanceAt($p1, null, $l2) === 5 && $productCounter($p1) === 7,
  'Repeated receipts for a NULL variant keep exactly one balance row per location');
$check($service->verifyIntegrity($p1) === [], 'Counters, location balances and the ledger agree for the first product');
$p2 = $product('SKU-STOK-2', true);
$p3 = $product('SKU-STOK-3', true);
$v1 = $variant($p2, 'SKU-STOK-2-A');
$v2 = $variant($p2, 'SKU-STOK-2-B');
$v3 = $variant($p3, 'SKU-STOK-3-A');
$rejects(static fn () => $service->record($move($p2, $l1, 'BARANG_MASUK', 1, 'uji-var-00001')), 'VARIANT_REQUIRED',
  'A product with variants needs a variant for every movement');
$rejects(static fn () => $service->record($move($p2, $l1, 'BARANG_MASUK', 1, 'uji-var-00002', ['variantId' => $v3])), 'VARIANT_MISMATCH',
  'A variant of another product is refused');
$rejects(static fn () => $service->record($move($p1, $l1, 'BARANG_MASUK', 1, 'uji-var-00003', ['variantId' => $v1])), 'VARIANT_NOT_ALLOWED',
  'A product without variants refuses a variant id');
$service->record($move($p2, $l1, 'BARANG_MASUK', 5, 'uji-var-00004', ['variantId' => $v1]));
$service->record($move($p2, $l1, 'PENJUALAN', -2, 'uji-var-00005', ['variantId' => $v1]));
$service->record($move($p2, $l1, 'BARANG_MASUK', 2, 'uji-var-00006', ['variantId' => $v2]));
$check($variantCounter($v1) === 3 && $variantCounter($v2) === 2 && $productCounter($p2) === 5
  && $service->availability($p2, $v1)['balance'] === 3 && $service->verifyIntegrity($p2) === [],
  'Variant movements keep each variant counter, the product total and the ledger consistent');
$rejects(static fn () => $service->availability($p2, $v3), 'STOCK_ITEM_NOT_FOUND', 'Availability refuses a product and variant pair that do not belong together');
$p4 = $product('SKU-STOK-4', false, true);
$b1 = $batch($p4, $l1, 'BATCH-A');
$b2 = $batch($p4, $l2, 'BATCH-B');
$rejects(static fn () => $service->record($move($p4, $l1, 'BARANG_MASUK', 6, 'uji-batch-0001')), 'BATCH_REQUIRED',
  'A batch-tracked product refuses movements without a batch');
$rejects(static fn () => $service->record($move($p4, $l1, 'BARANG_MASUK', 6, 'uji-batch-0002', ['batchId' => $b2])), 'BATCH_MISMATCH',
  'A batch from another location is refused');
$service->record($move($p4, $l1, 'BARANG_MASUK', 6, 'uji-batch-0003', ['batchId' => $b1]));
$check($batchState($b1) === [6, 'AKTIF'], 'Receiving into a batch raises the batch remainder');
$service->record($move($p4, $l1, 'PENJUALAN', -6, 'uji-batch-0004', ['batchId' => $b1]));
$check($batchState($b1) === [0, 'HABIS'], 'Draining a batch marks it HABIS');
$rejects(static fn () => $service->record($move($p4, $l1, 'PENJUALAN', -1, 'uji-batch-0005', ['batchId' => $b1])), 'INSUFFICIENT_STOCK',
  'An empty batch cannot be sold from');
$service->record($move($p4, $l1, 'BARANG_MASUK', 2, 'uji-batch-0006', ['batchId' => $b1]));
$check($batchState($b1) === [2, 'AKTIF'], 'Receiving into a drained batch reactivates it');
$connection->exec("UPDATE batch_persediaan SET status_batch = 'KEDALUWARSA_DITARIK' WHERE id = $b1");
$rejects(static fn () => $service->record($move($p4, $l1, 'PENJUALAN', -1, 'uji-batch-jual-ditarik', ['batchId' => $b1])), 'BATCH_UNSALEABLE',
  'A withdrawn batch cannot be sold');
$rejects(static fn () => $service->record($move($p4, $l1, 'BARANG_MASUK', 1, 'uji-batch-0007', ['batchId' => $b1])), 'BATCH_WITHDRAWN',
  'A withdrawn batch cannot receive stock');
$service->record($move($p4, $l1, 'BARANG_RUSAK_BUANG', -1, 'uji-batch-0008', ['batchId' => $b1]));
$check($batchState($b1) === [1, 'KEDALUWARSA_DITARIK'], 'A withdrawn batch can still be written off and keeps its status');
$rejects(static fn () => $service->record($move($p1, $l1, 'PENYESUAIAN', 21, 'uji-adj-perlu-izin')), 'STOCK_APPROVAL_REQUIRED',
  'A stock adjustment above P-23 cannot bypass maker-checker by supplying an actor id');
foreach ([
  'UPDATE stok_varian_produk SET jumlah_stok_saldo = -1 WHERE produk_id = ' . $p1,
  'UPDATE batch_persediaan SET jumlah_tersisa_batch = -1 WHERE id = ' . $b1,
  'INSERT INTO stok_varian_produk (produk_id, lokasi_stok_id) VALUES (' . $p1 . ', ' . $l1 . ')',
  'INSERT INTO stok_varian_produk (produk_id, varian_produk_id, lokasi_stok_id) VALUES (' . $p2 . ', ' . $v3 . ', ' . $l1 . ')',
] as $statement)
{
  try
  {
    $connection->exec($statement);
    throw new RuntimeException('The stock schema accepted invalid data.');
  }
  catch (PDOException)
  {
    $check(true, 'The migration rejects a negative balance, duplicate NULL variant or invalid product-variant pair');
  }
}
foreach (["UPDATE riwayat_perubahan_stok_produk SET alasan_mutasi = 'x' WHERE id = {$entry['ledgerId']}",
  "DELETE FROM riwayat_perubahan_stok_produk WHERE id = {$entry['ledgerId']}"] as $statement)
{
  try
  {
    $connection->exec($statement);
    throw new RuntimeException('The database allowed a stock ledger mutation.');
  }
  catch (PDOException $error)
  {
    $check(str_contains($error->getMessage(), 'PELANGGARAN_BUKU_BESAR_STOK'), 'The ledger refuses ' . strtok($statement, ' '));
  }
}
try
{
  $connection->exec("UPDATE produk SET jumlah_stok_jual = -1 WHERE id = $p1");
  throw new RuntimeException('The database allowed a negative product counter.');
}
catch (PDOException $error)
{
  $check(str_contains($error->getMessage(), 'PELANGGARAN_STOK_BR05'), 'The product counter trigger refuses negative stock as a second line of defence');
}
$beforeLedger = $ledgerCount($p1);
$connection->beginTransaction();
$service->record($move($p1, $l2, 'BARANG_MASUK', 3, 'uji-trx-000001'));
$connection->rollBack();
$check($ledgerCount($p1) === $beforeLedger && $balanceAt($p1, null, $l2) === 5 && $productCounter($p1) === 7,
  'A movement recorded inside the caller transaction is rolled back with it');
$connection->beginTransaction();
$connection->query('SELECT COUNT(*) FROM reservasi_stok_pesanan')->fetchColumn();
$other = authFixtureConnection($fixture);
$newReservation = $other->prepare("INSERT INTO reservasi_stok_pesanan (pesanan_id, produk_id, lokasi_stok_id,
  metode_pembayaran, kuantitas_direservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, ?, 'QRIS', 2, 'uji-reservasi-snapshot', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))");
$newReservation->execute([$orderId, $p1, $l1]);
try
{
  $service->record($move($p1, $l1, 'BARANG_RUSAK_BUANG', -1, 'uji-reservasi-snapshot-jual'));
  throw new RuntimeException('An older caller snapshot bypassed a newly committed reservation.');
}
catch (HttpException $error)
{
  $check(in_array($error->errorCode, ['STOCK_RESERVED', 'STOCK_SNAPSHOT_STALE'], true),
    'An older caller snapshot cannot consume a newly committed reservation; stale MariaDB snapshots require a whole-transaction retry');
}
if ($connection->inTransaction())
{
  $connection->rollBack();
}
$other->exec("UPDATE reservasi_stok_pesanan SET status_reservasi = 'RELEASED' WHERE kunci_idempotensi = 'uji-reservasi-snapshot'");
$connection->beginTransaction();
try
{
  $service->record($move($p1, $l2, 'BARANG_MASUK', 1, 'uji-savepoint-invalid-actor', ['actorId' => 999999]));
  throw new RuntimeException('Expected a foreign key refusal at the ledger insert.');
}
catch (PDOException)
{
  $connection->commit();
  $check($productCounter($p1) === 7 && $balanceAt($p1, null, $l2) === 5 && $ledgerCount($p1) === $beforeLedger,
    'A failed ledger insert rolls back its own balance updates even when the caller catches and commits');
}
foreach ([
  'a short idempotency key' => $move($p1, $l1, 'BARANG_MASUK', 1, 'short'),
  'a zero quantity' => $move($p1, $l1, 'BARANG_MASUK', 0, 'uji-valid-0001'),
  'a float quantity' => $move($p1, $l1, 'BARANG_MASUK', 1, 'uji-valid-0002', ['delta' => 1.0]),
  'a positive sale' => $move($p1, $l1, 'PENJUALAN', 1, 'uji-valid-0003'),
  'a negative receipt' => $move($p1, $l1, 'BARANG_MASUK', -1, 'uji-valid-0004'),
  'an unknown movement type' => $move($p1, $l1, 'HILANG', 1, 'uji-valid-0005'),
  'an unknown field' => $move($p1, $l1, 'BARANG_MASUK', 1, 'uji-valid-0006', ['harga' => 1]),
  'an empty reason' => $move($p1, $l1, 'BARANG_MASUK', 1, 'uji-valid-0007', ['reason' => '  ']),
  'a control character in the reason' => $move($p1, $l1, 'BARANG_MASUK', 1, 'uji-valid-0008', ['reason' => "a\x00b"]),
  'a string product id' => $move($p1, $l1, 'BARANG_MASUK', 1, 'uji-valid-0009', ['productId' => '1']),
] as $label => $movement)
{
  $invalid(static fn () => $service->record($movement), 'The service refuses ' . $label);
}
$check($service->verifyIntegrity() === [], 'The whole fixture catalog passes the integrity check after every scenario');
$connection->exec("UPDATE stok_varian_produk SET jumlah_stok_saldo = jumlah_stok_saldo + 1 WHERE produk_id = $p1 AND lokasi_stok_id = $l2");
$codes = array_column($service->verifyIntegrity($p1), 'code');
$check(in_array('LOCATION_LEDGER_MISMATCH', $codes, true) && in_array('PRODUCT_COUNTER_MISMATCH', $codes, true),
  'The integrity check detects a balance edited outside the service');
$report = ['passed' => true, 'count' => count($checks), 'engine' => str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql',
  'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
file_put_contents($fixture['root'] . '/storage/reports/foundation/stock-ledger-' . $report['engine'] . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'engine' => $report['engine']], JSON_THROW_ON_ERROR) . PHP_EOL;
