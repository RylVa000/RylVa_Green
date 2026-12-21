<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\CatalogStockReceipt;
use RylvaGreen\Domain\Catalog\ProductService;
use RylvaGreen\Domain\Catalog\ProductSku;
use RylvaGreen\Domain\Catalog\TaxonomyService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$settings = [...$fixture['settings'], 'baseUrl' => 'http://127.0.0.1'];
$media = new CatalogMediaStorage($fixture['directory'] . '/catalog-media', $settings['sessionSecret']);
$service = new ProductService($connection, $media, $settings);
if (($argv[1] ?? '') === '--worker')
{
  $job = json_decode(file_get_contents($fixture['directory'] . '/products-race.json'), true, 32, JSON_THROW_ON_ERROR);
  try
  {
    $service->mutate($job['actor'], $job['sessionHash'], 'save', [...$job['input'], 'brand' => 'Worker ' . $argv[2]]);
    echo 'SAVED';
  }
  catch (HttpException $error)
  {
    echo $error->errorCode;
  }
  exit;
}
$checks = [];
$check = static function (bool $passed, string $message) use (&$checks, $fixture): void
{
  if (!$passed)
  {
    file_put_contents($fixture['directory'] . '/products-failure.json', json_encode(['failedCheck' => $message, 'completed' => count($checks)], JSON_THROW_ON_ERROR));
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$reject = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Rejected: ' . $code);
    return;
  }
  throw new RuntimeException('Expected ' . $code);
};
$accounts = array_column($connection->query('SELECT * FROM akun_pengguna')->fetchAll(PDO::FETCH_ASSOC), null, 'peran');
$owner = $accounts['SUPERADMIN'];
$admin = $accounts['ADMIN'];
$customer = $accounts['CUSTOMER'];
$makeSession = static function (array $account, bool $verified = true) use ($connection): string
{
  $sessionHash = hash('sha256', random_bytes(32));
  $create = $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi,
    token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi,
    waktu_kedaluwarsa) VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 15 MINUTE))");
  $create->execute([$sessionHash, $account['id'], bin2hex(random_bytes(32)), hash('sha256', 'Fixture'), (int) $verified]);
  return $sessionHash;
};
$sessionHash = $makeSession($owner);
$adminSession = $makeSession($admin);
$pendingSession = $makeSession($owner, false);
$taxonomy = new TaxonomyService($connection);
$category = $taxonomy->mutate($owner, $sessionHash, 'save', ['kind' => 'categories', 'name' => 'Kategori Produk Uji',
  'code' => 'PRODUK_TEST', 'slug' => 'produk-test', 'domain' => 'TANAMAN_HIAS', 'parent' => '',
  'description' => '', 'position' => 0, 'active' => true, 'reason' => 'Persiapan kategori produk']);
$attribute = $taxonomy->mutate($owner, $sessionHash, 'save', ['kind' => 'attributes', 'name' => 'Ukuran SKU Uji',
  'code' => 'UKURAN_SKU_TEST', 'type' => 'PILIHAN_TUNGGAL', 'unit' => 'cm', 'variant' => true,
  'filterable' => true, 'active' => false, 'position' => 0, 'reason' => 'Persiapan atribut SKU']);
$attributeId = $attribute['id'];
foreach (['KECIL', 'BESAR'] as $code)
{
  $taxonomy->mutate($owner, $sessionHash, 'option-save', ['kind' => 'attributes', 'id' => $attributeId,
    'expectedVersion' => $taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $attributeId])['item']['version'],
    'name' => $code, 'code' => $code, 'active' => true, 'position' => 0, 'reason' => 'Tambah ukuran SKU uji']);
}
$taxonomy->mutate($owner, $sessionHash, 'save', ['kind' => 'attributes', 'id' => $attributeId,
  'expectedVersion' => $taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $attributeId])['item']['version'],
  'name' => 'Ukuran SKU Uji', 'code' => 'UKURAN_SKU_TEST', 'type' => 'PILIHAN_TUNGGAL', 'unit' => 'cm',
  'variant' => true, 'filterable' => true, 'active' => true, 'position' => 0, 'reason' => 'Aktifkan ukuran SKU']);
$options = $taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $attributeId])['item']['options'];
$color = ['kind' => 'attributes', 'name' => 'Warna SKU Uji', 'code' => 'WARNA_SKU_TEST', 'type' => 'PILIHAN_TUNGGAL',
  'unit' => '', 'variant' => true, 'filterable' => true, 'position' => 1, 'reason' => 'Siapkan pembeda warna'];
$colorId = $taxonomy->mutate($owner, $sessionHash, 'save', [...$color, 'active' => false])['id'];
$colorVersion = static fn () => $taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $colorId])['item']['version'];
$taxonomy->mutate($owner, $sessionHash, 'option-save', ['kind' => 'attributes', 'id' => $colorId,
  'expectedVersion' => $colorVersion(), 'name' => 'HIJAU', 'code' => 'HIJAU', 'active' => true,
  'position' => 0, 'reason' => 'Tambah pilihan warna']);
$taxonomy->mutate($owner, $sessionHash, 'save', [...$color, 'id' => $colorId,
  'expectedVersion' => $colorVersion(), 'active' => true]);
$greenOption = $taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $colorId])['item']['options'][0]['id'];
$image = imagecreatetruecolor(1200, 1000);
imagefill($image, 0, 0, imagecolorallocate($image, 107, 144, 113));
ob_start();
imagepng($image);
$png = ob_get_clean();
imagedestroy($image);
$photoFile = $fixture['directory'] . '/catalog-test-photo.png';
file_put_contents($photoFile, $png);
$photo = $service->upload($owner, $sessionHash, $png . '<?php echo "untrusted"; ?>');
$product = ['name' => 'Produk PHP Uji', 'sku' => 'PHP-TEST', 'slug' => 'produk-php-uji', 'type' => 'TANAMAN_HIAS',
  'handling' => 'TAHAN_LAMA', 'stockPolicy' => 'BUKAN_PAKET', 'brand' => '', 'material' => '', 'unit' => 'POT',
  'completeness' => '', 'description' => 'Produk untuk pengujian layanan lokal.', 'care' => '', 'warning' => '', 'species' => '',
  'price' => 10000, 'salePrice' => null, 'saleStart' => null, 'saleEnd' => null, 'weight' => 100, 'length' => 100,
  'width' => 100, 'height' => 100, 'lowStock' => 5, 'hasVariants' => false, 'batchRequired' => false, 'active' => true,
  'categoryIds' => [$category['id']], 'primaryCategory' => $category['id'], 'attributes' => [], 'variants' => [],
  'images' => [['key' => $photo['key'], 'proof' => $photo['proof'], 'alt' => 'Foto tanaman uji']], 'reason' => 'Pengujian produk PHP'];
if (($argv[1] ?? '') === '--seed')
{
  if (in_array('--with-location', $argv, true))
  {
    $connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('UJI-RECEIPT', 'Gudang Uji', 'AKTIF')");
  }
  file_put_contents($fixture['directory'] . '/products-fixture.json', json_encode(['input' => $product, 'attributeId' => $attributeId,
    'options' => $options, 'photoFile' => $photoFile], JSON_THROW_ON_ERROR));
  echo json_encode(['seeded' => true, 'catalogFile' => $fixture['directory'] . '/products-fixture.json'], JSON_THROW_ON_ERROR);
  exit;
}
$read = static fn (string $id): array => $service->read($owner, $sessionHash, ['id' => $id])['item'];
$save = static function (array $values) use ($read, $service, $owner, $sessionHash): array
{
  if (isset($values['id']))
  {
    $values['expectedVersion'] = $read((string) $values['id'])['version'];
  }
  return $service->mutate($owner, $sessionHash, 'save', $values);
};
$check(getimagesizefromstring($media->bytes($photo['key']))['mime'] === 'image/webp'
  && !str_contains($media->bytes($photo['key']), 'untrusted'), 'Server decodes and re-encodes images instead of trusting uploaded bytes');
$reject(static fn () => $service->upload($owner, $sessionHash, '<svg xmlns="http://www.w3.org/2000/svg"></svg>'), 'VALIDATION_FAILED');
$reject(static fn () => $service->upload($owner, $sessionHash, str_repeat('x', 5 * 1024 * 1024 + 1)), 'VALIDATION_FAILED');
$reject(static fn () => $media->bytes('../config/.env'), 'VALIDATION_FAILED');
$reject(static fn () => $media->verify($photo['key'], $photo['proof'], (int) $admin['id']), 'VALIDATION_FAILED');
$reject(static fn () => $media->verify($photo['key'], '1.invalid', (int) $owner['id']), 'VALIDATION_FAILED');
$reject(static fn () => $service->read($customer, $sessionHash, []), 'ACCESS_DENIED');
$reject(static fn () => $service->read($owner, $adminSession, []), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $service->mutate($owner, $pendingSession, 'save', $product), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $save([...$product, 'stock' => 100]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'price' => 100.5]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'images' => []]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'careSections' => [['title' => 'Panduan', 'text' => 'Isi panduan', 'icon' => 'unknown']]]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'images' => [['key' => $photo['key'], 'alt' => 'Tanpa bukti unggahan']]]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'primaryCategory' => 999999]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'salePrice' => 11000, 'saleStart' => '2026-11-30T00:00:00Z', 'saleEnd' => '2026-12-30T00:00:00Z']), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'salePrice' => 9000, 'saleStart' => '2026-02-30T00:00:00Z', 'saleEnd' => '2026-12-30T00:00:00Z']), 'VALIDATION_FAILED');
$id = $save($product)['id'];
$check($read($id)['name'] === $product['name'] && $read($id)['stock']['balance'] === 0
  && count($read($id)['images']) === 1, 'Product, categories and re-encoded photos persist with zero initial stock');
$reject(static fn () => $save([...$product, 'name' => 'Duplikat', 'slug' => 'duplikat']), 'SKU_DUPLICATE');
$stale = [...$product, 'id' => $id, 'expectedVersion' => $read($id)['version']];
$save([...$product, 'id' => $id, 'brand' => 'Pertama']);
$save([...$product, 'id' => $id]);
$reject(static fn () => $service->mutate($owner, $sessionHash, 'save', $stale), 'PRODUCT_CONFLICT');
$reject(static fn () => $save([...$product, 'id' => $id, 'price' => 20000]), 'PRICE_REVIEW_REQUIRED');
$updated = $save([...$product, 'id' => $id, 'price' => 20000, 'priceConfirmed' => true]);
$check($updated['priceWarningQueued'] && (int) $connection->query("SELECT COUNT(*) FROM notifikasi WHERE kode_notifikasi = 'N_19'")->fetchColumn() > 0
  && (int) $connection->query("SELECT COUNT(*) FROM antrean_keluar WHERE kode_templat_notifikasi = 'N_19'")->fetchColumn() > 0,
  'Confirmed large price changes atomically queue dashboard and encrypted email notifications');
$discount = [...$product, 'id' => $id, 'price' => 20000, 'salePrice' => 2000,
  'saleStart' => '2027-01-01T00:00:00Z', 'saleEnd' => '2027-02-01T00:00:00Z'];
$reject(static fn () => $save($discount), 'PRICE_REVIEW_REQUIRED');
$save([...$discount, 'priceConfirmed' => true]);
$reject(static fn () => $save([...$discount, 'saleStart' => '2026-12-01T00:00:00Z']), 'PRICE_REVIEW_REQUIRED');
$save([...$product, 'id' => $id, 'price' => 20000, 'priceConfirmed' => true]);
$check($read($id)['salePrice'] === null, 'Deep-discount periods require review and can be explicitly cleared');
$variantBase = ['name' => 'Kecil', 'sku' => 'PHP-SKU-K', 'unit' => 'POT', 'price' => 10000, 'salePrice' => null,
  'saleStart' => null, 'saleEnd' => null, 'weight' => 100, 'length' => 100, 'width' => 100, 'height' => 100,
  'lowStock' => 5, 'active' => true, 'attributes' => [['attributeId' => $attributeId, 'optionIds' => [$options[0]['id']]]]];
$variantProduct = [...$product, 'name' => 'Produk Varian', 'sku' => 'PHP-VARIANTS', 'slug' => 'produk-varian', 'hasVariants' => true,
  'variants' => [$variantBase, [...$variantBase, 'name' => 'Besar', 'sku' => 'PHP-SKU-B', 'attributes' => [['attributeId' => $attributeId, 'optionIds' => [$options[1]['id']]]]]]];
$variantProductId = $save($variantProduct)['id'];
$variants = $read($variantProductId)['variants'];
$check(count($variants) === 2 && $variants[0]['stock']['balance'] === 0, 'Variants retain their own SKU, attributes, price and stock identity');
$reject(static fn () => $save([...$variantProduct, 'id' => $variantProductId]), 'SKU_DUPLICATE');
$duplicate = [...$variantProduct, 'sku' => 'DUP-COMBINATION', 'slug' => 'dup-combination', 'variants' => [$variantBase, [...$variantBase, 'sku' => 'OTHER-COMBO']]];
$reject(static fn () => $save($duplicate), 'VALIDATION_FAILED');
$mismatchedOption = [...$variantBase, 'sku' => 'MISMATCHED-OPTION',
  'attributes' => [['attributeId' => $attributeId, 'optionIds' => [$greenOption]]]];
$reject(static fn () => $save([...$variantProduct, 'sku' => 'WRONG-VARIANT-OPTION', 'slug' => 'wrong-variant-option',
  'variants' => [$mismatchedOption]]), 'VALIDATION_FAILED');
$reject(static fn () => $save([...$product, 'sku' => 'PHP-SKU-K', 'slug' => 'cross-sku']), 'SKU_DUPLICATE');
$foreignVariants = $variants;
foreach ($foreignVariants as &$variant)
{
  unset($variant['stock']);
}
unset($variant);
$reject(static fn () => $save([...$product, 'id' => $id, 'hasVariants' => true, 'variants' => $foreignVariants]), 'VARIANT_NOT_FOUND');
$inputVariants = array_map(static function (array $variant): array
{
  unset($variant['stock']);
  return $variant;
}, $variants);
$save([...$variantProduct, 'id' => $variantProductId, 'variants' => $inputVariants]);
$check(array_column($read($variantProductId)['variants'], 'id') === array_column($variants, 'id'), 'Editing variants preserves saved IDs');
$connection->prepare('UPDATE gambar_produk SET varian_produk_id = ? WHERE produk_id = ?')->execute([$variants[1]['id'], $variantProductId]);
$connection->prepare('UPDATE varian_produk SET status_varian_utama = (id = ?) WHERE produk_id = ?')->execute([$variants[1]['id'], $variantProductId]);
$save([...$variantProduct, 'id' => $variantProductId, 'variants' => $inputVariants]);
$check((int) $connection->query('SELECT varian_produk_id FROM gambar_produk WHERE produk_id = ' . (int) $variantProductId)->fetchColumn() === (int) $variants[1]['id']
  && (int) $connection->query('SELECT id FROM varian_produk WHERE produk_id = ' . (int) $variantProductId . ' AND status_varian_utama = 1')->fetchColumn() === (int) $variants[1]['id'],
  'Metadata edits preserve existing variant-specific photo links and the active default SKU');
$check($taxonomy->read($owner, $sessionHash, ['kind' => 'attributes', 'id' => $attributeId])['item']['usage']['total'] === 1,
  'Taxonomy usage immediately reflects real variant relations');
$connection->exec("CREATE TRIGGER test_product_audit_failure AFTER INSERT ON log_audit FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Controlled fixture failure'");
try
{
  $before = $read($id);
  $notificationCount = (int) $connection->query('SELECT COUNT(*) FROM notifikasi')->fetchColumn();
  $outboxCount = (int) $connection->query('SELECT COUNT(*) FROM antrean_keluar')->fetchColumn();
  try
  {
    $save([...$product, 'id' => $id, 'name' => 'Must Roll Back', 'price' => 50000, 'priceConfirmed' => true]);
    throw new RuntimeException('Audit failure was ignored');
  }
  catch (PDOException)
  {
    $check($read($id)['version'] === $before['version'] && $read($id)['images'] === $before['images']
      && (int) $connection->query('SELECT COUNT(*) FROM notifikasi')->fetchColumn() === $notificationCount
      && (int) $connection->query('SELECT COUNT(*) FROM antrean_keluar')->fetchColumn() === $outboxCount,
      'Audit failure rolls back product fields, relations, images and notifications');
  }
}
finally
{
  $connection->exec('DROP TRIGGER test_product_audit_failure');
}
$raceInput = [...$product, 'id' => $id, 'price' => 20000, 'expectedVersion' => $read($id)['version']];
file_put_contents($fixture['directory'] . '/products-race.json', json_encode(['actor' => $owner, 'sessionHash' => $sessionHash, 'input' => $raceInput], JSON_THROW_ON_ERROR));
$workers = [];
foreach ([1, 2] as $number)
{
  $pipes = [];
  $process = proc_open([PHP_BINARY, __FILE__, '--worker', (string) $number], [0 => ['pipe', 'r'], 1 => ['pipe', 'w'], 2 => ['pipe', 'w']], $pipes);
  fclose($pipes[0]);
  $workers[] = [$process, $pipes];
}
$outcomes = [];
foreach ($workers as [$process, $pipes])
{
  $outcomes[] = stream_get_contents($pipes[1]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $check(proc_close($process) === 0, 'Concurrent catalog worker completed');
}
sort($outcomes);
$check($outcomes === ['PRODUCT_CONFLICT', 'SAVED'], 'Concurrent product writers cannot silently overwrite each other');
unlink($fixture['directory'] . '/products-race.json');
$reject(static fn () => $service->mutate($admin, $adminSession, 'delete', ['id' => $id,
  'expectedVersion' => $read($id)['version'], 'reason' => 'Admin mencoba hapus']), 'ACCESS_DENIED');
$deleted = $service->mutate($owner, $sessionHash, 'variant-delete', ['id' => $variantProductId,
  'variantId' => $variants[0]['id'], 'expectedVersion' => $read($variantProductId)['version'], 'reason' => 'Hapus varian belum dipakai']);
$check(!$deleted['deleted'] && count($read($variantProductId)['variants']) === 1, 'SuperAdmin can delete unused variants without changing another SKU');
$service->mutate($owner, $sessionHash, 'delete', ['id' => $variantProductId,
  'expectedVersion' => $read($variantProductId)['version'], 'reason' => 'Hapus produk belum dipakai']);
$reject(static fn () => $read($variantProductId), 'PRODUCT_NOT_FOUND');
$check($service->read($admin, $adminSession, ['q' => 'PHP-TEST'])['total'] === 1, 'Admin reads the same persisted catalog with literal server search');
$reject(static fn () => $service->read($owner, $sessionHash, ['q' => ['invalid']]), 'VALIDATION_FAILED');
$connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('CATALOG-TEST', 'Lokasi Uji Katalog', 'AKTIF')");
$locationId = (int) $connection->lastInsertId();
(new RylvaGreen\Domain\Stock\Services\StockLedgerService($connection))->record(['productId' => (int) $id,
  'locationId' => $locationId, 'type' => 'BARANG_MASUK', 'delta' => 5, 'referenceType' => 'PENERIMAAN',
  'idempotencyKey' => 'catalog-stock-test-1', 'actorId' => (int) $owner['id'], 'reason' => 'Penerimaan stok fixture']);
$check($read($id)['stock']['balance'] === 5, 'Product reads use the real stock ledger balance');
$catalogSnapshot = $service->read($admin, $adminSession, ['q' => 'PHP-TEST', 'location' => (string) $locationId]);
$check($catalogSnapshot['total'] === 1 && (int) $catalogSnapshot['items'][0]['available'] === 5
  && $catalogSnapshot['summary']['lowSkus'] === 1, 'Approved catalog summaries and rows use the real location balance per SKU');
$check(count($catalogSnapshot['items'][0]['categories']) > 0 && $catalogSnapshot['items'][0]['image'] !== null,
  'Approved catalog rows receive persisted categories and photo keys');
$check($service->read($admin, $adminSession, ['availability' => 'low'])['total'] === 1
  && $service->read($admin, $adminSession, ['availability' => 'empty'])['total'] === 0,
  'Summary stock filters distinguish low and empty SKUs');
foreach ([['sort' => 'invalid'], ['availability' => []], ['handling' => 'invalid'], ['location' => '999999999']] as $invalidQuery)
{
  $reject(static fn () => $service->read($admin, $adminSession, $invalidQuery), 'VALIDATION_FAILED');
}
$reject(static fn () => $save([...$product, 'id' => $id, 'unit' => 'SET']), 'PRODUCT_IN_USE');
$reject(static fn () => $service->mutate($owner, $sessionHash, 'delete', ['id' => $id,
  'expectedVersion' => $read($id)['version'], 'reason' => 'Hapus produk yang memiliki buku besar']), 'PRODUCT_IN_USE');
$save([...$product, 'id' => $id, 'price' => 20000, 'brand' => 'Metadata setelah penerimaan']);
$check($read($id)['stock']['balance'] === 5, 'Metadata updates cannot overwrite stock counters');
$connection->prepare("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, status_pesanan, snapshot_alamat_pengiriman,
  kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  VALUES ('RV-CATALOG-TEST', ?, 'MENUNGGU_PEMBAYARAN', '{}', 'MOCK', 'MOCK', 20000, 0, 20000)")->execute([$customer['id']]);
$orderId = $connection->lastInsertId();
$connection->prepare("INSERT INTO item_pesanan (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot,
  jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
  VALUES (?, ?, 'PHP-TEST', 'Snapshot produk lama', 'TAHAN_LAMA', 20000, 20000, 1, 20000)")->execute([$orderId, $id]);
$check($read($id)['unpaidOrders'] === 1, 'Pending-payment impact counts actual order references');
$save([...$product, 'id' => $id, 'name' => 'Nama terbaru', 'price' => 40000, 'priceConfirmed' => true, 'active' => false]);
$snapshot = $connection->query('SELECT * FROM item_pesanan WHERE pesanan_id = ' . (int) $orderId)->fetch(PDO::FETCH_ASSOC);
$check($snapshot['nama_produk_snapshot'] === 'Snapshot produk lama' && (int) $snapshot['harga_satuan_final_snapshot'] === 20000,
  'Price/status changes never rewrite existing order snapshots');
$store = new RylvaGreen\Domain\Settings\SystemParameterStore($connection);
$definition = (new RylvaGreen\Domain\Settings\SystemParameterCatalog())->definition('P-24');
$store->write($definition, ['percent' => 10], 1, (int) $owner['id'], 'Kebijakan fixture harga');
$reject(static fn () => $save([...$product, 'id' => $id, 'price' => 46000]), 'PRICE_REVIEW_REQUIRED');
$store->write($definition, ['percent' => 50], 2, (int) $owner['id'], 'Pulihkan kebijakan fixture');
$batchProductId = $save([...$variantProduct, 'batchRequired' => true])['id'];
$batchVariants = $read($batchProductId)['variants'];
$recordReceipt = static fn (array $data): array => (new CatalogStockReceipt($connection))->record($admin, $adminSession, $data);
$receipt = ['productId' => $batchProductId, 'variantId' => $batchVariants[1]['id'], 'locationId' => $locationId,
  'quantity' => 4, 'reference' => 'DOK-UJI-001', 'reason' => 'Penerimaan batch fixture', 'batch' => 'LOT-01',
  'expires' => gmdate('Y-m-d', time() + 86400), 'idempotencyKey' => 'c11cddce-7046-4b1f-9790-8007a669ce3b'];
$reject(static fn () => $recordReceipt([...$receipt, 'expires' => '']), 'VALIDATION_FAILED');
$reject(static fn () => $recordReceipt([...$receipt, 'variantId' => null]), 'VARIANT_MISMATCH');
$initial = $recordReceipt($receipt);
$repeat = $recordReceipt($receipt);
$received = $read($batchProductId);
$check($initial['balanceAfter'] === 4 && $repeat['replayed'] && $initial['ledgerId'] === $repeat['ledgerId']
  && $received['variants'][0]['stock']['balance'] === 0 && $received['variants'][1]['stock']['balance'] === 4
  && count($received['stockBatches']) === 1 && (int) $received['stockBatches'][0]['quantity'] === 4,
  'Admin receipt creates one batch and changes only the selected SKU; replay does not add stock');
$orphan = $service->upload($owner, $sessionHash, $png);
touch($fixture['directory'] . '/catalog-media/' . $orphan['key'], time() - 3 * 86400);
touch($fixture['directory'] . '/catalog-media/' . $photo['key'], time() - 3 * 86400);
$pruned = $media->prune($connection);
$check($pruned['removed'] === 1 && is_file($fixture['directory'] . '/catalog-media/' . $photo['key']),
  'Cleanup removes expired orphan uploads while preserving database-linked photos');
$connection->exec("CREATE TRIGGER test_product_outbox_failure AFTER INSERT ON antrean_keluar FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Controlled outbox fixture failure'");
try
{
  $versionBeforeOutbox = $read($id)['version'];
  $auditBeforeOutbox = (int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn();
  try
  {
    $save([...$product, 'id' => $id, 'price' => 100000, 'priceConfirmed' => true]);
    throw new RuntimeException('Outbox failure was ignored');
  }
  catch (PDOException)
  {
    $check($read($id)['version'] === $versionBeforeOutbox
      && (int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn() === $auditBeforeOutbox,
      'Notification failure rolls back product and the already-appended audit event');
  }
}
finally
{
  $connection->exec('DROP TRIGGER test_product_outbox_failure');
}
$vitaminCategory = $taxonomy->mutate($owner, $sessionHash, 'save', [
  'kind' => 'categories', 'name' => 'Vitamin', 'code' => 'VIT', 'slug' => 'vitamin',
  'domain' => 'PUPUK_DAN_PERAWATAN', 'parent' => '', 'active' => true,
  'description' => '', 'position' => 0, 'reason' => 'Persiapan SKU otomatis'
]);
$vitamin = [...$product, 'name' => 'Vitamin Tanaman Auksin', 'brand' => 'Rylva Green', 'sku' => '',
  'skuVariant' => '50 ml', 'slug' => 'vitamin-tanaman-auksin',
  'categoryIds' => [(int) $vitaminCategory['id']], 'primaryCategory' => (int) $vitaminCategory['id']];
$vitaminId = $save($vitamin)['id'];
$vitaminNumber = 'P' . str_pad($vitaminId, 3, '0', STR_PAD_LEFT);
$sku = $read($vitaminId)['sku'];
$check($sku === $vitaminNumber . '-VIT-AUKSIN-50ML'
  && ProductSku::base(ProductSku::prefix(2, 'VIT', $vitamin['name']), $vitamin['skuVariant'], '')
    === 'P002-VIT-AUKSIN-50ML'
  && ProductSku::base(ProductSku::prefix(1, 'PGT', 'Pot Gantung Anyaman 1M'), '1 m', '')
    === 'P001-PGT-ANYAMAN-1M',
  'Automatic SKU uses the real ID, configured category code and a readable product name');
$reject(static fn () => $save([...$vitamin, 'id' => $vitaminId]), 'VALIDATION_FAILED');
$save([...$vitamin, 'id' => $vitaminId, 'sku' => $sku, 'brand' => 'Merek baru']);
$check($read($vitaminId)['sku'] === $sku, 'Editing product details preserves the stored SKU');
$vitaminVariantId = $save([...$vitamin, 'skuName' => 'Auksin Pro', 'skuSuffix' => 'rg',
  'hasVariants' => true, 'slug' => 'vitamin-dua-kemasan',
  'variants' => [
    [...$variantProduct['variants'][0], 'name' => 'Ukuran: 50ml', 'sku' => ''],
    [...$variantProduct['variants'][1], 'name' => 'Kemasan: 50 ml', 'sku' => '']
  ]])['id'];
$vitaminVariants = $read($vitaminVariantId);
$variantPrefix = 'P' . str_pad($vitaminVariantId, 3, '0', STR_PAD_LEFT) . '-VIT-AUKSINPRO';
$check($vitaminVariants['sku'] === $variantPrefix . '-RG'
  && array_column($vitaminVariants['variants'], 'sku') === [$variantPrefix . '-50ML-RG', $variantPrefix . '-50ML-RG-2'],
  'New variants share the chosen short name, include an explicit brand code and handle a collision');
$check(0 === (int) $connection->query("SELECT COUNT(*) FROM produk WHERE sku LIKE 'TMP-%'")->fetchColumn(),
  'No temporary product SKU is committed');

$stockLedger = new RylvaGreen\Domain\Stock\Services\StockLedgerService($connection);
$connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('CONVERT-TEST', 'Gudang Kedua Uji', 'AKTIF')");
$otherLocationId = (int) $connection->lastInsertId();
$stockLedger->record(['productId' => (int) $id, 'locationId' => $otherLocationId, 'type' => 'BARANG_MASUK', 'delta' => 3,
  'referenceType' => 'PENERIMAAN', 'idempotencyKey' => 'catalog-conversion-stock', 'reason' => 'Stok ukuran lama di lokasi kedua']);
$beforeConversion = $read($id);
$conversion = [...$product, 'id' => $id, 'price' => $beforeConversion['price'], 'hasVariants' => true,
  'preservePrimarySku' => true, 'variants' => [
    [...$variantBase, 'sku' => $product['sku'], 'price' => $beforeConversion['price']],
    [...$variantProduct['variants'][1], 'sku' => 'PHP-TEST-LITER', 'price' => 90000]
  ]];
$check($beforeConversion['primarySkuConversionRequired'], 'The editor sees that the old SKU must be preserved');
$connection->prepare("INSERT INTO reservasi_stok_pesanan (pesanan_id, produk_id, lokasi_stok_id, metode_pembayaran,
  kuantitas_direservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, ?, 'QRIS', 1, 'catalog-conversion-hold', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
  ->execute([$orderId, $id, $locationId]);
$reject(static fn () => $save($conversion), 'PRIMARY_SKU_RESERVED');
$connection->exec("UPDATE reservasi_stok_pesanan SET status_reservasi = 'RELEASED' WHERE kunci_idempotensi = 'catalog-conversion-hold'");
$reject(static fn () => $save([...$conversion, 'preservePrimarySku' => false, 'variants' => [
  [...$conversion['variants'][0], 'sku' => 'PHP-TEST-NEW'], $conversion['variants'][1]
]]), 'PRODUCT_IN_USE');
$connection->prepare("INSERT INTO keranjang (akun_pengguna_id, status_keranjang) VALUES (?, 'AKTIF')")->execute([$customer['id']]);
$cartId = $connection->lastInsertId();
$connection->prepare('INSERT INTO item_keranjang_belanja (keranjang_id, produk_id) VALUES (?, ?)')->execute([$cartId, $id]);
$cartItemId = $connection->lastInsertId();
$ledgerBefore = $connection->query('SELECT * FROM riwayat_perubahan_stok_produk WHERE produk_id = ' . (int) $id)
  ->fetchAll(PDO::FETCH_ASSOC);
$locationStatus = $connection->prepare('UPDATE lokasi_stok SET status_aktif = ? WHERE id = ?');
$locationStatus->execute(['NONAKTIF', $otherLocationId]);
$reject(static fn () => $save($conversion), 'LOCATION_INACTIVE');
$failedConversion = $read($id);
$check(!$failedConversion['hasVariants'] && $failedConversion['stock']['balance'] === 8
  && $failedConversion['stockByLocation'] === $beforeConversion['stockByLocation'],
  'A failed transfer rolls back both locations and leaves the old SKU intact');
$locationStatus->execute(['AKTIF', $otherLocationId]);
$save($conversion);
$afterConversion = $read($id);
$converted = $afterConversion['variants'];
$check($afterConversion['sku'] === $product['sku'] && $converted[0]['sku'] === $product['sku']
  && $converted[0]['stock']['balance'] === 8 && $converted[1]['stock']['balance'] === 0
  && $afterConversion['stock']['balance'] === $beforeConversion['stock']['balance'],
  'The original SKU keeps both location balances while the new variant starts at zero');
$check($afterConversion['skus'][0]['price'] === $beforeConversion['price'] && $converted[1]['price'] === 90000
  && $stockLedger->verifyIntegrity((int) $id) === [], 'Both prices and stock counters agree with the ledger');
$convertedLocations = [];
foreach ($afterConversion['stockByLocation'] as $row)
{
  if ((int) $row['sku'] === (int) $converted[0]['id'])
  {
    $convertedLocations[(int) $row['locationId']] = (int) $row['balance'];
  }
}
$check($convertedLocations[$locationId] === 5 && $convertedLocations[$otherLocationId] === 3,
  'The conversion allocates the old stock to the same warehouses');
$originalLedger = $connection->query("SELECT * FROM riwayat_perubahan_stok_produk WHERE jenis_referensi <> 'KONVERSI_VARIAN'
  AND produk_id = " . (int) $id)->fetchAll(PDO::FETCH_ASSOC);
$check($originalLedger === $ledgerBefore
  && $snapshot === $connection->query('SELECT * FROM item_pesanan WHERE pesanan_id = ' . (int) $orderId)->fetch(PDO::FETCH_ASSOC),
  'Past ledger movements and the old order snapshot are unchanged');
$check((int) $connection->query('SELECT varian_produk_id FROM item_keranjang_belanja WHERE id = ' . (int) $cartItemId)
  ->fetchColumn() === (int) $converted[0]['id'], 'Existing active cart items point to the matching size');
$return = ['productId' => (int) $id, 'locationId' => $locationId, 'type' => 'RETUR_LAYAK', 'delta' => 1,
  'referenceType' => 'PESANAN', 'referenceId' => (int) $orderId, 'idempotencyKey' => 'catalog-conversion-return',
  'reason' => 'Retur dari pesanan yang memakai SKU sebelum konversi'];
$stockLedger->record($return);
$check($stockLedger->record($return)['replayed'] && $read($id)['variants'][0]['stock']['balance'] === 9,
  'A return from the old order increases the original size once');
$editedConversion = [...$conversion, 'preservePrimarySku' => false, 'variants' => [
  [...$conversion['variants'][0], 'id' => $converted[0]['id']],
  [...$conversion['variants'][1], 'id' => $converted[1]['id'], 'price' => 95000]
]];
$save($editedConversion);
$check($read($id)['variants'][1]['price'] === 95000, 'Editing a converted product preserves its SKU association');
$reject(static fn () => $save([...$product, 'slug' => 'converted-sku-duplicate']), 'SKU_DUPLICATE');
$reject(static fn () => $save($conversion), 'PRIMARY_SKU_CONVERSION_UNAVAILABLE');

$movements = new RylvaGreen\Domain\Catalog\CatalogStockMovements($connection);
$stockInput = ['productId' => $id, 'variantId' => $converted[0]['id'], 'locationId' => $locationId,
  'type' => 'adjustment', 'quantity' => -2, 'reference' => 'OPNAME-01', 'reason' => 'Selisih stok fisik uji',
  'batch' => '', 'expires' => '', 'idempotencyKey' => 'a11cddce-7046-4b1f-9790-8007a669ce3b'];
$adjusted = $movements->record($admin, $adminSession, $stockInput);
$check($adjusted['balanceAfter'] === 4 && $movements->record($admin, $adminSession, $stockInput)['replayed']
  && $read($id)['stock']['balance'] === 7, 'Small signed stock correction updates the ledger once');
$reject(static fn () => $movements->record($admin, $adminSession, [...$stockInput, 'quantity' => -100,
  'idempotencyKey' => 'a21cddce-7046-4b1f-9790-8007a669ce3b']), 'INSUFFICIENT_STOCK');
$proposalInput = [...$stockInput, 'quantity' => 25, 'idempotencyKey' => 'a31cddce-7046-4b1f-9790-8007a669ce3b'];
$proposal = $movements->record($admin, $adminSession, $proposalInput);
$check($proposal['status'] === 'MENUNGGU_PERSETUJUAN_KEDUA' && $read($id)['stock']['balance'] === 7
  && $movements->record($admin, $adminSession, $proposalInput)['approvalId'] === $proposal['approvalId'], 'Large adjustment is queued idempotently without changing stock');
$queue = $movements->read($owner, $sessionHash, ['workspace' => 'approvals']);
$check($queue['pending'] === 1 && $queue['items'][0]['canDecide'], 'SuperAdmin sees the real pending request');
$decision = ['id' => $proposal['approvalId'], 'approve' => true, 'reason' => 'Periksa stok fisik dan setujui', 'currentPassword' => $fixture['password']];
$reject(static fn () => $movements->decide($admin, $adminSession, $decision), 'ACCESS_DENIED');
$reject(static fn () => $movements->decide($owner, $sessionHash, [...$decision, 'currentPassword' => 'invalid']), 'REAUTHENTICATION_REQUIRED');
$movements->decide($owner, $sessionHash, $decision);
$check($read($id)['stock']['balance'] === 32 && $movements->read($owner, $sessionHash, ['workspace' => 'approvals'])['pending'] === 0,
  'Approval applies the exact adjustment atomically and clears the pending badge');
$reject(static fn () => $movements->decide($owner, $sessionHash, $decision), 'STOCK_APPROVAL_STALE');
$ownProposal = $movements->record($owner, $sessionHash, [...$proposalInput, 'idempotencyKey' => 'a41cddce-7046-4b1f-9790-8007a669ce3b']);
$reject(static fn () => $movements->decide($owner, $sessionHash, [...$decision, 'id' => $ownProposal['approvalId']]), 'SECOND_APPROVER_REQUIRED');
$transfer = [...$stockInput, 'type' => 'transfer', 'quantity' => 2, 'destinationId' => $otherLocationId,
  'idempotencyKey' => 'a51cddce-7046-4b1f-9790-8007a669ce3b'];
$movements->record($admin, $adminSession, $transfer);
$check($movements->record($admin, $adminSession, $transfer)['replayed'] && $read($id)['stock']['balance'] === 32,
  'Transfer records source and destination without changing total stock or duplicating a replay');
$damage = [...$receipt, 'type' => 'damage', 'quantity' => 1, 'idempotencyKey' => 'a61cddce-7046-4b1f-9790-8007a669ce3b'];
$movements->record($admin, $adminSession, $damage);
$check($read($batchProductId)['variants'][1]['stock']['balance'] === 3 && (int) $read($batchProductId)['stockBatches'][0]['quantity'] === 3,
  'Damaged stock reduces the exact SKU and batch');
$batchTransfer = [...$damage, 'type' => 'transfer', 'destinationId' => $otherLocationId,
  'idempotencyKey' => 'a71cddce-7046-4b1f-9790-8007a669ce3b'];
$movements->record($admin, $adminSession, $batchTransfer);
$check($movements->record($admin, $adminSession, $batchTransfer)['replayed'] && count($read($batchProductId)['stockBatches']) === 2
  && $read($batchProductId)['stock']['balance'] === 3 && $stockLedger->verifyIntegrity() === [], 'Batch transfers preserve date, quantity, and ledger counters');
$history = $movements->read($owner, $sessionHash, ['workspace' => 'movements', 'location' => (string) $otherLocationId]);
$check($history['total'] > 0 && $history['items'][0]['type'] === 'TRANSFER_MASUK', 'Stock movement workspace displays persisted filtered history');

$connection->prepare('UPDATE sesi_login SET waktu_dicabut = UTC_TIMESTAMP() WHERE hash_id_sesi = ?')->execute([$sessionHash]);
$reject(static fn () => $service->mutate($owner, $sessionHash, 'save', $product), 'AUTHENTICATION_REQUIRED');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'The complete product audit chain remains valid');
echo json_encode(['passed' => true, 'count' => count($checks), 'checks' => $checks, 'hostingOperations' => 0, 'realProvidersUsed' => false], JSON_THROW_ON_ERROR);
