<?php
declare(strict_types=1);

use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\ProductService;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
set_exception_handler(static function (Throwable $error) use ($fixture): void
{
  $report = ['type' => get_class($error), 'message' => $error instanceof HttpException ? $error->getMessage() : 'Fixture assertion or query failed',
    'locations' => array_map(static fn (array $frame): array => ['file' => basename($frame['file'] ?? ''), 'line' => $frame['line'] ?? 0], $error->getTrace())];
  file_put_contents($fixture['directory'] . '/public-catalog-failure.json', json_encode($report, JSON_THROW_ON_ERROR));
  exit(1);
});
$connection = authFixtureConnection($fixture);
$output = $fixture['directory'] . '/public-catalog-fixture.json';
if (($argv[1] ?? '') === '--hide')
{
  $saved = json_decode(file_get_contents($output), true, 32, JSON_THROW_ON_ERROR);
  $connection->prepare("UPDATE produk SET status_produk = 'NONAKTIF' WHERE id = ?")->execute([$saved['featuredId']]);
  echo '{"updated":true}';
  exit;
}
$seed = json_decode(file_get_contents($fixture['directory'] . '/products-fixture.json'), true, 64, JSON_THROW_ON_ERROR);
$owner = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$readSession = $connection->prepare('SELECT hash_id_sesi FROM sesi_login WHERE akun_pengguna_id = ? AND status_mfa_terverifikasi = 1 LIMIT 1');
$readSession->execute([$owner['id']]);
$sessionHash = $readSession->fetchColumn();
$service = new ProductService($connection, new CatalogMediaStorage($fixture['directory'] . '/catalog-media', $fixture['settings']['sessionSecret']), $fixture['settings']);
$create = static function (int $number, array $extra = []) use ($seed, $service, $owner, $sessionHash): int
{
  $product = [...$seed['input'], 'name' => 'Tanaman Katalog ' . $number, 'sku' => 'PUBLIC-' . $number,
    'slug' => 'tanaman-katalog-' . $number, 'price' => 10000 + $number * 1000,
    'care' => 'Periksa kelembapan media sebelum menyiram.', ...$extra];
  return (int) $service->mutate($owner, $sessionHash, 'save', $product)['id'];
};
$ids = [];
for ($number = 1; $number <= 9; $number++)
{
  $ids[] = $create($number);
}
$hidden = $create(10, ['active' => false, 'name' => 'RAHASIA NONAKTIF']);
$future = $create(11, ['name' => 'RAHASIA TERJADWAL']);
$ended = $create(12, ['name' => 'RAHASIA BERAKHIR']);
$connection->prepare('UPDATE produk SET periode_mulai_tayang = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 DAY) WHERE id = ?')->execute([$future]);
$connection->prepare('UPDATE produk SET periode_akhir_tayang = UTC_TIMESTAMP() WHERE id = ?')->execute([$ended]);
$privatePhoto = (new CatalogMediaStorage($fixture['directory'] . '/catalog-media', $fixture['settings']['sessionSecret']))
  ->upload(file_get_contents($seed['photoFile']), (int) $owner['id']);
$connection->prepare('UPDATE gambar_produk SET kunci_penyimpanan_berkas = ? WHERE produk_id IN (?, ?, ?)')
  ->execute([$privatePhoto['key'], $hidden, $future, $ended]);
$variants = [];
foreach ($seed['options'] as $position => $option)
{
  $variants[] = [...array_intersect_key($seed['input'], array_flip(['unit', 'weight', 'length', 'width', 'height', 'lowStock'])),
    'name' => $option['name'], 'sku' => 'PUBLIC-V-' . $position, 'unit' => $position === 0 ? 'POT' : 'PCS',
    'price' => $position === 0 ? 30000 : 60000,
    'salePrice' => $position === 0 ? null : 40000, 'saleStart' => $position === 0 ? null : gmdate('Y-m-d\TH:i:s\Z', time() - 3600),
    'saleEnd' => $position === 0 ? null : gmdate('Y-m-d\TH:i:s\Z', time() + 3600), 'active' => true,
    'attributes' => [['attributeId' => $seed['attributeId'], 'optionIds' => [$option['id']]]]];
}
$variantProduct = $create(13, ['name' => 'Tanaman Dua Varian', 'hasVariants' => true, 'variants' => $variants,
  'careSections' => [
    ['title' => 'Penyiraman', 'text' => "Periksa kelembapan media sebelum menyiram.\nSiram secukupnya.", 'icon' => 'PENYIRAMAN'],
    ['title' => 'Cahaya', 'text' => 'Tempatkan pada cahaya terang tidak langsung.', 'icon' => 'CAHAYA_MATAHARI'],
  ]]);
$variantRows = $connection->query('SELECT id FROM varian_produk WHERE produk_id = ' . $variantProduct . ' ORDER BY id')->fetchAll(PDO::FETCH_COLUMN);
$connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi) VALUES ('PUBLIC-TEST', 'Lokasi Katalog Uji')");
$locationId = (int) $connection->lastInsertId();
$ledger = new StockLedgerService($connection);
foreach ([[$ids[0], null, 8], [$variantProduct, $variantRows[0], 3], [$variantProduct, $variantRows[1], 7]] as [$productId, $variantId, $quantity])
{
  $ledger->record(['productId' => $productId, 'variantId' => $variantId, 'locationId' => $locationId, 'type' => 'BARANG_MASUK',
    'delta' => $quantity, 'referenceType' => 'PENERIMAAN', 'idempotencyKey' => 'public-' . $productId . '-' . ($variantId ?? 0),
    'actorId' => (int) $owner['id'], 'reason' => 'Persiapan stok katalog uji']);
}
$connection->prepare('UPDATE produk SET jumlah_unit_terjual = 20 WHERE id = ?')->execute([$variantProduct]);
$saved = ['featuredId' => $variantProduct, 'plainId' => $ids[0], 'variantIds' => $variantRows,
  'attributeId' => $seed['attributeId'], 'options' => $seed['options'], 'categoryId' => $seed['input']['primaryCategory'],
  'hiddenId' => $hidden, 'futureId' => $future, 'endedId' => $ended, 'privatePhotoKey' => $privatePhoto['key']];
file_put_contents($output, json_encode($saved, JSON_THROW_ON_ERROR));
if (($argv[1] ?? '') === '--seed')
{
  echo '{"seeded":true}';
  exit;
}
$repository = new PublicCatalogRepository($connection);
$checks = [];
$check = static function (bool $passed, string $label) use (&$checks): void
{
  if (!$passed)
  {
    throw new RuntimeException($label);
  }
  $checks[] = $label;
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
$initialAudit = $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn();
$first = $repository->read([]);
$check($first['total'] === 10 && count($first['products']) === 6 && $first['hasMore'], 'Public list is paginated and hides inactive, future and ended products');
$check($first['products'][0]['productId'] === (string) $variantProduct && $first['products'][0]['price'] === 30000, 'Featured sort uses recorded sales and the cheapest active SKU');
$check(!str_contains(json_encode($first), 'RAHASIA'), 'Hidden product names never appear in the public projection');
$second = $repository->read(['page' => '2']);
$check(count($second['products']) === 4 && !$second['hasMore'] && array_intersect(array_column($first['products'], 'productId'), array_column($second['products'], 'productId')) === [], 'Second page has no duplicate products');
$check($repository->read(['page' => '100'])['products'] === [], 'An out-of-range page is empty rather than replaying the last page');
$check($repository->read(['q' => '%'])['total'] === 0, 'Search escapes literal SQL wildcard characters');
$check($repository->read(['q' => 'PUBLIC-V-1'])['total'] === 1, 'Search finds actual active variant SKU');
$check($repository->read(['domain' => 'TANAMAN_HIAS'])['total'] === 10,
  'A category group includes its real active category products');
$check($repository->read(['domain' => 'MEDIA_TANAM'])['total'] === 0,
  'An empty category group does not expose unrelated products');
$reject(static fn () => $repository->read(['domain' => 'invalid']), 'VALIDATION_FAILED');
$reject(static fn () => $repository->read(['domain' => []]), 'VALIDATION_FAILED');
$check($repository->read(['ids' => (string) $ids[0]])['total'] === 1,
  'Guest Wishlist reads only the requested public product identities');
$check($repository->read(['ids' => ''])['total'] === 0,
  'An empty Wishlist does not fall back to all products');
$check($repository->read(['ids' => (string) $hidden])['total'] === 0,
  'Wishlist cannot reveal a product that is no longer public');
$reject(static fn () => $repository->read(['ids' => '1 OR 1=1']), 'VALIDATION_FAILED');
$check($repository->read(['collection' => 'new'])['products'][0]['productId'] === (string) $variantProduct,
  'New collection defaults to newest first');
$check($repository->read(['collection' => 'new', 'sort' => 'price_asc'])['products'][0]['productId'] === (string) $ids[0],
  'New collection respects an explicit price sort');
$offers = $repository->read(['collection' => 'offers']);
$check($offers['total'] === 1 && $offers['products'][0]['price'] === 40000 && $offers['products'][0]['basePrice'] === 60000, 'Promo cards display the matching discounted SKU');
$check($repository->read(['minPrice' => '50000', 'discount' => '20'])['total'] === 0, 'Price and discount filters must match the same SKU');
$check($repository->read(['available' => '1'])['total'] === 2, 'Availability includes stocked products and active SKUs only');
$connection->exec("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, snapshot_alamat_pengiriman,
  kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  SELECT 'PUBLIC-RESERVE', id, '{}', 'MOCK', 'MOCK', 1000, 0, 1000 FROM akun_pengguna WHERE peran = 'CUSTOMER' LIMIT 1");
$orderId = (int) $connection->lastInsertId();
$reserve = $connection->prepare("INSERT INTO reservasi_stok_pesanan (pesanan_id, produk_id, varian_produk_id, lokasi_stok_id,
  metode_pembayaran, kuantitas_direservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, ?, ?, 'QRIS', ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE))");
$reserve->execute([$orderId, $variantProduct, $variantRows[0], $locationId, 3, 'public-reserve-1']);
$reserve->execute([$orderId, $variantProduct, $variantRows[1], $locationId, 2, 'public-reserve-2']);
$detail = $repository->read([], 'tanaman-katalog-13')['product'];
$check(count($detail['variants']) === 2 && $detail['variants'][1]['price'] === 40000, 'Detail exposes real active variants and current discount prices');
$check($detail['variants'][0]['stock'] === 0 && $detail['variants'][1]['stock'] === 5, 'Available SKU stock subtracts its own live reservations, not the parent aggregate');
$check($repository->read(['available' => '1', 'maxPrice' => '35000'])['total'] === 1,
  'A reserved cheap SKU cannot pass availability using a different expensive SKU');
$connection->exec("UPDATE reservasi_stok_pesanan SET waktu_kedaluwarsa = UTC_TIMESTAMP() WHERE kunci_idempotensi = 'public-reserve-1'");
$check($repository->read([], 'tanaman-katalog-13')['product']['variants'][0]['stock'] === 3, 'Expired reservations stop reducing public availability');
$check(str_contains($detail['care'][0]['text'], 'kelembapan') && str_starts_with($detail['gallery'][0]['src'], '/catalog/image?key='), 'Care and photos come from the same persisted product');
$check(array_column($detail['care'], 'icon') === ['water', 'sun'] && array_column($detail['care'], 'open') === [true, false]
  && str_contains($detail['care'][0]['text'], "\n"), 'Structured care keeps its order, icons, paragraphs and open state');
$legacy = $repository->read([], 'tanaman-katalog-1')['product']['care'];
$check(count($legacy) === 1 && str_contains($legacy[0]['text'], 'kelembapan'), 'Existing care text is still readable as one section');
$check(!isset($detail['version'], $detail['history'], $detail['unpaidOrders']) && !str_contains(json_encode($detail), 'dibuat_oleh'), 'Public responses omit staff revisions, audit and account fields');
$check($detail['purchasable'] === false && $first['commerceAvailable'] === false && !$first['preview'], 'Live catalog explicitly reports unavailable commerce without pretending to be demo data');
$option = $seed['options'][1]['id'];
$filtered = $repository->read(['attributes' => [$seed['attributeId'] => (string) $option]]);
$check($filtered['total'] === 1 && $filtered['products'][0]['variantId'] === (string) $variantRows[1], 'Attribute filters target the same commercial variant');
$connection->prepare('INSERT INTO nilai_atribut_produk (produk_id, atribut_produk_id, pilihan_atribut_produk_id) VALUES (?, ?, ?)')
  ->execute([$ids[0], $seed['attributeId'], $option]);
$check($repository->read(['attributes' => [$seed['attributeId'] => (string) $option]])['total'] === 2,
  'An attribute permitted as a SKU differentiator can also filter descriptive product values');
$connection->prepare('DELETE FROM nilai_atribut_produk WHERE produk_id = ?')->execute([$ids[0]]);
$connection->exec("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain)
  VALUES ('PUBLIC-SECONDARY', 'Kategori Sekunder Uji', 'sekunder-uji', 'TANAMAN_HIAS')");
$secondaryId = (int) $connection->lastInsertId();
$connection->prepare('INSERT INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')->execute([$ids[0], $secondaryId]);
$check($repository->read(['category' => 'sekunder-uji'])['total'] === 1, 'Secondary category membership is included in public filtering');
$connection->prepare("UPDATE kategori_produk SET status_aktif = 'NONAKTIF' WHERE id = ?")->execute([$secondaryId]);
$check(!in_array('sekunder-uji', array_column($repository->read([])['metadata']['categories'], 'slug'), true), 'Inactive category definitions do not appear in public navigation');
$reject(static fn () => $repository->read(['attributes' => ['999999' => '1']]), 'VALIDATION_FAILED');
foreach (['tanaman-katalog-10', 'tanaman-katalog-11', 'tanaman-katalog-12', '../secret'] as $slug)
{
  $reject(static fn () => $repository->read([], $slug), 'PRODUCT_NOT_FOUND');
}
foreach ([['limit' => '1000'], ['sort' => 'p.id;DROP TABLE produk'], ['available' => []], ['q' => []],
  ['minPrice' => '1.25'], ['minPrice' => '20', 'maxPrice' => '10'], ['role' => 'SUPERADMIN'], ['attributes' => ['1' => []]]] as $query)
{
  $reject(static fn () => $repository->read($query), 'VALIDATION_FAILED');
}
$reject(static fn () => $repository->read(['category' => 'not-a-category']), 'CATEGORY_NOT_FOUND');
$connection->prepare('UPDATE varian_produk SET waktu_selesai_diskon = UTC_TIMESTAMP() WHERE id = ?')->execute([$variantRows[1]]);
$check($repository->read(['collection' => 'offers'])['total'] === 0, 'A discount ends at its UTC end boundary');
$connection->prepare("UPDATE varian_produk SET status_varian = 'NONAKTIF' WHERE id = ?")->execute([$variantRows[0]]);
$updated = $repository->read([], 'tanaman-katalog-13')['product'];
$check(count($updated['variants']) === 1 && $updated['price'] === 60000, 'Inactive cheap SKUs cannot lower the public price');
$connection->prepare("UPDATE produk SET status_produk = 'NONAKTIF' WHERE id = ?")->execute([$variantProduct]);
$reject(static fn () => $repository->read([], 'tanaman-katalog-13'), 'PRODUCT_NOT_FOUND');
$check($connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn() === $initialAudit && $ledger->verifyIntegrity() === [], 'Public reads do not write audit, stock or reservations');
$check(!$connection->inTransaction(), 'Read failures always close their snapshot transaction');
echo json_encode(['passed' => true, 'count' => count($checks), 'checks' => $checks], JSON_THROW_ON_ERROR);
