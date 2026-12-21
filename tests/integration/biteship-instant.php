<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Orders\BiteshipInstantRates;
use RylvaGreen\Domain\Orders\BiteshipSandboxBooking;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\DeliverySchedule;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$db = authFixtureConnection($fixture);
$count = 0;
$check = static function (bool $condition, string $message) use (&$count): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $count++;
};
$zone = new DateTimeZone('Asia/Jakarta');
$clock = new DateTimeImmutable('2026-12-21 13:00', $zone);
$check(DeliverySchedule::pickupWithinSlot('2026-12-21', '16:00', '20:00', 4, $clock)?->format('H:i') === '17:00',
  'Afternoon custom bouquet can use the remaining evening window.');
$check(DeliverySchedule::pickupWithinSlot('2026-12-21', '16:00', '20:00', 4, new DateTimeImmutable('2026-12-21 17:42', $zone)) === null,
  'Late custom bouquet cannot use a closed window.');
$check(DeliverySchedule::pickupWithinSlot('2026-12-21', '12:00', '16:00', 2, $clock)?->format('H:i') === '15:00',
  'Fresh stock can use a shorter preparation time.');

$customer = (int) $db->query("SELECT akun_pengguna_id FROM pesanan ORDER BY id LIMIT 1")->fetchColumn();
$location = (int) $db->query('SELECT lokasi_stok_id FROM produksi_buket_pesanan ORDER BY id LIMIT 1')->fetchColumn();
$db->prepare("UPDATE lokasi_stok SET alamat_lokasi = 'Alamat gudang fixture' WHERE id = ?")->execute([$location]);
$product = (int) $db->query("SELECT id FROM produk WHERE jenis_produk = 'BUKET_KUSTOM' LIMIT 1")->fetchColumn();
$db->prepare("UPDATE produk SET jenis_penanganan = 'MUDAH_LAYU' WHERE id = ?")->execute([$product]);
$addressId = (new CustomerAddressService($db))->list($customer)[0]['id'];
$db->prepare('UPDATE alamat_pengguna SET titik_lintang = -6.9, titik_bujur = 107.6 WHERE id = ?')->execute([$addressId]);
$db->exec(file_get_contents(dirname(__DIR__, 2) . '/database/migrations/0009_delivery_calendar.sql'));

// Local test settings only; the provider transport is injected and never uses the network.
foreach ([
  'APP_ENV' => 'staging', 'APP_BASE_URL' => 'https://fixture.example.test', 'RYLVA_ORDER_UAT_HOST' => 'fixture.example.test',
  'RYLVA_ORDER_UAT_DB_NAME' => $fixture['database'], 'DB_NAME' => $fixture['database'],
  'RYLVA_MIDTRANS_SANDBOX' => 'true', 'PAYMENT_ENABLED' => 'true', 'PAYMENT_MODE' => 'sandbox',
  'SHIPPING_RATES_ENABLED' => 'true', 'SHIPPING_ORIGIN_LOCATION_ID' => (string) $location, 'SHIPPING_ORIGIN_POSTAL_CODE' => '40526',
  'BITESHIP_TEST_API_KEY' => 'biteship_test.fixture-only', 'BITESHIP_ORIGIN_LATITUDE' => '-6.91',
  'BITESHIP_ORIGIN_LONGITUDE' => '107.61', 'BITESHIP_INSTANT_COURIERS' => 'grab',
  'BITESHIP_ORIGIN_POSTAL_CODE' => '40115',
] as $key => $value)
{
  putenv($key . '=' . $value);
}
$check(BiteshipInstantRates::configured(), 'Instant rates accept isolated UAT configuration and coordinates.');
$check((new DeliverySchedule($db))->state()['slots']['PAGI'] === '08:00–12:00 WIB',
  'Slot labels display the full beginning and end of the window.');
$calls = 0;
$transport = static function (string $path, array $payload) use (&$calls, $check): array
{
  $calls++;
  $check($path === '/v1/rates/couriers' && $payload['origin_latitude'] === -6.91
    && $payload['destination_longitude'] === 107.6 && $payload['items'][0]['length'] > 0
    && $payload['items'][0]['weight'] > 0, 'Coordinate rate request contains real fixture package dimensions.');
  $base = ['courier_code' => 'grab', 'courier_name' => 'Grab', 'service_type' => 'same_day',
    'available_collection_method' => ['pickup'], 'shipment_duration_unit' => 'hours', 'currency' => 'IDR'];
  return ['success' => true, 'pricing' => [
    [...$base, 'courier_service_code' => 'instant', 'courier_service_name' => 'Instant', 'shipment_duration_range' => '1 - 3', 'price' => 17000],
    [...$base, 'courier_service_code' => 'same_day', 'courier_service_name' => 'Same Day', 'shipment_duration_range' => '6 - 8', 'price' => 12000],
    [...$base, 'courier_service_code' => 'reg', 'service_type' => 'standard', 'shipment_duration_range' => '2', 'price' => 9000],
  ]];
};
$cart = new CartService($db);
$bouquets = new BouquetOrders($db);
$recipe = $bouquets->configurations()[0];
$draft = ['productId' => $recipe['id'], 'quantity' => 1, 'selections' => ['rose' => 1], 'label' => '',
  'theme' => '', 'message' => '', 'sender' => '', 'note' => 'Uji instan'];
$price = $bouquets->quote($draft);
$saved = $cart->saveBouquet($customer, ['draft' => $draft, 'revision' => $cart->read($customer)['revision'],
  'lineId' => null, 'idempotencyKey' => '652f4311-1111-4111-8111-000000000071',
  'unitPrice' => $price['unitPrice'], 'version' => $price['version']])['cart'];
$item = array_values(array_filter($saved['items'], static fn (array $item): bool => $item['productId'] === (string) $product))[0];
$checkout = new CheckoutService($db, $fixture['settings']['sessionSecret'], 'fixture', 'staging', 'sandbox', $transport);
$date = DeliverySchedule::now()->modify('+2 days')->format('Y-m-d');
$input = ['revision' => $saved['revision'], 'items' => [['lineId' => $item['lineId'], 'quantity' => 1]],
  'addressId' => $addressId, 'date' => '', 'slot' => '', 'serviceId' => '', 'method' => 'qris', 'gift' => []];
$check($checkout->quote($customer, $input)['services'] === [] && $calls === 0, 'A slot is required before querying courier.');
$input['date'] = $date;
$input['slot'] = 'PAGI';
$db->prepare('UPDATE alamat_pengguna SET titik_lintang = NULL, titik_bujur = NULL WHERE id = ?')->execute([$addressId]);
$missingPoint = $checkout->quote($customer, $input);
$check($missingPoint['services'] === [] && $calls === 0 && str_contains($missingPoint['shippingNotice'], 'titik lokasi'),
  'Missing pin produces a clear message before any provider request.');
$db->prepare('UPDATE alamat_pengguna SET titik_lintang = -6.9, titik_bujur = 107.6 WHERE id = ?')->execute([$addressId]);
$quote = $checkout->quote($customer, $input);
$check(count($quote['services']) === 2 && $calls === 1 && $quote['pickupAt'] !== null
  && !in_array('regular', array_column($quote['services'], 'kind'), true), 'Only instant and same-day services are returned.');
$input['serviceId'] = $quote['services'][0]['id'];
$input['method'] = 'va';
$input['provider'] = 'bni_va';
$quote = $checkout->quote($customer, $input);
$check($calls === 1 && $quote['total'] === $quote['subtotal'] + $quote['shipping'], 'Quote reuse avoids another provider request.');
$db->exec('UPDATE cache_tarif_biteship SET kedaluwarsa_pada = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 SECOND)');
try
{
  $checkout->place($customer, ['checkout' => $input, 'signature' => $quote['signature'], 'expires' => $quote['expires'],
    'consent' => true], '652f4311-1111-4111-8111-000000000072');
  throw new RuntimeException('Expired courier quote should be rejected.');
}
catch (HttpException $error)
{
  $check($error->errorCode === 'CHECKOUT_CHANGED' && $calls === 1, 'Expired quote rejects placement without a network call inside the transaction.');
}
$quote = $checkout->quote($customer, $input);
$order = $checkout->place($customer, ['checkout' => $input, 'signature' => $quote['signature'], 'expires' => $quote['expires'],
  'consent' => true], '652f4311-1111-4111-8111-000000000072');
$check($calls === 2 && $order['orderStatus'] === 'Menunggu Pembayaran', 'Placement revalidates cached rates and creates one unpaid order.');
$read = $db->prepare('SELECT * FROM pesanan WHERE id = ?');
$read->execute([$order['orderId']]);
$stored = $read->fetch(PDO::FETCH_ASSOC);
$address = json_decode($stored['snapshot_alamat_pengiriman'], true, 32, JSON_THROW_ON_ERROR);
$check($address['localDelivery']['pickupAt'] === $quote['pickupAt'] && $address['localDelivery']['leadHours'] === 4
  && $address['localDelivery']['items'][0]['length'] > 0 && $address['localDelivery']['originPostalCode'] === '40115',
  'Order snapshots the pickup, local postal code and Biteship package data.');
$check($stored['kode_kurir_pilihan'] === 'grab' && !$stored['status_adalah_cod'], 'Instant fulfillment is recorded and COD unavailable.');
$attempt = $db->prepare('SELECT instruksi_pembayaran_json FROM percobaan_pembayaran_pesanan WHERE pesanan_id = ?');
$attempt->execute([$order['orderId']]);
$check(json_decode($attempt->fetchColumn(), true)['provider'] === 'bni_va', 'The selected bank is retained for payment initialization.');
$gatewayCalls = 0;
$gateway = new VendorPaymentGatewayAdapter([
  'enabled' => true, 'provider' => 'midtrans', 'mode' => 'sandbox', 'serverKey' => 'fixture-key',
  'signatureSecretKey' => 'fixture-signature', 'merchantId' => 'fixture-merchant',
], static function (string $method, string $url, ?array $payload) use ($check, &$gatewayCalls): array
{
  $gatewayCalls++;
  $check($method === 'POST' && str_ends_with($url, '/snap/v1/transactions') && $payload['enabled_payments'] === ['bni_va'],
    'Payment initialization restricts Snap to the persisted bank.');
  return ['status' => 201, 'body' => ['token' => 'fixture-snap-token',
    'redirect_url' => 'https://app.sandbox.midtrans.com/snap/v4/redirection/fixture-token']];
});
$payments = new PaymentConfirmationAlgorithm($db, $gateway);
$paymentUrl = $payments->initialize($customer, (int) $order['orderId']);
$check($paymentUrl !== null && $payments->initialize($customer, (int) $order['orderId']) === $paymentUrl && $gatewayCalls === 1,
  'Reopening the payment reuses the same Snap transaction.');

// Exercise booking payload with a ready order at a valid pickup window, using a fake provider.
$now = DeliverySchedule::now();
$stored['status_pesanan'] = 'SEDANG_DISIAPKAN';
$stored['status_pembayaran'] = 'BERHASIL';
$stored['tanggal_pengiriman'] = $now->format('Y-m-d');
$stored['slot_pengiriman_kode'] = 'SORE';
$db->exec("UPDATE slot_pengiriman SET jam_selesai_wib = '23:59:59' WHERE kode_slot = 'SORE'");
$address['localDelivery']['pickupAt'] = $now->modify('-5 minutes')->format(DATE_ATOM);
$address['localDelivery']['durationMinutes'] = 1;
$stored['snapshot_alamat_pengiriman'] = json_encode($address, JSON_THROW_ON_ERROR);
$booking = BiteshipSandboxBooking::create($db, $stored, '081234567891',
  static function (string $path, array $payload) use ($check): array
  {
    $check($path === '/v1/orders' && $payload['origin_coordinate']['latitude'] === -6.91
      && $payload['destination_coordinate']['longitude'] === 107.6 && $payload['items'][0]['height'] > 0,
      'Booking uses the original quoted coordinates and package.');
    return ['success' => true, 'id' => 'biteship-fixture-order', 'reference_id' => $payload['reference_id'], 'status' => 'confirmed',
      'courier' => ['company' => $payload['courier_company'], 'type' => $payload['courier_type'],
        'waybill_id' => 'fixture-resi-01', 'tracking_id' => 'fixture-tracking-01']];
  });
$check($booking['trackingId'] === 'fixture-tracking-01', 'Booking returns a tracking identifier.');

// Exercise the maintenance scripts against an isolated private configuration and this local test database.
$private = $fixture['directory'] . '/origin-profile-test';
$release = $private . '/release';
mkdir($release . '/config', 0700, true);
mkdir($release . '/vendor', 0700, true);
copy($fixture['directory'] . '/.env', $release . '/config/.env');
file_put_contents($release . '/vendor/autoload.php', '<?php require ' . var_export(dirname(__DIR__, 2) . '/vendor/autoload.php', true) . ';');
putenv('APP_BASE_URL=https://uat.rylvagreen.biz.id');
putenv('RYLVA_ORDER_UAT_HOST=uat.rylvagreen.biz.id');
putenv('DB_USER=' . $fixture['connection']['user']);
putenv('DB_PASSWORD=' . $fixture['connection']['password']);
$run = static function (string $script, array $arguments): string
{
  $process = proc_open([PHP_BINARY, dirname(__DIR__, 2) . '/tools/maintenance/' . $script, ...$arguments],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes);
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  if (proc_close($process) !== 0)
  {
    throw new RuntimeException('Fixture origin configuration failed: ' . $script);
  }
  return $output;
};
$referenceAddress = 'Jl. Diponegoro No. 22, Citarum, Bandung Wetan, Kota Bandung, Jawa Barat 40115';
$coordinates = $run('configure-biteship-origin-uat.php', [$release, $private, '-6.90265', '107.61878', '40115']);
$check(str_contains($coordinates, 'BITESHIP_ORIGIN_UAT=OK')
  && str_contains(file_get_contents($release . '/config/.env'), 'BITESHIP_ORIGIN_POSTAL_CODE=40115'),
  'Reference coordinates and postal code are written in the isolated UAT configuration.');
$configured = $run('configure-biteship-warehouse-uat.php', [$release, $private, $referenceAddress]);
$readAddress = $db->prepare('SELECT alamat_lokasi FROM lokasi_stok WHERE id = ?');
$readAddress->execute([$location]);
$check(str_contains($configured, 'BITESHIP_WAREHOUSE_ADDRESS_UAT=OK') && $readAddress->fetchColumn() === $referenceAddress,
  'Warehouse address setup fills the configured origin only.');
$check((new \RylvaGreen\Domain\Audit\Services\AuditChainVerifier($db))->verify()['valid'],
  'Warehouse address maintenance preserves the audit chain.');
echo json_encode(['passed' => true, 'count' => $count], JSON_THROW_ON_ERROR) . PHP_EOL;
