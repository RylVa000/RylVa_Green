<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetProduction;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;
use RylvaGreen\Domain\Catalog\CatalogStockMovements;
use RylvaGreen\Domain\Notifications\MaterialStockAlerts;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryService;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new MaterialInventoryService($connection);
$accounts = array_column($connection->query('SELECT * FROM akun_pengguna')->fetchAll(PDO::FETCH_ASSOC), null, 'peran');
$owner = $accounts['SUPERADMIN'];
$admin = $accounts['ADMIN'];
$makeSession = static function (array $account) use ($connection): string
{
  $hash = hash('sha256', random_bytes(32));
  $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal,
    prefiks_ip_terakhir, hash_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa)
    VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0', ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
    ->execute([$hash, $account['id'], bin2hex(random_bytes(32)), hash('sha256', 'Fixture')]);
  return $hash;
};
$ownerSession = $makeSession($owner);
$adminSession = $makeSession($admin);
$checks = 0;
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks++;
};
$reject = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Expected ' . $code . ', received ' . $error->errorCode);
    return;
  }
  throw new RuntimeException('Expected ' . $code);
};
$insert = static function (string $sql, array $values = []) use ($connection): int
{
  $connection->prepare($sql)->execute($values);
  return (int) $connection->lastInsertId();
};
$snapshot = static fn (): array => $service->read($owner, $ownerSession);
$mutate = static fn (string $action, array $input): array => $service->mutate($admin, $adminSession, $action, $input);
$asOwner = static fn (string $action, array $input): array => $service->mutate($owner, $ownerSession, $action, $input);
$material = static fn (string $id): array => array_column($snapshot()['materials'], null, 'id')[$id];
$uuid = static fn (int $number): string => sprintf('%08x-7046-4b1f-9790-8007a669ce3b', $number);

$input = ['name' => 'Mawar uji buket', 'code' => '', 'category' => 'flowers', 'unit' => 'batang', 'minimum' => 2,
  'cost' => 3500, 'durability' => 'SEGAR_MUDAH_LAYU', 'shelfLife' => 7, 'active' => true, 'batchTracked' => true,
  'packaging' => [], 'storage' => 'Simpan di tempat dingin.', 'notes' => '', 'reason' => 'Buat bahan produksi pengujian'];
$id = $mutate('save', $input)['id'];
$check(str_starts_with($material($id)['code'], 'BHN'), 'Automatic material code.');
$location = $insert("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, status_aktif) VALUES ('BUKET-UJI-1','Studio Uji','AKTIF')");
$expires = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->modify('+5 days')->format('Y-m-d');
$base = ['materialId' => $id, 'locationId' => $location, 'type' => 'receipt', 'quantity' => 3, 'unit' => 'batang',
  'batchId' => 'LOT-A', 'expires' => $expires, 'reference' => 'DOK-001', 'reason' => 'Penerimaan bahan pengujian', 'idempotencyKey' => $uuid(1)];
$mutate('movement', $base);
$mutate('movement', [...$base, 'quantity' => 10, 'batchId' => 'LOT-B', 'idempotencyKey' => $uuid(2),
  'expires' => (new DateTimeImmutable($expires))->modify('+1 day')->format('Y-m-d')]);
$category = $insert("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain)
  VALUES ('BUKET-UJI','Buket Uji','buket-uji','FLORIST_DAN_BUKET')");
$product = $insert("INSERT INTO produk (sku,nama_produk,slug_produk,kategori_utama_id,jenis_produk,satuan_jual,deskripsi_produk,
  harga_dasar_rupiah,berat_gram,panjang_milimeter,lebar_milimeter,tinggi_milimeter)
  VALUES ('BUKET-UJI','Buket Uji','buket-uji-produk',?,'BUKET_KUSTOM','BUKET','Buket uji',20000,200,150,150,150)", [$category]);
$production = new BouquetProduction($connection);
$recipe = ['productId' => (string) $product, 'name' => 'Buket Uji', 'productCode' => 'RESEP-UJI', 'variant' => 'Reguler', 'price' => 20000,
  'active' => true, 'version' => 0, 'base' => [['materialId' => $id, 'units' => 100]],
  'groups' => [['id' => 'flowers', 'name' => 'Bunga', 'minimum' => 1, 'maximum' => 1,
    'options' => [['id' => 'rose', 'name' => 'Mawar', 'price' => 10000, 'active' => true, 'incompatible' => '',
      'ingredients' => [['materialId' => $id, 'units' => 100]]]]]], 'changeReason' => 'Konfigurasi buket uji'];
$recipeId = $production->mutate($admin, $adminSession, 'save', $recipe)['id'];
$resolved = $production->read($admin, $adminSession);
$check(count($resolved['recipes']) === 1 && $resolved['recipes'][0]['id'] === $recipeId && !$resolved['jobs'], 'Recipe and empty real queue.');
$customerAccount = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'CUSTOMER' AND status_akun = 'AKTIF' ORDER BY id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$customer = (int) $customerAccount['id'];
$cart = new CartService($connection);
$orders = new BouquetOrders($connection);
$draft = ['productId' => $recipeId, 'quantity' => 2, 'selections' => ['rose' => 1], 'label' => '', 'theme' => '', 'message' => '', 'sender' => '', 'note' => 'Uji florist'];
$quote = $orders->quote($draft);
$check($quote['unitPrice'] === 30000 && $quote['needs'][(int) $id] === 200, 'Server price and per-bouquet materials.');
$save = ['draft' => $draft, 'revision' => $cart->read($customer)['revision'], 'lineId' => null, 'idempotencyKey' => $uuid(3),
  'unitPrice' => $quote['unitPrice'], 'version' => $quote['version']];
$result = $cart->saveBouquet($customer, $save)['cart'];
$line = array_values(array_filter($result['items'], fn (array $item): bool => isset($item['configurationRef'])))[0];
$check($line['quantity'] === 2 && $cart->saveBouquet($customer, $save)['cart']['revision'] === $result['revision'], 'Cart persistence and idempotent retry.');
$check($line['price'] === 30000 && $line['basePrice'] === 30000 && $line['configurationBasePrice'] === 20000,
  'Cart price includes choices without an invalid discount comparison.');
$check(str_contains(implode(' ', $line['configuration']), 'Bahan dasar (tetap): Mawar uji buket'), 'Fixed ingredients visible in cart.');
$addresses = new CustomerAddressService($connection);
$addresses->mutate($customer, 'address', ['label' => 'Uji buket', 'recipient' => 'Penerima Fixture', 'street' => 'Jalan Contoh Nomor 1',
  'village' => 'Kelurahan Uji', 'district' => 'Kecamatan Uji', 'city' => 'Bandung', 'province' => 'Jawa Barat', 'postcode' => '40584',
  'recipientPhone' => '081234567890', 'primary' => true, 'expectedVersion' => (int) $customerAccount['versi_profil']]);
$address = $addresses->list($customer)[0]['id'];
putenv('SHIPPING_RATES_ENABLED=false');
$checkout = new CheckoutService($connection, $fixture['settings']['sessionSecret'], 'fixture', 'testing', 'sandbox');
$request = ['revision' => $result['revision'], 'items' => [['lineId' => $line['lineId'], 'quantity' => 2]], 'addressId' => $address,
  'date' => '', 'slot' => '', 'serviceId' => 'REGULER-UJI', 'method' => 'cod', 'gift' => []];
$checkoutQuote = $checkout->quote($customer, $request);
$check($checkoutQuote['signature'] !== null, 'Checkout quote for bouquet.');
$check($checkoutQuote['items'][0]['price'] === 30000 && $checkoutQuote['items'][0]['basePrice'] === 30000,
  'Checkout uses the full configured price.');
$checkoutInput = ['checkout' => $request, 'signature' => $checkoutQuote['signature'], 'expires' => $checkoutQuote['expires'], 'consent' => true];
$placed = $checkout->place($customer, $checkoutInput, $uuid(4));
$check($checkout->place($customer, $checkoutInput, $uuid(4))['orderId'] === $placed['orderId'], 'Checkout retry.');
$jobs = $production->read($admin, $adminSession)['jobs'];
$job = $jobs[0];
$check(count($jobs) === 1 && $job['needs'][0]['units'] === 400 && $job['quantity'] === 2, 'Checkout creates immutable job and requirements.');
$orderReader = new OrderReader($connection, true);
$staffDetail = $orderReader->detail(null, $placed['orderNo']);
$check($staffDetail['status'] === 'ready' && $staffDetail['production']['jobIds'] === [$job['id']]
  && $staffDetail['production']['completed'] === 0, 'Ready order links to its actual production job.');
$staffList = $orderReader->staffPage(['q' => $placed['orderNo'], 'tab' => 'all']);
$check($staffList['records'][0]['production'] === $staffDetail['production'], 'Queue and detail show the same production progress.');
$production->mutate($admin, $adminSession, 'save', [...$recipe, 'id' => $recipeId, 'version' => 1, 'price' => 40000]);
$check($production->read($admin, $adminSession)['jobs'][0]['price'] === 60000, 'Recipe changes preserve snapshot.');
$action = ['id' => $job['id'], 'action' => 'start', 'reason' => 'Siapkan bahan pesanan uji', 'idempotencyKey' => $uuid(5)];
$production->mutate($admin, $adminSession, 'job', $action);
$production->mutate($admin, $adminSession, 'job', $action);
$staffDetail = $orderReader->detail(null, $placed['orderNo']);
$check($staffDetail['status'] === 'preparing' && $staffDetail['production']['started'] === 1, 'Starting production automatically starts order preparation.');
$reject(static fn () => (new OrderFulfillment($connection))->staff($admin, ['order' => $placed['orderNo'],
  'action' => 'handoff', 'version' => $staffDetail['version'], 'tracking' => 'UJI-TERTUNDA']), 'BOUQUET_PRODUCTION_PENDING');
$balance = $material($id)['balances'][$location];
$check($balance['balance'] === 1300 && $balance['allocated'] === 400 && $balance['batches']['LOT-A']['allocated'] === 300, 'FEFO allocations and retry.');
$finish = [...$action, 'action' => 'finish', 'idempotencyKey' => $uuid(6), 'reason' => 'Rangkaian sudah selesai dan diperiksa'];
$production->mutate($admin, $adminSession, 'job', $finish);
$production->mutate($admin, $adminSession, 'job', $finish);
$balance = $material($id)['balances'][$location];
$check($balance['balance'] === 900 && $balance['allocated'] === 0 && $balance['batches']['LOT-A']['balance'] === 0, 'Automatic consumption once.');
$check($production->read($admin, $adminSession)['jobs'][0]['status'] === 'complete', 'Completed job persists.');
$staffDetail = $orderReader->detail(null, $placed['orderNo']);
$check($staffDetail['status'] === 'preparing' && $staffDetail['production']['completed'] === $staffDetail['production']['total'],
  'Completed production is visible in order detail before courier handoff.');
if (!in_array('--seed', $argv, true))
{
  require dirname(__DIR__) . '/fixtures/midtrans-sandbox.php';
  $draft['quantity'] = 1;
  $quote = $orders->quote($draft);
  $save = [...$save, 'draft' => $draft, 'revision' => $cart->read($customer)['revision'], 'unitPrice' => $quote['unitPrice'],
    'version' => $quote['version'], 'idempotencyKey' => $uuid(7)];
  $result = $cart->saveBouquet($customer, $save)['cart'];
  $line = array_values(array_filter($result['items'], fn (array $item): bool => isset($item['configurationRef'])))[0];
  $request = [...$request, 'revision' => $result['revision'], 'items' => [['lineId' => $line['lineId'], 'quantity' => 1]], 'method' => 'qris'];
  $checkoutQuote = $checkout->quote($customer, $request);
  $placed = $checkout->place($customer, ['checkout' => $request, 'signature' => $checkoutQuote['signature'],
    'expires' => $checkoutQuote['expires'], 'consent' => true], $uuid(8));
  $check(count($production->read($admin, $adminSession)['jobs']) === 1, 'Unpaid bouquet excluded from production queue.');
  $payments = new PaymentConfirmationAlgorithm($connection, checkoutFixtureGateway($fixture['directory']));
  $payments->initialize($customer, (int) $placed['orderId']);
  $reference = VendorPaymentGatewayAdapter::reference($placed['orderNo'], PaymentConfirmationAlgorithm::key($placed['orderNo']));
  $file = $fixture['directory'] . '/provider-' . $reference . '.json';
  $provider = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
  $provider['status_code'] = '200';
  $provider['transaction_status'] = 'settlement';
  $provider['settlement_time'] = gmdate('Y-m-d H:i:s', time() + 7 * 3600);
  file_put_contents($file, json_encode($provider, JSON_THROW_ON_ERROR));
  $provider['signature_key'] = hash('sha512', $provider['order_id'] . $provider['status_code'] . $provider['gross_amount'] . 'fixture-checkout-signature');
  $payments->notify(json_encode($provider, JSON_THROW_ON_ERROR), [], '127.0.0.1');
  $payments->notify(json_encode($provider, JSON_THROW_ON_ERROR), [], '127.0.0.1');
  $freshJobs = $production->read($admin, $adminSession)['jobs'];
  $check(count($freshJobs) === 2 && $freshJobs[0]['status'] === 'ready', 'Verified QRIS enables production exactly once.');
  $check($material($id)['balances'][$location]['balance'] === 900, 'Payment does not deduct production materials.');
  $detail = $orderReader->detail($customer, (string) $placed['orderId']);
  $check(str_contains($detail['items'][0]['configuration'], 'Bahan dasar: Mawar uji buket')
    && str_contains($detail['items'][0]['configuration'], 'Mawar'), 'Customer order exposes purchased configuration.');

  // --- Pengujian Fitur Baru Buket Kustom & Konva.js (Multi-pack, Stok Real-Time, PriceChanged, Kartu Ucapan, Hapus Resep) ---
  $multiRecipe = [
    ...$recipe,
    'id' => $recipeId,
    'version' => 2,
    'price' => 40000,
    'groups' => [[
      'id' => 'flowers',
      'name' => 'Bunga',
      'minimum' => 1,
      'maximum' => 2,
      'options' => [
        [
          'id' => 'rose',
          'name' => 'Mawar',
          'price' => 10000,
          'pack' => 'Paket 3 tangkai',
          'max' => 3,
          'visualType' => 'flower-rose',
          'visualColor' => '#B8293D',
          'active' => true,
          'incompatible' => '',
          'ingredients' => [['materialId' => $id, 'units' => 100]],
        ],
        [
          'id' => 'tulip',
          'name' => 'Tulip Pink',
          'price' => 15000,
          'pack' => 'Paket 5 tangkai',
          'max' => 4,
          'visualType' => 'flower-tulip',
          'visualColor' => '#E88DA1',
          'active' => true,
          'incompatible' => '',
          'ingredients' => [['materialId' => $id, 'units' => 100]],
        ],
      ],
    ]],
    'changeReason' => 'Tambah opsi multi-paket dan metadata visual Konva',
  ];
  $production->mutate($admin, $adminSession, 'save', $multiRecipe);
  $configs = $orders->configurations();
  $cfg = array_values(array_filter($configs, fn (array $entry): bool => $entry['id'] === $recipeId))[0] ?? null;
  $tulipOpt = $cfg ? (array_values(array_filter($cfg['groups'][0]['options'], fn (array $o): bool => $o['id'] === 'tulip'))[0] ?? null) : null;
  $check($tulipOpt !== null && $tulipOpt['pack'] === 'Paket 5 tangkai' && $tulipOpt['max'] === 4
    && $tulipOpt['visualType'] === 'flower-tulip' && $tulipOpt['visualColor'] === '#E88DA1'
    && $tulipOpt['available'] === true && $tulipOpt['availablePacks'] >= 4,
    'Configurations expose pack, max, visual metadata, and live stock availability.');

  $draftMulti = [
    'productId' => $recipeId,
    'quantity' => 2,
    'selections' => ['tulip' => 3],
    'label' => 'Buket Wisuda Spesial',
    'theme' => 'Pastel Pink',
    'message' => 'Selamat Wisuda, sukses selalu!',
    'sender' => 'Sahabat Kampus',
    'note' => 'Bungkus pita satin pink rapi',
  ];
  $multiQuote = $orders->quote($draftMulti);
  // Base 40000 + 3 * 15000 = 85000 per buket; material = 100 base + 3*100 = 400; stock 900 => availableStock = 2
  $check($multiQuote['unitPrice'] === 85000 && $multiQuote['subtotal'] === 170000
    && $multiQuote['needs'][(int) $id] === 400 && $multiQuote['availableStock'] === 2
    && $multiQuote['stockSufficient'] === true,
    'Multi-pack quote scales price and material needs accurately with live stock.');

  $shortQuote = $orders->quote([...$draftMulti, 'quantity' => 3]);
  $check($shortQuote['availableStock'] === 2 && $shortQuote['stockSufficient'] === false,
    'Quote flags stock shortage when requested bouquets exceed live material stock.');

  $staleCaught = false;
  try
  {
    $cart->saveBouquet($customer, [
      'draft' => [...$draftMulti, 'quantity' => 1],
      'revision' => $cart->read($customer)['revision'],
      'lineId' => null,
      'idempotencyKey' => $uuid(9),
      'unitPrice' => 70000,
      'version' => $multiQuote['version'],
    ]);
  }
  catch (HttpException $error)
  {
    $staleCaught = $error->errorCode === 'BOUQUET_PRICE_CHANGED'
      && ($error->details['oldPrice'] ?? null) === 70000
      && ($error->details['newPrice'] ?? null) === 85000
      && ($error->details['version'] ?? null) === 3;
  }
  $check($staleCaught, 'saveBouquet returns structured BOUQUET_PRICE_CHANGED payload.');

  $savedMulti = $cart->saveBouquet($customer, [
    'draft' => [...$draftMulti, 'quantity' => 1],
    'revision' => $cart->read($customer)['revision'],
    'lineId' => null,
    'idempotencyKey' => $uuid(10),
    'unitPrice' => 85000,
    'version' => $multiQuote['version'],
  ])['cart'];
  $multiLine = array_values(array_filter($savedMulti['items'], fn (array $item): bool => isset($item['configurationRef'])))[0];
  $multiReq = [...$request, 'revision' => $savedMulti['revision'], 'items' => [['lineId' => $multiLine['lineId'], 'quantity' => 1]], 'method' => 'cod'];
  $multiCheckoutQuote = $checkout->quote($customer, $multiReq);
  $checkout->place($customer, [
    'checkout' => $multiReq,
    'signature' => $multiCheckoutQuote['signature'],
    'expires' => $multiCheckoutQuote['expires'],
    'consent' => true,
  ], $uuid(11));
  $latestJob = $production->read($admin, $adminSession)['jobs'][0];
  $check($latestJob['label'] === 'Buket Wisuda Spesial'
    && $latestJob['theme'] === 'Pastel Pink'
    && $latestJob['cardMessage'] === 'Selamat Wisuda, sukses selalu!'
    && $latestJob['cardSender'] === 'Sahabat Kampus'
    && $latestJob['note'] === 'Bungkus pita satin pink rapi'
    && count($latestJob['baseMaterials']) >= 1,
    'Staff production sheet receives full greeting card, theme, label, note, and base materials.');

  // Uji hapus resep aman (aktif ditolak, pernah dipakai ditolak, nonaktif tak terpakai berhasil)
  $reject(static fn () => $production->mutate($admin, $adminSession, 'delete', [
    'id' => $recipeId, 'version' => 3, 'reason' => 'Uji tolak hapus resep aktif',
  ]), 'BOUQUET_ACTIVE');
  $production->mutate($admin, $adminSession, 'save', [...$multiRecipe, 'version' => 3, 'active' => false, 'changeReason' => 'Nonaktifkan sementara untuk uji hapus']);
  $reject(static fn () => $production->mutate($admin, $adminSession, 'delete', [
    'id' => $recipeId, 'version' => 4, 'reason' => 'Uji tolak hapus resep terpakai',
  ]), 'BOUQUET_IN_USE');

  $unusedProduct = $insert("INSERT INTO produk (sku,nama_produk,slug_produk,kategori_utama_id,jenis_produk,satuan_jual,deskripsi_produk,
    harga_dasar_rupiah,berat_gram,panjang_milimeter,lebar_milimeter,tinggi_milimeter,status_produk)
    VALUES ('BUKET-HAPUS-UJI','Buket Hapus Uji','buket-hapus-uji',?,'BUKET_KUSTOM','BUKET','Buket uji hapus',15000,200,150,150,150,'NONAKTIF')", [$category]);
  $unusedId = $production->mutate($admin, $adminSession, 'save', [
    ...$recipe,
    'productId' => (string) $unusedProduct,
    'name' => 'Buket Hapus Uji',
    'productCode' => 'RESEP-HAPUS-UJI',
    'active' => false,
    'version' => 0,
    'changeReason' => 'Buat resep nonaktif untuk uji hapus aman',
  ])['id'];
  $deleteRes = $production->mutate($admin, $adminSession, 'delete', [
    'id' => $unusedId,
    'version' => 1,
    'reason' => 'Hapus resep nonaktif yang belum pernah dipakai',
  ]);
  $check(($deleteRes['deleted'] ?? false) === true
    && !in_array($unusedId, array_column($production->read($admin, $adminSession)['recipes'], 'id'), true),
    'Inactive unused bouquet recipe can be safely deleted.');
  $auditVerify = (new AuditChainVerifier($connection))->verify();
  $check($auditVerify['valid'] === true, 'Audit log hash chain remains valid after bouquet recipe delete.');
}
else
{
  $quickProduct = $insert("INSERT INTO produk (sku,nama_produk,slug_produk,kategori_utama_id,jenis_produk,satuan_jual,deskripsi_produk,
    harga_dasar_rupiah,berat_gram,panjang_milimeter,lebar_milimeter,tinggi_milimeter,memiliki_varian)
    VALUES ('QUICK-UJI','Alat Uji Keranjang','alat-uji-keranjang',?,'PRODUK_STANDAR','PCS','Alat uji',22000,200,150,150,150,1)", [$category]);
  $variant = $insert("INSERT INTO varian_produk (produk_id,sku_varian,nama_varian,harga_rupiah,berat_gram,
    panjang_milimeter,lebar_milimeter,tinggi_milimeter,status_varian_utama)
    VALUES (?,'QUICK-UJI-1','Reguler',22000,200,150,150,150,1)", [$quickProduct]);
  (new StockLedgerService($connection))->record(['productId' => $quickProduct, 'variantId' => $variant,
    'locationId' => $location, 'type' => 'BARANG_MASUK', 'delta' => 8, 'referenceType' => 'PENERIMAAN',
    'idempotencyKey' => 'quick-cart-fixture', 'actorId' => (int) $owner['id'], 'reason' => 'Stok uji keranjang']);
}
echo json_encode(['passed' => true, 'count' => $checks], JSON_THROW_ON_ERROR);
