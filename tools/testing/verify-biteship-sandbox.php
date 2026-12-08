<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Domain\Orders\BiteshipSandboxBooking;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__, 2) . '/vendor/autoload.php';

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
      'courier' => ['waybill_id' => 'DEMO-RESI']]
    : ['success' => false, 'code' => 40002060, 'details' => [
      'order_id' => 'existing-order', 'reference_id' => 'rylva-uat-RV-DEMO-1',
    ]];
};

$booking = BiteshipSandboxBooking::create($database, $order, '081200000001', $transport);
if ($booking !== ['orderId' => 'existing-order', 'reference' => 'DEMO-RESI']
  || array_column($calls, 0) !== ['/v1/orders', '/v1/orders/existing-order']
  || $calls[0][1]['items'][0]['quantity'] !== 2 || $calls[0][1]['destination_postal_code'] !== 40552)
{
  throw new RuntimeException('Biteship booking retry did not recover the same provider order.');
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
    if ($error->errorCode !== 'BITESHIP_UNAVAILABLE' || count($calls) !== 2)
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
