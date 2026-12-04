<?php
declare(strict_types=1);

use RylvaGreen\Http\Controllers\PublicStore\ShippingController;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Http\Request;
use RylvaGreen\Infrastructure\Security\MySqlRateLimiter;
use RylvaGreen\Shipping\ShipmentTrackingService;
use RylvaGreen\Shipping\ShippingRateService;

require __DIR__ . '/../fixtures/auth-runtime.php';
require __DIR__ . '/../../services/ShippingRateService.php';
require __DIR__ . '/../../services/ShipmentTrackingService.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$sql = file_get_contents(__DIR__ . '/../../database/shipping_setup.sql');
$db->exec(substr($sql, 0, strpos($sql, '-- Aktifkan')));
$alter = strstr($sql, '-- ALTER TABLE pengiriman');
$db->exec(preg_replace('/^-- /m', '', $alter));
$config = [...require __DIR__ . '/../../config/shipping_config.php', 'ratesEnabled' => true, 'trackingEnabled' => true,
  'originPostalCode' => '10120', 'originDestinationId' => '21', 'destinationIds' => [],
  'rajaOngkirKey' => 'shipping-test-rates', 'binderByteKey' => 'shipping-test-tracking',
  'sessionSecret' => $fixture['settings']['sessionSecret']];
$checks = 0;
$check = static function (bool $passed, string $message) use (&$checks): void
{
  if (!$passed)
  {
    throw new RuntimeException($message);
  }
  $checks++;
};

$calls = 0;
$rates = new ShippingRateService($db, $config, static function (string $method, string $url, array $headers, ?array $form)
  use (&$calls, $check): array
{
  $calls++;
  if ($method === 'GET')
  {
    $check(str_contains($url, 'domestic-destination?search=40135'), 'RajaOngkir resolves the source postcode to an area.');
    return ['status' => 200, 'body' => ['meta' => ['code' => 200], 'data' => [['zip_code' => 40135, 'id' => 43]]]];
  }
  $check($form['origin'] === 21 && $form['destination'] === 43 && $form['weight'] === 2000,
    'The API receives the rounded weight in grams and both resolved area IDs.');
  return ['status' => 200, 'body' => ['meta' => ['code' => 200], 'data' => [
    ['name' => 'JNE', 'service' => 'REG', 'cost' => 18000, 'etd' => '2 hari']
  ]]];
});
$fresh = $rates->getRates('40135', 1001, 'jne');
$check($fresh['source'] === 'api' && $fresh['weightKg'] === 2 && $fresh['rates'][0]['cost'] === 18000 && $calls === 2,
  'Two upstream calls create the first cached route.');
$check($rates->getRates('40135', 1999, 'jne')['source'] === 'cache' && $calls === 2,
  'Another weight in the same tier uses the database without an upstream call.');
$endpoint = (new ShippingController($db, $config))->handle(new Request('GET', '/api_shipping.php',
  ['action' => 'rates', 'postal_code' => '40135', 'weight_gram' => '1999', 'courier' => 'jne'], [], ''));
$result = json_decode($endpoint->body, true, 16, JSON_THROW_ON_ERROR);
$check($endpoint->status === 200 && $result['status'] === true && $result['source'] === 'cache'
  && $result['data']['rates'][0]['cost'] === 18000, 'The JSON endpoint serves the stored route as a successful response.');
$db->exec("UPDATE cache_ongkir SET kedaluwarsa_pada = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE kode_pos_tujuan = '40135'");
$check($rates->getCachedRates('40135', 1001, 'jne') === null && $calls === 2,
  'Checkout cannot confirm an expired estimate or refresh the price inside its transaction.');
$budget = new MySqlRateLimiter($db, $config['sessionSecret']);
for ($index = 0; $index < 98; $index++)
{
  $budget->consume('RL-15', 'rajaongkir:daily:' . hash('sha256', $config['rajaOngkirKey']), 100, 86400, time() + 25200);
}
$check($rates->getRates('40135', 1001, 'jne')['source'] === 'cache_expired' && $calls === 2,
  'The daily cap blocks the next provider call and returns an expired same-route tariff.');
try
{
  $rates->getRates('40600', 1001, 'jne');
  throw new RuntimeException('An unrelated stale tariff was accepted.');
}
catch (HttpException $error)
{
  $check($error->status === 429 && $calls === 2, 'A request outside the cap with no same-route cache is rejected.');
}

$saved = $db->query("SELECT s.id, o.akun_pengguna_id FROM pengiriman s JOIN pesanan o ON o.id = s.pesanan_id
  WHERE s.nomor_resi_atau_referensi = 'RESI-COD-UJI'")->fetch(PDO::FETCH_ASSOC);
if (!$saved)
{
  throw new RuntimeException('Run the catalog checkout fixture before exercising tracking.');
}
$db->prepare("UPDATE pengiriman SET kode_kurir = 'jne', status_pengiriman = 'DALAM_PENGIRIMAN',
  waktu_diserahkan_ke_kurir = UTC_TIMESTAMP() WHERE id = ?")->execute([$saved['id']]);
$tracked = 0;
$transport = static function (string $method, string $url) use (&$tracked, $check): array
{
  $tracked++;
  $check($method === 'GET' && str_starts_with($url, 'https://api.binderbyte.com/v1/track?'), 'Tracking calls the approved BinderByte host.');
  return ['status' => 200, 'body' => ['status' => 200, 'data' => [
    'summary' => ['awb' => 'RESI-COD-UJI', 'status' => 'DELIVERED'],
    'history' => [['date' => '2026-12-04 14:00:00', 'desc' => 'Paket diantar', 'location' => 'Bandung']],
  ]]];
};
$tracker = new ShipmentTrackingService($db, $config, (int) $saved['akun_pengguna_id'], $transport);
$check($tracker->trackWaybill('RESI-COD-UJI', 'jne')['source'] === 'pending' && $tracked === 0,
  'A new parcel does not trigger a request during the first six hours.');
$db->prepare("UPDATE pengiriman SET waktu_diserahkan_ke_kurir = UTC_TIMESTAMP() - INTERVAL 7 HOUR,
  terakhir_dilacak_pada = UTC_TIMESTAMP() - INTERVAL 2 HOUR, riwayat_pelacakan_json = '[]' WHERE id = ?")->execute([$saved['id']]);
$check($tracker->trackWaybill('RESI-COD-UJI', 'jne')['source'] === 'database_cooldown' && $tracked === 0,
  'A recent successful tracking lookup respects the four-hour cooldown.');
$db->prepare('UPDATE pengiriman SET terakhir_dilacak_pada = UTC_TIMESTAMP() - INTERVAL 5 HOUR WHERE id = ?')->execute([$saved['id']]);
$check($tracker->trackWaybill('RESI-COD-UJI', 'jne')['source'] === 'api' && $tracked === 1,
  'One provider call writes the latest final status and history.');
$final = $tracker->trackWaybill('RESI-COD-UJI', 'jne');
$check($final['source'] === 'database_final' && $final['history'][0]['location'] === 'Bandung' && $tracked === 1,
  'Terminal tracking returns durable history without another provider call.');
try
{
  (new ShipmentTrackingService($db, $config, 0, $transport))->trackWaybill('RESI-COD-UJI', 'jne');
  throw new RuntimeException('A different account accessed the tracking record.');
}
catch (HttpException $error)
{
  $check($error->status === 404 && $tracked === 1, 'Account isolation protects tracking and its API quota.');
}
echo json_encode(['shippingChecks' => $checks], JSON_THROW_ON_ERROR) . PHP_EOL;
