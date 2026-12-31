<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Catalog\ProductRepository;
use RylvaGreen\Domain\Catalog\PublicCatalogRepository;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Stock\Services\FefoBatchAllocatorService;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

require __DIR__ . '/../fixtures/auth-runtime.php';
require __DIR__ . '/../fixtures/midtrans-sandbox.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$checks = [];
$assert = static function (bool $cond, string $label) use (&$checks): void
{
  if (!$cond)
  {
    throw new RuntimeException('FEFO_ASSERT_FAILED: ' . $label);
  }
  $checks[] = $label;
};

$runId = bin2hex(random_bytes(5));
$owner = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$adminId = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetchColumn();
$assert($owner > 0 && $adminId > 0, 'Akun customer & superadmin fixture tersedia');

// Siapkan alamat utama pelanggan
$addresses = new CustomerAddressService($db);
$existingAddr = $addresses->list($owner);
if ($existingAddr === [])
{
  $ver = (int) $db->query('SELECT versi_profil FROM akun_pengguna WHERE id = ' . $owner)->fetchColumn();
  $addresses->mutate($owner, 'address', [
    'label' => 'Rumah Uji FEFO',
    'recipient' => 'Pelanggan FEFO',
    'street' => 'Jl. Botani No. 7',
    'village' => 'Gadobangkong',
    'district' => 'Ngamprah',
    'city' => 'Bandung Barat',
    'province' => 'Jawa Barat',
    'postcode' => '40526',
    'recipientPhone' => '081234567890',
    'primary' => true,
    'expectedVersion' => $ver,
  ]);
  $existingAddr = $addresses->list($owner);
}
$addressId = (int) $existingAddr[0]['id'];

// Siapkan kategori, lokasi stok, dan produk wajib batch (pupuk/nutrisi)
$db->exec("INSERT IGNORE INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-FEFO', 'Pupuk FEFO Uji', 'pupuk-fefo-uji', 'PUPUK_DAN_PERAWATAN', 'AKTIF')");
$catId = (int) $db->query("SELECT id FROM kategori_produk WHERE slug_kategori = 'pupuk-fefo-uji'")->fetchColumn();

$db->exec("INSERT IGNORE INTO lokasi_stok (kode_lokasi, nama_lokasi, status_lokasi_default_jual, status_aktif)
  VALUES ('LOK-FEFO', 'Gudang FEFO Uji', 1, 'AKTIF')");
$locId = (int) $db->query("SELECT id FROM lokasi_stok WHERE kode_lokasi = 'LOK-FEFO'")->fetchColumn();

$skuCode = 'FEFO-NUT-' . strtoupper($runId);
$stmt = $db->prepare("INSERT INTO produk
  (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, memiliki_varian, wajib_pencatatan_batch,
   satuan_jual, deskripsi_produk, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter, status_produk)
  VALUES (?, 'Pupuk Cair FEFO Uji', ?, ?, 'PRODUK_STANDAR', 0, 1, 'PAK',
    'Pupuk cair nutrisi tanaman wajib pelacakan batch FEFO.', 25000, 250, 80, 80, 160, 'AKTIF')");
$stmt->execute([$skuCode, 'pupuk-cair-fefo-' . $runId, $catId]);
$productId = (int) $db->lastInsertId();
$db->prepare('INSERT IGNORE INTO relasi_produk_kategori (produk_id, kategori_produk_id) VALUES (?, ?)')
  ->execute([$productId, $catId]);

// Buat 3 batch: 1 kedaluwarsa (qty 5), 1 paling dekat +30 hari (qty 2), 1 lebih lama +90 hari (qty 4)
$expiredDate = gmdate('Y-m-d', time() - 86400 * 2);
$nearDate = gmdate('Y-m-d', time() + 86400 * 30);
$farDate = gmdate('Y-m-d', time() + 86400 * 90);

$insertBatch = $db->prepare("INSERT INTO batch_persediaan
  (produk_id, varian_produk_id, lokasi_stok_id, nomor_kode_batch, tanggal_kedaluwarsa, jumlah_awal_batch, jumlah_tersisa_batch, status_batch)
  VALUES (?, NULL, ?, ?, ?, ?, 0, 'AKTIF')");
$insertBatch->execute([$productId, $locId, 'BATCH-EXP-' . $runId, $expiredDate, 5]);
$batchExpId = (int) $db->lastInsertId();
$insertBatch->execute([$productId, $locId, 'BATCH-NEAR-' . $runId, $nearDate, 2]);
$batchNearId = (int) $db->lastInsertId();
$insertBatch->execute([$productId, $locId, 'BATCH-FAR-' . $runId, $farDate, 4]);
$batchFarId = (int) $db->lastInsertId();

$ledger = new StockLedgerService($db);
foreach ([[$batchExpId, 5, 'exp'], [$batchNearId, 2, 'near'], [$batchFarId, 4, 'far']] as [$bId, $qty, $tag])
{
  $ledger->record([
    'productId' => $productId,
    'variantId' => null,
    'locationId' => $locId,
    'batchId' => $bId,
    'type' => 'BARANG_MASUK',
    'delta' => $qty,
    'referenceType' => 'PENERIMAAN_BARANG',
    'idempotencyKey' => 'fefo-in-' . $runId . '-' . $tag,
    'actorId' => $adminId,
    'reason' => 'Stok awal uji FEFO ' . $tag,
  ]);
}

$allocator = new FefoBatchAllocatorService($db);
$assert($allocator->saleableAvailable($productId, null, $locId) === 6,
  'saleableAvailable mengabaikan batch kedaluwarsa (5) dan hanya menghitung batch layak jual (2 + 4 = 6)');

// Matikan live RajaOngkir agar memakai tarif simulasi deterministik pada uji ini
putenv('SHIPPING_RATES_ENABLED=false');
$catalog = new PublicCatalogRepository($db);
$slug = 'pupuk-cair-fefo-' . $runId;
$listCheck = $catalog->read(['q' => $skuCode]);
$detailCheck = $catalog->read([], $slug)['product'];
$assert(count($listCheck['products']) === 1 && (int) $listCheck['products'][0]['availableStock'] === 6,
  'PublicCatalogRepository::read menyinkronkan stok katalog (6) dengan batch layak jual, bukan 11');
$assert((int) $detailCheck['variants'][0]['stock'] === 6,
  'PublicCatalogRepository::detail menyinkronkan stok detail produk (6) dengan batch layak jual');

$cart = new CartService($db);
$checkout = new CheckoutService($db, $fixture['settings']['sessionSecret'], '2026-12-31', 'testing', 'sandbox');
$gateway = checkoutFixtureGateway($fixture['directory'], 'sandbox');
$payments = new PaymentConfirmationAlgorithm($db, $gateway);
$aftercare = new OrderAftercare($db, $gateway);

// 1. Checkout online qty = 3 -> wajib memecah lintas batch secara FEFO (2 dari NEAR + 1 dari FAR)
$lineId = $productId . '-0';
$cartState = $cart->change($owner, [
  'mode' => 'account',
  'operation' => 'add',
  'revision' => $cart->read($owner)['revision'],
  'productId' => $productId,
  'variantId' => null,
  'quantity' => 3,
]);
$quoteReq = [
  'revision' => $cartState['revision'],
  'items' => [['lineId' => $lineId, 'quantity' => 3]],
  'addressId' => $addressId,
  'date' => '',
  'slot' => '',
  'serviceId' => 'REGULER-UJI',
  'method' => 'qris',
  'gift' => [],
];
$quote = $checkout->quote($owner, $quoteReq);
$assert($quote['total'] !== null && $quote['signature'] !== null,
  'CheckoutService::quote berhasil untuk SKU wajib batch (tidak lagi 422 CHECKOUT_BATCH_REQUIRED)');

$order = $checkout->place($owner, [
  'checkout' => $quoteReq,
  'signature' => $quote['signature'],
  'expires' => $quote['expires'],
  'consent' => true,
], '11112222-3333-4444-5555-' . str_pad($runId, 12, '0'));
$orderId = (int) $order['orderId'];
$assert($orderId > 0, 'Pesanan online SKU wajib batch berhasil dibuat');
$assert($allocator->saleableAvailable($productId, null, $locId) === 3,
  'Reservasi aktif mengurangi stok batch layak jual dari 6 menjadi 3');

// Simulasikan pembayaran Midtrans Sandbox lunas -> komit multi-batch FEFO!
$payments->initialize($owner, $orderId);
$ref = VendorPaymentGatewayAdapter::reference($order['orderNo'], PaymentConfirmationAlgorithm::key($order['orderNo']));
$provFile = $fixture['directory'] . '/provider-' . $ref . '.json';
$prov = json_decode((string) file_get_contents($provFile), true, 32, JSON_THROW_ON_ERROR);
$prov['status_code'] = '200';
$prov['transaction_status'] = 'settlement';
$prov['settlement_time'] = gmdate('Y-m-d H:i:s', time() + 7 * 3600);
$prov['signature_key'] = hash('sha512', $prov['order_id'] . $prov['status_code'] . $prov['gross_amount'] . 'fixture-checkout-signature');
file_put_contents($provFile, json_encode($prov, JSON_THROW_ON_ERROR));
$payments->notify(json_encode($prov, JSON_THROW_ON_ERROR), [], '127.0.0.1');

$batchRemaining = static function (int $id) use ($db): array
{
  $r = $db->query('SELECT jumlah_tersisa_batch, status_batch FROM batch_persediaan WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
  return [(int) $r['jumlah_tersisa_batch'], (string) $r['status_batch']];
};

$assert($batchRemaining($batchNearId) === [0, 'HABIS'], 'FEFO menghabiskan batch paling dekat kedaluwarsa (2 -> 0 HABIS)');
$assert($batchRemaining($batchFarId) === [3, 'AKTIF'], 'FEFO mengambil sisa 1 unit dari batch kedua (4 -> 3 AKTIF)');
$assert($batchRemaining($batchExpId) === [5, 'AKTIF'], 'Batch kedaluwarsa sama sekali tidak disentuh (tetap 5)');
$resStatus = (string) $db->query('SELECT status_reservasi FROM reservasi_stok_pesanan WHERE pesanan_id = ' . $orderId)->fetchColumn();
$assert($resStatus === 'COMMITTED', 'Reservasi ditandai COMMITTED setelah komit multi-batch');
$assert($ledger->verifyIntegrity($productId) === [], 'Integritas buku besar stok bersih 0 masalah pasca komit multi-batch');

// 2. Uji COD single-batch qty = 1 -> mengurangi batch kedua (3 -> 2)
$cartState2 = $cart->change($owner, [
  'mode' => 'account',
  'operation' => 'add',
  'revision' => $cart->read($owner)['revision'],
  'productId' => $productId,
  'variantId' => null,
  'quantity' => 1,
]);
$codReq = [
  'revision' => $cartState2['revision'],
  'items' => [['lineId' => $lineId, 'quantity' => 1]],
  'addressId' => $addressId,
  'date' => '',
  'slot' => '',
  'serviceId' => 'REGULER-UJI',
  'method' => 'cod',
  'gift' => [],
];
$codQuote = $checkout->quote($owner, $codReq);
$codOrder = $checkout->place($owner, [
  'checkout' => $codReq,
  'signature' => $codQuote['signature'],
  'expires' => $codQuote['expires'],
  'consent' => true,
], '22223333-4444-5555-6666-' . str_pad($runId, 12, '0'));
$assert((int) $codOrder['orderId'] > 0 && $batchRemaining($batchFarId) === [2, 'AKTIF'],
  'Checkout COD SKU wajib batch mengambil FEFO dari batch tersisa (3 -> 2)');
$assert($ledger->verifyIntegrity($productId) === [], 'Integritas buku besar stok bersih 0 masalah pasca COD batch');

// 3. Uji konsistensi stok batch di Katalog, Detail Produk, Keranjang, dan Checkout saat sisa layak jual = 2 (meski 5 kedaluwarsa masih ada)
$detailAfterCod = $catalog->read([], $slug)['product'];
$assert((int) $detailAfterCod['variants'][0]['stock'] === 2,
  'Setelah FEFO & COD, detail produk langsung menyinkronkan stok layak jual menjadi 2');

$cartRejected = false;
try
{
  $cart->change($owner, [
    'mode' => 'account',
    'operation' => 'add',
    'revision' => $cart->read($owner)['revision'],
    'productId' => $productId,
    'variantId' => null,
    'quantity' => 4,
  ]);
}
catch (HttpException $error)
{
  $cartRejected = $error->status === 422 && $error->errorCode === 'CART_STOCK';
}
$assert($cartRejected, 'CartService::change menolak penambahan qty 4 karena stok batch layak jual hanya 2');

// Simulasikan item sudah lebih dulu berada di keranjang (qty 4) lalu batchnya menyusut/kedaluwarsa
$cartState3 = $cart->change($owner, [
  'mode' => 'account',
  'operation' => 'add',
  'revision' => $cart->read($owner)['revision'],
  'productId' => $productId,
  'variantId' => null,
  'quantity' => 2,
]);
$cartIdActive = (int) $db->query("SELECT id FROM keranjang WHERE akun_pengguna_id = {$owner} AND status_keranjang = 'AKTIF' ORDER BY id DESC LIMIT 1")->fetchColumn();
$db->prepare('UPDATE item_keranjang_belanja SET kuantitas = 4 WHERE keranjang_id = ? AND produk_id = ?')->execute([$cartIdActive, $productId]);
$cartShortSnap = $cart->read($owner);
$shortItem = array_values(array_filter($cartShortSnap['items'], static fn (array $i): bool => $i['lineId'] === $lineId))[0] ?? null;
$assert($shortItem !== null && (int) $shortItem['availableStock'] === 2 && $shortItem['selected'] === false
  && str_contains((string) ($shortItem['stockIssue']['reason'] ?? ''), 'Stok batch layak jual tersisa 2'),
  'CartService::read menandai item keranjang stok batch kurang (availableStock=2, selected=false, stockIssue jelas)');

$rejectedExpired = false;
$shortageDetails = [];
try
{
  $checkout->quote($owner, [
    'revision' => $cartShortSnap['revision'],
    'items' => [['lineId' => $lineId, 'quantity' => 4]],
    'addressId' => $addressId,
    'date' => '',
    'slot' => '',
    'serviceId' => 'REGULER-UJI',
    'method' => 'qris',
    'gift' => [],
  ]);
}
catch (HttpException $error)
{
  $rejectedExpired = $error->status === 409;
  $shortageDetails = $error->details['unavailableItems'] ?? [];
}
$assert($rejectedExpired, 'Checkout menolak pesanan yang akan mengonsumsi stok batch kedaluwarsa (409)');
$assert(is_array($shortageDetails) && count($shortageDetails) === 1
  && ($shortageDetails[0]['lineId'] ?? '') === $lineId
  && (int) ($shortageDetails[0]['available'] ?? -1) === 2
  && str_contains((string) ($shortageDetails[0]['reason'] ?? ''), 'Stok batch layak jual'),
  'Error stok kurang menyertakan unavailableItems dengan lineId, sisa stok layak jual (2), dan alasan batch agar ditandai abu-abu');

// Simulasikan seluruh batch yang tersisa ikut kedaluwarsa -> Katalog, Detail, dan Keranjang serempak menampilkan 0 / Stok habis
$db->prepare('UPDATE batch_persediaan SET tanggal_kedaluwarsa = ? WHERE id = ?')->execute([$expiredDate, $batchFarId]);
$zeroList = $catalog->read(['q' => $skuCode])['products'][0] ?? null;
$zeroDetail = $catalog->read([], $slug)['product'];
$zeroCartItem = array_values(array_filter($cart->read($owner)['items'], static fn (array $i): bool => $i['lineId'] === $lineId))[0] ?? null;
$assert($zeroList !== null && (int) $zeroList['availableStock'] === 0 && $zeroList['stockLabel'] === 'Stok habis',
  'Ketika seluruh batch kedaluwarsa, Katalog langsung menampilkan availableStock=0 dan Stok habis');
$assert((int) $zeroDetail['variants'][0]['stock'] === 0,
  'Ketika seluruh batch kedaluwarsa, Detail Produk langsung menampilkan stock=0');
$assert($zeroCartItem !== null && (int) $zeroCartItem['availableStock'] === 0 && $zeroCartItem['selected'] === false
  && str_contains((string) ($zeroCartItem['stockIssue']['reason'] ?? ''), 'Stok batch layak jual habis atau kedaluwarsa'),
  'Ketika seluruh batch kedaluwarsa, Keranjang menampilkan availableStock=0 dan alasan kedaluwarsa untuk penandaan abu-abu');

// Verifikasi panel Admin (/staf/produk): batch kedaluwarsa dihitung habis (0) & membawa tanggal kedaluwarsa + info batch lengkap
$staffRepo = new ProductRepository($db);
$staffListZero = $staffRepo->listing(['q' => $skuCode]);
$staffRowZero = $staffListZero['items'][0] ?? null;
$assert($staffRowZero !== null
  && (int) $staffRowZero['available'] === 0
  && (int) $staffRowZero['emptyCount'] === 1
  && (int) $staffRowZero['expiredEmptyCount'] === 1
  && (int) $staffRowZero['expiredBatchTotal'] === 7
  && $staffRowZero['latestExpiredDate'] === $expiredDate
  && (int) $staffRowZero['skus'][0]['available'] === 0
  && (int) $staffRowZero['skus'][0]['expiredBatchQty'] === 7,
  'Panel Admin (/staf/produk) menghitung produk batch kedaluwarsa sebagai habis (0) dan menandai alasan kedaluwarsa + tanggalnya');
$staffDetailZero = $staffRepo->detail($productId);
$assert(count($staffDetailZero['stockBatches']) >= 2
  && isset($staffDetailZero['stockBatches'][0]['locationName'], $staffDetailZero['stockBatches'][0]['isExpired']),
  'Detail produk Admin menyertakan daftar stockBatches lengkap dengan locationName dan isExpired');

// Kembalikan tanggal batchFar agar uji restock pembatalan di bawah berjalan bersih
$db->prepare('UPDATE batch_persediaan SET tanggal_kedaluwarsa = ? WHERE id = ?')->execute([$farDate, $batchFarId]);
$staffListPartial = $staffRepo->listing(['q' => $skuCode])['items'][0] ?? null;
$assert($staffListPartial !== null
  && (int) $staffListPartial['available'] === 2
  && (int) $staffListPartial['expiredBatchTotal'] === 5
  && $staffListPartial['nearestExpiryDate'] === $farDate
  && $staffListPartial['latestExpiredDate'] === $expiredDate,
  'Panel Admin menampilkan sisa layak jual (2), tanggal kedaluwarsa terdekat, serta sisa unit kedaluwarsa (5) secara bersamaan');

// 4. Uji pembatalan & restock pesanan multi-batch via OrderAftercare -> mengembalikan ke masing-masing batch asal!
$orderVersion = (int) $db->query('SELECT versi_kunci_optimis FROM pesanan WHERE id = ' . $orderId)->fetchColumn();
$aftercare->act(['id' => $owner, 'peran' => 'CUSTOMER'], [
  'order' => (string) $orderId,
  'version' => $orderVersion,
  'action' => 'cancel',
  'reason' => 'Uji batal restock multi-batch FEFO',
]);
$assert($batchRemaining($batchNearId) === [2, 'AKTIF'], 'Restock pembatalan memulihkan 2 unit kembali ke Batch NEAR (HABIS -> AKTIF)');
$assert($batchRemaining($batchFarId) === [3, 'AKTIF'], 'Restock pembatalan memulihkan 1 unit kembali ke Batch FAR (2 -> 3)');
$assert($ledger->verifyIntegrity($productId) === [], 'Integritas buku besar stok tetap bersih 0 masalah pasca restock multi-batch');

echo json_encode([
  'passed' => true,
  'checksCount' => count($checks),
  'checks' => $checks,
], JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR) . PHP_EOL;
