<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Orders\BiteshipSandboxBooking;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Shipping\BiteshipTrackingService;

require dirname(__DIR__, 2) . '/vendor/autoload.php';
require dirname(__DIR__, 2) . '/services/BiteshipTrackingService.php';

foreach ([
  'APP_ENV' => 'staging',
  'APP_BASE_URL' => 'https://demo.example.test',
  'APP_DEBUG' => 'false',
  'DB_HOST' => '127.0.0.1',
  'DB_NAME' => 'rylva_demo_test',
  'DB_USER' => 'test',
  'RYLVA_ORDER_UAT_HOST' => 'demo.example.test',
  'RYLVA_ORDER_UAT_DB_NAME' => 'rylva_demo_test',
  'PAYMENT_ENABLED' => 'true',
  'PAYMENT_MODE' => 'sandbox',
  'RYLVA_MIDTRANS_SANDBOX' => 'true',
  'BITESHIP_TEST_API_KEY' => 'biteship_test.fixture',
  'SHIPPING_ORIGIN_LOCATION_ID' => '1',
  'SHIPPING_ORIGIN_POSTAL_CODE' => '40123',
] as $key => $value)
{
  putenv($key . '=' . $value);
}
AppConfig::boot(__DIR__ . '/biteship-synthetic-environment-does-not-exist');

$database = new PDO('sqlite::memory:', options: [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
$database->exec('CREATE TABLE lokasi_stok (id INT, nama_lokasi TEXT, alamat_lokasi TEXT, status_aktif TEXT)');
$database->exec("INSERT INTO lokasi_stok VALUES (1, 'Gudang Demo', 'Jalan Contoh Gudang 10', 'AKTIF')");
$database->exec('CREATE TABLE item_pesanan (id INT, pesanan_id INT, nama_produk_snapshot TEXT, sku_snapshot TEXT,
  kuantitas INT, harga_satuan_final_snapshot INT, berat_satuan_gram_snapshot INT)');
$database->exec("INSERT INTO item_pesanan VALUES (1, 42, 'Barang Uji', 'DEMO', 2, 25000, 150)");

$order = [
  'id' => 42, 'nomor_pesanan' => 'RV-DEMO-1', 'status_pesanan' => 'SEDANG_DISIAPKAN',
  'status_pembayaran' => 'BERHASIL', 'status_adalah_cod' => 0, 'mengandung_produk_mudah_layu' => 0,
  'kode_kurir_pilihan' => 'JNE', 'layanan_kurir_pilihan' => 'REG',
  'snapshot_alamat_pengiriman' => json_encode([
    'recipient' => 'Penerima Uji', 'recipientPhone' => '+6281200000002',
    'street' => 'Jalan Tujuan Contoh 11', 'postcode' => '40552',
  ], JSON_THROW_ON_ERROR),
];
$calls = [];
$transport = static function (string $path, ?array $data = null) use (&$calls): array
{
  $calls[] = [$path, $data];
  return $data === null
    ? ['success' => true, 'id' => 'existing-order', 'reference_id' => 'rylva-uat-RV-DEMO-1',
      'courier' => ['waybill_id' => 'DEMO-RESI', 'tracking_id' => 'demo-tracking-id']]
    : ['success' => false, 'code' => 40002060, 'details' => [
      'order_id' => 'existing-order', 'reference_id' => 'rylva-uat-RV-DEMO-1',
    ]];
};

$booking = BiteshipSandboxBooking::create($database, $order, '081200000001', $transport);
if ($booking !== ['orderId' => 'existing-order', 'reference' => 'DEMO-RESI', 'trackingId' => 'demo-tracking-id']
  || array_column($calls, 0) !== ['/v1/orders', '/v1/orders/existing-order']
  || $calls[0][1]['items'][0]['quantity'] !== 2 || $calls[0][1]['destination_postal_code'] !== 40552
  || isset($calls[0][1]['destination_cash_on_delivery']))
{
  throw new RuntimeException('Biteship booking retry did not recover the same provider order.');
}

$codOrder = [...$order, 'status_pembayaran' => 'MENUNGGU', 'status_adalah_cod' => 1,
  'kode_kurir_pilihan' => 'SICEPAT', 'layanan_kurir_pilihan' => 'REG', 'total_tagihan_rupiah' => 63000];
$codCalls = [];
$codResponse = ['success' => true, 'id' => 'demo-cod-order', 'reference_id' => 'rylva-uat-RV-DEMO-1',
  'destination' => ['cash_on_delivery' => ['amount' => 63000, 'amount_currency' => 'IDR']],
  'courier' => ['company' => 'sicepat', 'type' => 'reg', 'waybill_id' => 'DEMO-COD-RESI']];
$codTransport = static function (string $path, ?array $payload = null) use (&$codCalls, $codResponse): array
{
  $codCalls[] = [$path, $payload];
  return $payload === null ? $codResponse : ['success' => false, 'code' => 40002060, 'details' => [
    'order_id' => 'demo-cod-order', 'reference_id' => 'rylva-uat-RV-DEMO-1',
  ]];
};
$codBooking = BiteshipSandboxBooking::create($database, $codOrder, '081200000001', $codTransport);
if ($codBooking !== ['orderId' => 'demo-cod-order', 'reference' => 'DEMO-COD-RESI', 'trackingId' => null]
  || array_column($codCalls, 0) !== ['/v1/orders', '/v1/orders/demo-cod-order']
  || $codCalls[0][1]['destination_cash_on_delivery'] !== 63000
  || $codCalls[0][1]['destination_cash_on_delivery_type'] !== '7_days')
{
  throw new RuntimeException('COD booking must send and recover the exact checkout total, including shipping.');
}

foreach ([
  ['kode_kurir_pilihan' => 'JNE', 'layanan_kurir_pilihan' => 'JTR'],
  ['kode_kurir_pilihan' => 'SICEPAT', 'layanan_kurir_pilihan' => 'GOKIL'],
  ['total_tagihan_rupiah' => 15000001],
  ['status_pembayaran' => 'BERHASIL'],
  ['mengandung_produk_mudah_layu' => 1],
] as $different)
{
  if (BiteshipSandboxBooking::available([...$codOrder, ...$different]))
  {
    throw new RuntimeException('A COD booking was offered for an ineligible order.');
  }
}

foreach ([
  [['success' => false, 'code' => 40002028], 'BITESHIP_COD_UNAVAILABLE'],
  [['success' => false, 'code' => 42200002], 'BITESHIP_COD_UNAVAILABLE'],
  [[...$codResponse, 'destination' => ['cash_on_delivery' => ['amount' => 50000, 'amount_currency' => 'IDR']]],
    'BITESHIP_COD_MISMATCH'],
] as [$response, $expectedError])
{
  try
  {
    BiteshipSandboxBooking::create($database, $codOrder, '081200000001', static fn (): array => $response);
    throw new RuntimeException('A rejected or inconsistent booking was accepted.');
  }
  catch (HttpException $error)
  {
    if ($error->errorCode !== $expectedError)
    {
      throw $error;
    }
  }
}

foreach ([
  'APP_ENV' => 'production',
  'BITESHIP_TEST_API_KEY' => 'biteship_live.fixture',
  'RYLVA_ORDER_UAT_DB_NAME' => 'some_other_database',
] as $key => $realSetting)
{
  $previous = getenv($key);
  putenv($key . '=' . $realSetting);
  try
  {
    BiteshipSandboxBooking::create($database, $order, '081200000001', $transport);
    throw new RuntimeException('Biteship booking escaped its sandbox scope.');
  }
  catch (HttpException $error)
  {
    if ($error->errorCode !== 'BITESHIP_UNAVAILABLE' || count($calls) !== 2
      || BiteshipSandboxBooking::available($codOrder))
    {
      throw $error;
    }
  }
  finally
  {
    putenv($key . '=' . $previous);
  }
}

echo "Biteship sandbox booking contract passed without provider requests.\n";

putenv('SHIPPING_RATES_ENABLED=true');
putenv('SHIPPING_ORIGIN_DESTINATION_ID=110');
putenv('SHIPPING_DESTINATION_IDS_JSON={"40552":112}');
putenv('SHIPPING_CHECKOUT_COURIERS=jnt:sicepat:jne');
putenv('RAJAONGKIR_API_KEY=shipping-cache-only-fixture');
$database->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => '2026-12-13 01:00:00', 0);
$database->exec('CREATE TABLE cache_ongkir (id_area_asal INT, id_area_tujuan INT, berat_kg INT,
  kode_kurir TEXT, respons_json TEXT, kedaluwarsa_pada TEXT)');
$insertRate = $database->prepare("INSERT INTO cache_ongkir VALUES (110, 112, 1, ?, ?, '2026-12-14 01:00:00')");
foreach (['jnt' => ['EZ'], 'jne' => ['CTC', 'JTR'], 'sicepat' => ['REG', 'BEST', 'GOKIL']] as $courier => $services)
{
  $rates = array_map(static fn (string $service): array =>
    ['name' => strtoupper($courier), 'service' => $service, 'cost' => 13000, 'etd' => '2 hari'], $services);
  $insertRate->execute([$courier, json_encode(['data' => $rates], JSON_THROW_ON_ERROR)]);
}

$config = require dirname(__DIR__, 2) . '/config/shipping_config.php';
$rateMethod = new ReflectionMethod(CheckoutService::class, 'postalRates');
$checkout = new CheckoutService($database, 'fixture-secret', 'fixture-policy', 'testing', 'sandbox');
$rates = $rateMethod->invoke($checkout, $config, ['postcode' => '40552'], 300, 50000, null, true)['services'];
$codServices = array_column(array_filter($rates, static fn (array $rate): bool => $rate['cod']), 'providerService');
if ($codServices !== ['REG', 'BEST', 'CTC'] || array_unique(array_column($rates, 'price')) !== [13000])
{
  throw new RuntimeException('Checkout rates must offer only the documented COD services at the existing shipping prices.');
}
$production = new CheckoutService($database, 'fixture-secret', 'fixture-policy', 'production', 'production');
foreach ([[$production, 50000], [$checkout, 15000000]] as [$service, $subtotal])
{
  $rates = $rateMethod->invoke($service, $config, ['postcode' => '40552'], 300, $subtotal, null, true)['services'];
  if (in_array(true, array_column($rates, 'cod'), true))
  {
    throw new RuntimeException('Checkout exposed Testing COD for production or an amount above its limit.');
  }
}
echo "Checkout COD filtering passed with cached rates and no provider requests.\n";

$database->sqliteCreateFunction('GET_LOCK', static fn (string $name, int $seconds): int => 1, 2);
$database->sqliteCreateFunction('RELEASE_LOCK', static fn (string $name): int => 1, 1);
$database->sqliteCreateFunction('UTC_TIMESTAMP', static fn (): string => gmdate('Y-m-d H:i:s'), 0);
$database->exec('CREATE TABLE pesanan (id INT, nomor_pesanan TEXT, akun_pengguna_id INT)');
$database->exec('CREATE TABLE pengiriman (id INT, pesanan_id INT, nomor_urut_pengiriman INT, kode_kurir TEXT,
  nomor_resi_atau_referensi TEXT, riwayat_pelacakan_json TEXT, status_pelacakan_terakhir TEXT, terakhir_dilacak_pada TEXT)');
$database->exec('CREATE TABLE vw_log_audit (id INT, jenis_objek TEXT, id_objek TEXT, kode_tindakan TEXT,
  hasil_tindakan TEXT, nilai_sesudah_json TEXT)');
$seed = $database->prepare('INSERT INTO pesanan VALUES (?, ?, 7)');
$shipment = $database->prepare("INSERT INTO pengiriman VALUES (?, ?, 1, 'BITESHIP_TEST', ?, ?, 'PENDING', NULL)");
foreach ([100, 101, 102, 103] as $id)
{
  $seed->execute([$id, 'RV-UJI-' . $id]);
  $shipment->execute([$id, $id, 'WAYBILL-' . $id, $id === 101 ? null : json_encode([
    'biteshipOrderId' => 'booking-' . $id, 'biteshipTrackingId' => 'tracking-' . $id,
  ], JSON_THROW_ON_ERROR)]);
}
$database->prepare("INSERT INTO vw_log_audit VALUES (1, 'pesanan', '101', 'ORDER_FULFILLMENT_UPDATED', 'BERHASIL', ?)")
  ->execute(['{"biteshipOrderId":"booking-101"}']);
$requests = [];
$transport = static function (string $method, string $url, array $headers) use (&$requests): array
{
  if ($method !== 'GET' || $headers !== ['Authorization: Bearer biteship_test.fixture'])
  {
    throw new RuntimeException('Tracking must use authenticated GET requests.');
  }
  $path = parse_url($url, PHP_URL_PATH);
  $requests[] = $path;
  if ($path === '/v1/orders/booking-101')
  {
    return ['status' => 200, 'body' => ['success' => true, 'id' => 'booking-101', 'reference_id' => 'rylva-uat-RV-UJI-101',
      'courier' => ['tracking_id' => 'tracking-101', 'waybill_id' => 'WAYBILL-101']]];
  }
  if ($path === '/v1/trackings/tracking-102')
  {
    return ['status' => 404, 'body' => ['success' => false, 'code' => 40003001]];
  }
  $id = substr($path, -3);
  $events = $id === '103' ? [] : [
    ['note' => 'Paket telah sampai (MES_GATEWAY)', 'updated_at' => '2026-12-13T19:00:00+07:00', 'status' => 'in_transit'],
    ['note' => 'Paket dijemput', 'updated_at' => '2026-12-13T18:00:00Z', 'status' => 'picked'],
  ];
  return ['status' => 200, 'body' => [
    'success' => true, 'id' => 'tracking-' . $id, 'order_id' => 'booking-' . $id,
    'status' => $id === '101' ? 'delivered' : 'droppingOff', 'waybill_id' => 'WAYBILL-' . $id,
    'courier' => ['company' => 'jnt', 'driver_phone' => 'PRIVATE-SENTINEL'],
    'origin' => ['address' => 'Gudang Jakarta'], 'destination' => ['address' => 'Alamat Pembeli Uji'],
    'history' => $events,
  ]];
};
$tracking = new BiteshipTrackingService($database, 7, $transport);
$result = $tracking->trackOrder(100);
if ($result['statusLabel'] !== 'Kurir Sedang Mengantar ke Alamatmu' || $result['statusTone'] !== 'light-green'
  || $result['waybill'] !== 'WAYBILL-100' || $result['courierName'] !== 'J&T Express'
  || $result['origin'] !== 'Gudang Jakarta' || $result['destination'] !== 'Alamat Pembeli Uji'
  || $result['updatedAt'] !== '2026-12-13T18:00:00Z' || $result['history'][0]['description'] !== 'Paket dijemput'
  || str_contains(json_encode($result, JSON_THROW_ON_ERROR), 'PRIVATE-SENTINEL')
  || $tracking->trackOrder(100)['source'] !== 'database_cooldown')
{
  throw new RuntimeException('Tracking must show normalized status, addresses and newest event first without private driver details.');
}
$legacy = $tracking->trackOrder(101);
if ($legacy['statusLabel'] !== 'Paket Telah Diterima' || $tracking->trackOrder(101)['source'] !== 'database_final'
  || $tracking->trackOrder(103)['history'] !== [])
{
  throw new RuntimeException('Tracking must recover previous bookings, keep final results, and show valid empty history.');
}
foreach ([[$tracking, 102], [new BiteshipTrackingService($database, 8, $transport), 100]] as [$service, $orderId])
{
  try
  {
    $service->trackOrder($orderId);
    throw new RuntimeException('A missing or foreign shipment was accepted.');
  }
  catch (HttpException $error)
  {
    if ($error->status !== 404 || $error->errorCode !== 'TRACKING_NOT_FOUND')
    {
      throw $error;
    }
  }
}
if ($requests !== ['/v1/trackings/tracking-100', '/v1/orders/booking-101', '/v1/trackings/tracking-101',
  '/v1/trackings/tracking-103', '/v1/trackings/tracking-102'])
{
  throw new RuntimeException('Tracking issued unexpected provider requests.');
}
echo "Biteship tracking contract, legacy booking, cooldown, empty/error states and ownership passed.\n";
