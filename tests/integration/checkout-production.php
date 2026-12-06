<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\OrderAftercare;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Domain\Payments\Services\MidtransRefundService;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Stock\Services\StockLedgerService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

require __DIR__ . '/../fixtures/auth-runtime.php';
require __DIR__ . '/../fixtures/midtrans-sandbox.php';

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
$value = static function (string $sql, array $params) use ($db): mixed
{
  $query = $db->prepare($sql);
  $query->execute($params);
  return $query->fetchColumn();
};
$owner = (int) $value('SELECT id FROM akun_pengguna WHERE email = ?', ['customer-other@auth.example.test']);
$sku = $db->query("SELECT s.produk_id, s.varian_produk_id, s.lokasi_stok_id, v.berat_gram
  FROM stok_varian_produk s JOIN varian_produk v ON v.id = s.varian_produk_id
  WHERE v.sku_varian = 'CART-100ML' ORDER BY s.id LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$check($owner > 0 && is_array($sku), 'The isolated production checkout needs a customer and a fixture SKU.');
$runId = bin2hex(random_bytes(6));
(new StockLedgerService($db))->record(['productId' => (int) $sku['produk_id'], 'variantId' => (int) $sku['varian_produk_id'],
  'locationId' => (int) $sku['lokasi_stok_id'], 'type' => 'BARANG_MASUK', 'delta' => 2,
  'referenceType' => 'PENERIMAAN_BARANG', 'idempotencyKey' => 'production-fixture-' . $runId,
  'reason' => 'Stok fixture checkout produksi.']);
$addresses = new CustomerAddressService($db);
$addresses->mutate($owner, 'address', ['label' => 'Uji produksi', 'recipient' => 'Penerima Fixture', 'street' => 'Jalan Contoh Nomor 1',
  'village' => 'Kelurahan Uji', 'district' => 'Kecamatan Uji', 'city' => 'Bandung', 'province' => 'Jawa Barat', 'postcode' => '40584',
  'recipientPhone' => '081234567890', 'primary' => true,
  'expectedVersion' => (int) $value('SELECT versi_profil FROM akun_pengguna WHERE id = ?', [$owner])]);
$addressId = $addresses->list($owner)[0]['id'];
foreach ([
  'SHIPPING_RATES_ENABLED' => 'true', 'SHIPPING_ORIGIN_POSTAL_CODE' => '40526', 'SHIPPING_ORIGIN_DESTINATION_ID' => '121',
  'SHIPPING_ORIGIN_LOCATION_ID' => (string) $sku['lokasi_stok_id'], 'SHIPPING_CHECKOUT_COURIERS' => 'jne',
  'SHIPPING_DESTINATION_IDS_JSON' => '{"40584":50143}', 'RAJAONGKIR_API_KEY' => 'production-path-fixture-only',
] as $key => $setting)
{
  putenv($key . '=' . $setting);
}
$db->prepare("INSERT INTO cache_ongkir
  (kode_pos_asal, kode_pos_tujuan, id_area_asal, id_area_tujuan, berat_kg, kode_kurir, respons_json, kedaluwarsa_pada)
  VALUES ('40526', '40584', 121, 50143, ?, 'jne', ?, UTC_TIMESTAMP() + INTERVAL 1 DAY)
  ON DUPLICATE KEY UPDATE kedaluwarsa_pada = UTC_TIMESTAMP() + INTERVAL 1 DAY")
  ->execute([max(1, (int) ceil((int) $sku['berat_gram'] / 1000)),
    '{"data":[{"name":"JNE","service":"REG","cost":14000,"etd":"2 hari"}]}']);

$cart = new CartService($db);
$checkout = new CheckoutService($db, $fixture['settings']['sessionSecret'], 'fixture', 'production', 'production');
$reader = new OrderReader($db, true, 'production');
$gateway = checkoutFixtureGateway($fixture['directory'], 'production');
$payments = new PaymentConfirmationAlgorithm($db, $gateway);
$aftercare = new OrderAftercare($db, $gateway);
$detail = static fn (int $id): array => $reader->detail($owner, (string) $id);
$balance = static fn (): int => (int) $value('SELECT jumlah_stok_saldo FROM stok_varian_produk
  WHERE produk_id = ? AND varian_produk_id = ? AND lokasi_stok_id = ?',
  [$sku['produk_id'], $sku['varian_produk_id'], $sku['lokasi_stok_id']]);
$reserved = static fn (int $id): int => (int) $value("SELECT COUNT(*) FROM reservasi_stok_pesanan
  WHERE pesanan_id = ? AND status_reservasi = 'ACTIVE'", [$id]);

$state = $checkout->state($owner);
$check($state['paymentMode'] === 'production' && !$state['codAvailable'] && !$state['simulatedShipping'],
  'Production checkout offers QRIS with carrier rates and omits simulated COD.');
$place = static function (string $key) use ($cart, $checkout, $owner, $sku, $addressId, $check): array
{
  $selection = $cart->change($owner, ['mode' => 'account', 'operation' => 'add', 'revision' => $cart->read($owner)['revision'],
    'productId' => (int) $sku['produk_id'], 'variantId' => (int) $sku['varian_produk_id'], 'quantity' => 1]);
  $request = ['revision' => $selection['revision'], 'items' => [['lineId' => $sku['produk_id'] . '-' . $sku['varian_produk_id'],
    'quantity' => 1]], 'addressId' => $addressId, 'date' => '', 'slot' => '',
    'serviceId' => 'jne-' . substr(hash('sha256', 'REG'), 0, 12), 'method' => 'qris', 'gift' => []];
  $quote = $checkout->quote($owner, $request);
  $check($quote['liveRates'] && $quote['shipping'] === 14000 && $quote['signature'] !== null,
    'The order is signed against the cached carrier tariff.');
  $input = ['checkout' => $request, 'signature' => $quote['signature'], 'expires' => $quote['expires'], 'consent' => true];
  $order = $checkout->place($owner, $input, $key);
  $check($checkout->place($owner, $input, $key)['orderId'] === $order['orderId'] && $order['paymentMode'] === 'production',
    'A retried checkout returns the same persisted production order.');
  return $order;
};
$statusFile = static function (array $order) use ($fixture): string
{
  $reference = VendorPaymentGatewayAdapter::reference($order['orderNo'], PaymentConfirmationAlgorithm::key($order['orderNo']));
  return $fixture['directory'] . '/provider-' . $reference . '.json';
};
$notify = static function (array $state) use ($payments): void
{
  $state['signature_key'] = hash('sha512', $state['order_id'] . $state['status_code'] . $state['gross_amount'] . 'fixture-checkout-signature');
  $payments->notify(json_encode($state, JSON_THROW_ON_ERROR), [], '127.0.0.1');
};
$before = $balance();
$order = $place('aabbccdd-4444-2222-3333-' . $runId);
$id = (int) $order['orderId'];
$payments->initialize($owner, $id);
$presentation = $payments->presentation($owner, $id);
$check($reserved($id) === 1 && $balance() === $before && $detail($id)['invoiceStatus'] === null,
  'Pending QRIS holds one reservation without committing stock or issuing a paid invoice.');
$check(parse_url($presentation['paymentUrl'], PHP_URL_HOST) === 'app.midtrans.com'
  && $presentation['snap']['clientKey'] === 'Mid-client-fixture-only', 'Production QRIS uses the production host and client key.');
try
{
  (new PaymentConfirmationAlgorithm($db, checkoutFixtureGateway($fixture['directory'])))->presentation($owner, $id);
  throw new RuntimeException('A Sandbox adapter handled a production order.');
}
catch (HttpException $error)
{
  $check($error->status === 404, 'Sandbox cannot read an attempt recorded for production.');
}
$file = $statusFile($order);
$provider = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
$provider['status_code'] = '200';
$provider['transaction_status'] = 'settlement';
$provider['settlement_time'] = gmdate('Y-m-d H:i:s', time() + 7 * 3600);
file_put_contents($file, json_encode($provider, JSON_THROW_ON_ERROR));
$notify($provider);
$notify($provider);
$paid = $detail($id);
$check($paid['invoiceStatus'] === 'Lunas' && $paid['verifiedPaidAmount'] === $order['totalAmount']
  && $reserved($id) === 0 && $balance() === $before - 1, 'Verified QRIS issues a paid invoice and two notifications commit stock only once.');

$actor = ['id' => $owner, 'peran' => 'CUSTOMER'];
$unpaid = $place('aabbccdd-4444-2222-4444-' . $runId);
$unpaidId = (int) $unpaid['orderId'];
$payments->initialize($owner, $unpaidId);
$aftercare->act($actor, ['order' => $unpaidId, 'action' => 'cancel', 'reason' => 'Uji pembatalan QRIS produksi.',
  'version' => $detail($unpaidId)['version']]);
$check($detail($unpaidId)['orderStatus'] === 'Dibatalkan' && $detail($unpaidId)['paymentUrl'] === null
  && $reserved($unpaidId) === 0 && $balance() === $before - 1, 'An unpaid cancellation closes payment and releases only its reservation.');

$aftercare->act($actor, ['order' => $id, 'action' => 'cancel', 'reason' => 'Uji refund QRIS produksi.', 'version' => $paid['version']]);
$refunds = new MidtransRefundService($db, $gateway);
$check($refunds->poll($id) === 1 && $balance() === $before && $detail($id)['paymentStatus'] === 'Refund Diproses',
  'Cancellation of a paid order restores stock and sends one refund for confirmation.');
$provider = json_decode(file_get_contents($file), true, 32, JSON_THROW_ON_ERROR);
$provider['refunds'][0]['bank_confirmed_at'] = gmdate('Y-m-d H:i:s', time() + 7 * 3600);
file_put_contents($file, json_encode($provider, JSON_THROW_ON_ERROR));
$notify($provider);
$notify($provider);
$check($provider['fixture_refund_posts'] === 1 && $detail($id)['paymentStatus'] === 'Dikembalikan Penuh'
  && $balance() === $before, 'Duplicate refund notifications do not send more funds or alter stock again.');

echo json_encode(['passed' => true, 'count' => $count, 'networkRequestsMade' => 0], JSON_THROW_ON_ERROR) . PHP_EOL;
