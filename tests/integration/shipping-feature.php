<?php
declare(strict_types=1);

use RylvaGreen\Http\Controllers\PublicStore\CatalogController;
use RylvaGreen\Http\Controllers\PublicStore\ShippingController;
use RylvaGreen\Domain\Orders\CheckoutService;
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
if (in_array('--checkout', $argv, true))
{
  $owner = (int) $db->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
  $location = (int) $db->query("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF' ORDER BY id LIMIT 1")->fetchColumn();
  putenv('SHIPPING_RATES_ENABLED=true');
  putenv('SHIPPING_ORIGIN_POSTAL_CODE=40526');
  putenv('SHIPPING_ORIGIN_DESTINATION_ID=121');
  putenv('SHIPPING_DESTINATION_IDS_JSON={}');
  putenv('SHIPPING_CHECKOUT_COURIERS=JNE:JNE');
  putenv('RAJAONGKIR_API_KEY=fixture-shared-checkout');
  putenv('SHIPPING_ORIGIN_LOCATION_ID=' . $location);
  $checkout = new CheckoutService($db, $fixture['settings']['sessionSecret'], 'fixture', 'testing', 'sandbox');
  $state = $checkout->state($owner);
  $cart = $state['cart'];
  $address = $state['addresses'][0];
  $request = ['revision' => $cart['revision'], 'items' => array_map(static fn (array $item): array =>
    ['lineId' => $item['lineId'], 'quantity' => 1], $cart['items']), 'addressId' => $address['id'],
    'date' => '', 'slot' => '', 'serviceId' => 'jne-' . substr(hash('sha256', 'REG'), 0, 12), 'method' => 'qris', 'gift' => []];
  $areas = [
    ['id' => 143, 'label' => 'Area A, Coblong, Bandung, Jawa Barat (40135)', 'village' => 'Area A',
      'district' => 'Coblong', 'city' => 'Bandung', 'province' => 'Jawa Barat'],
    ['id' => 144, 'label' => 'Area B, Coblong, Bandung, Jawa Barat (40135)', 'village' => 'Area B',
      'district' => 'Coblong', 'city' => 'Bandung', 'province' => 'Jawa Barat'],
  ];
  $db->prepare("INSERT INTO cache_area_ongkir (kode_pos, daftar_area_json, kedaluwarsa_pada)
    VALUES (?, ?, UTC_TIMESTAMP() + INTERVAL 1 DAY)")->execute([$address['postcode'], json_encode($areas, JSON_THROW_ON_ERROR)]);
  $cache = $db->prepare("INSERT INTO cache_ongkir
    (kode_pos_asal, kode_pos_tujuan, id_area_asal, id_area_tujuan, berat_kg, kode_kurir, respons_json, kedaluwarsa_pada)
    VALUES ('40526', ?, 121, ?, 1, 'jne', ?, UTC_TIMESTAMP() + INTERVAL 1 DAY)");
  foreach ([143 => 14000, 144 => 18000] as $id => $cost)
  {
    $rates = [['name' => 'JNE', 'service' => 'REG', 'cost' => $cost, 'etd' => '2 hari']];
    if ($id === 143)
    {
      foreach (['OKE', 'CTC', 'YES', 'JTR'] as $index => $service)
      {
        $rates[] = ['name' => 'JNE', 'service' => $service, 'cost' => $cost + ($index + 1) * 1000, 'etd' => '2 hari'];
      }
    }
    $response = json_encode(['data' => $rates], JSON_THROW_ON_ERROR);
    $cache->execute([$address['postcode'], $id, $response]);
  }
  $unresolved = $checkout->quote($owner, $request);
  if (!$unresolved['need_area_selection'] || count($unresolved['areas']) !== 2 || $unresolved['signature'] !== null)
  {
    throw new RuntimeException('An unmatched address must offer both areas and cannot authorize an order.');
  }
  $request['destination_id'] = 143;
  $quote = $checkout->quote($owner, $request);
  if (count($quote['items']) !== 2 || count($quote['services']) !== 5 || $quote['shipping'] !== 14000
    || $quote['total'] !== $quote['subtotal'] + 14000 || !$quote['liveRates'])
  {
    throw new RuntimeException('Two stocked variants must share one real-rate quote from the configured warehouse.');
  }
  try
  {
    $checkout->place($owner, ['checkout' => [...$request, 'destination_id' => 144], 'expires' => $quote['expires'],
      'signature' => $quote['signature'], 'consent' => true], 'aabbccdd-1111-2222-3333-123456789000');
    throw new RuntimeException('Changing the area kept the previous quote signature valid.');
  }
  catch (HttpException $error)
  {
    if ($error->errorCode !== 'CHECKOUT_CHANGED')
    {
      throw $error;
    }
  }
  try
  {
    $checkout->quote($owner, [...$request, 'destination_id' => 9999999]);
    throw new RuntimeException('Checkout accepted an area outside the saved postcode.');
  }
  catch (HttpException $error)
  {
    if ($error->errorCode !== 'SHIPPING_AREA_MISMATCH')
    {
      throw $error;
    }
  }
  $settings = [
    'APP_ENV' => 'staging',
    'APP_BASE_URL' => 'https://uat.example.test',
    'RYLVA_ORDER_UAT_HOST' => 'uat.example.test',
    'RYLVA_ORDER_UAT_DB_NAME' => $fixture['database'],
    'DB_NAME' => $fixture['database'],
    'RYLVA_MIDTRANS_SANDBOX' => 'true',
    'PAYMENT_ENABLED' => 'true',
    'PAYMENT_MODE' => 'sandbox',
    'BITESHIP_TEST_API_KEY' => 'biteship_test.shipping-fixture',
  ];
  $previous = [];
  foreach ($settings as $key => $value)
  {
    $previous[$key] = getenv($key);
    putenv($key . '=' . $value);
  }
  try
  {
    $codRequest = [...$request, 'method' => 'cod'];
    $codQuote = $checkout->quote($owner, $codRequest);
    $codServices = array_filter($codQuote['services'], static fn (array $service): bool => $service['cod']);
    if (array_values(array_column($codServices, 'providerService')) !== ['CTC']
      || $codQuote['shipping'] !== $quote['shipping'] || $codQuote['total'] !== $quote['total'])
    {
      throw new RuntimeException('Checkout must offer COD only for the configured Testing service, with the existing rate.');
    }
    try
    {
      $checkout->place($owner, ['checkout' => $codRequest, 'expires' => $codQuote['expires'],
        'signature' => $codQuote['signature'], 'consent' => true], 'aabbccdd-1111-2222-3333-123456789001');
      throw new RuntimeException('Checkout must reject COD for a service without COD support.');
    }
    catch (HttpException $error)
    {
      if ($error->errorCode !== 'CHECKOUT_CHANGED')
      {
        throw $error;
      }
    }
    putenv('BITESHIP_TEST_API_KEY=biteship_live.shipping-fixture');
    $withLiveKey = $checkout->quote($owner, $request);
    if (in_array(true, array_column($withLiveKey['services'], 'cod'), true))
    {
      throw new RuntimeException('Checkout must not offer Testing COD with a live API key.');
    }
  }
  finally
  {
    foreach ($previous as $key => $value)
    {
      putenv($value === false ? $key : $key . '=' . $value);
    }
  }
  putenv('SHIPPING_ORIGIN_LOCATION_ID=2147483647');
  try
  {
    $checkout->quote($owner, $request);
    throw new RuntimeException('Checkout accepted an inactive origin.');
  }
  catch (HttpException $error)
  {
    if ($error->errorCode !== 'SHIPPING_ORIGIN_UNAVAILABLE')
    {
      throw $error;
    }
  }
  echo json_encode(['rate' => $quote['shipping'], 'stockLocation' => $location], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit;
}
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

putenv('SHIPPING_ORIGIN_POSTAL_CODE=' . $config['originPostalCode']);
putenv('RAJAONGKIR_API_KEY=' . $config['rajaOngkirKey']);
putenv('SHIPPING_CHECKOUT_COURIERS=JNE: J&T, jnt');
$catalog = new CatalogController($db, $fixture['settings']);
$detail = new Request('GET', '/api/catalog/product', ['slug' => 'produk-uji-keranjang'], [], '');
putenv('SHIPPING_RATES_ENABLED=false');
$unavailableProduct = json_decode($catalog->handle($detail, true)->body, true, 16, JSON_THROW_ON_ERROR)['product'];
putenv('SHIPPING_RATES_ENABLED=true');
$availableProduct = json_decode($catalog->handle($detail, true)->body, true, 16, JSON_THROW_ON_ERROR)['product'];
$check(empty($unavailableProduct['shippingCouriers']) && $availableProduct['shippingCouriers'] === ['jne', 'jnt']
  && (int) $availableProduct['variants'][0]['weightGrams'] > 0,
  'Catalog exposes eligible shipping couriers only while the real-rate configuration is enabled.');

$db->prepare('DELETE FROM cache_area_ongkir WHERE kode_pos = ?')->execute(['40135']);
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

$multiCalls = [];
$multiTransport = static function (string $method, string $url, array $headers, ?array $form) use (&$multiCalls): array
{
  $multiCalls[] = $method === 'POST' ? $form : $url;
  if ($method === 'POST')
  {
    return ['status' => 200, 'body' => ['data' => [['name' => 'JNE', 'service' => 'REG', 'cost' => 10000 + $form['destination']]]]];
  }
  if (str_contains($url, 'search=40139'))
  {
    return ['status' => 404, 'body' => ['meta' => ['code' => 404], 'data' => null]];
  }
  $origin = str_contains($url, 'search=10129');
  $common = ['zip_code' => $origin ? '10129' : '40526', 'city_name' => 'Kab. Bandung Barat', 'province_name' => 'JAWA BARAT'];
  return ['status' => 200, 'body' => ['data' => [
    [...$common, 'id' => $origin ? 81 : 91, 'subdistrict_name' => 'Gado Bangkong', 'district_name' => 'Ngamprah'],
    [...$common, 'id' => $origin ? 80 : 92, 'subdistrict_name' => 'Tamiang Resik', 'district_name' => 'Padalarang'],
  ]]];
};
$multi = new ShippingRateService($db, [...$config, 'originPostalCode' => '10129', 'originDestinationId' => '',
  'rajaOngkirKey' => 'fixture-area-resolution'], $multiTransport);
$picker = $multi->getRates('40526', 450, 'jne');
$check($picker['need_area_selection'] && array_column($picker['areas'], 'id') === [91, 92] && count($multiCalls) === 1,
  'Postcode-only search returns two labeled options without hitting the rate API.');
$first = $multi->getRates('40526', 450, 'jne', 91);
$second = $multi->getRates('40526', 450, 'jne', 92);
$check($first['origin_destination_id'] === 81 && $first['rates'][0]['cost'] === 10091
  && $second['rates'][0]['cost'] === 10092 && count($multiCalls) === 4,
  'First origin follows provider order and the same postcode keeps separate destination tariffs.');
$check($multi->getRates('40526', 999, 'jne', 91)['source'] === 'cache' && count($multiCalls) === 4,
  'Repeated estimates for the same area and kilogram tier require no upstream calls.');
$matched = $multi->resolveRoute('40526', null, ['village' => ' gado-bangkong ', 'district' => 'NGAMPRAH', 'city' => 'Kabupaten Bandung Barat']);
$check($matched['route']['destinationId'] === 91 && count($multiCalls) === 4,
  'Checkout matches a complete area despite case, spaces, punctuation and a city prefix.');
$check($multi->resolveRoute('40526', null, ['village' => 'Gadobangkong'])['need_area_selection']
  && $multi->resolveRoute('40526', null, ['village' => 'tidak ada', 'district' => 'Ngamprah', 'city' => 'Bandung Barat'])['need_area_selection'],
  'Incomplete and unmatched checkout text return area options.');
$mapped = new ShippingRateService($db, [...$config, 'originDestinationId' => '81', 'destinationIds' => ['40526' => '92']], $multiTransport);
$check($mapped->getRates('40526', 450, 'jne')['destination_id'] === 92
  && $mapped->getRates('40526', 450, 'jne', 91)['destination_id'] === 91 && count($multiCalls) === 4,
  'The explicit ID overrides the configuration map while both paths use cached tariffs.');
try
{
  $multi->getRates('40139', 450, 'jne');
  throw new RuntimeException('An unknown postcode was accepted.');
}
catch (HttpException $error)
{
  $check($error->errorCode === 'SHIPPING_DESTINATION_UNRESOLVED' && $error->status === 422,
    'Provider 404 becomes a missing-postcode validation error.');
}
$db->exec("UPDATE cache_ongkir SET kedaluwarsa_pada = UTC_TIMESTAMP() - INTERVAL 1 DAY WHERE kode_pos_tujuan = '40135'");
$check($rates->getCachedRates('40135', 1001, 'jne') === null && $calls === 2,
  'Checkout cannot confirm an expired estimate or refresh the price inside its transaction.');
foreach ([401 => 'SHIPPING_PROVIDER_AUTH', 422 => 'SHIPPING_PROVIDER_REQUEST', 200 => 'SHIPPING_PROVIDER_RESPONSE'] as $status => $code)
{
  $failed = new ShippingRateService($db, [...$config, 'rajaOngkirKey' => 'fixture-provider-error', 'destinationIds' => ['40137' => '44']],
    static fn (): array => ['status' => $status, 'body' => $status === 200 ? ['data' => [['unexpected' => true]]] : null]);
  try
  {
    $failed->getRates('40137', 450, 'jne');
    throw new RuntimeException('Invalid provider response was accepted.');
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code && $failed->getCachedRates('40137', 450, 'jne') === null,
      'The provider error stays distinct and is never cached as a tariff.');
  }
}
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
$db->prepare("UPDATE pengiriman SET kode_kurir = 'J&T Express · EZ', status_pengiriman = 'DALAM_PENGIRIMAN',
  waktu_diserahkan_ke_kurir = UTC_TIMESTAMP() WHERE id = ?")->execute([$saved['id']]);
$tracked = 0;
$transport = static function (string $method, string $url) use (&$tracked, $check): array
{
  $tracked++;
  $check($method === 'GET' && str_starts_with($url, 'https://api.binderbyte.com/v1/track?'), 'Tracking calls the approved BinderByte host.');
  parse_str(parse_url($url, PHP_URL_QUERY), $query);
  $check($query['courier'] === 'jnt' && $query['awb'] === 'RESI-COD-UJI',
    'Tracking sends the canonical BinderByte courier and the original waybill.');
  return ['status' => 200, 'body' => ['status' => 200, 'data' => [
    'summary' => ['awb' => 'RESI-COD-UJI', 'status' => 'DELIVERED'],
    'history' => [['date' => '2026-12-04 14:00:00', 'desc' => 'Paket diantar', 'location' => 'Bandung']],
  ]]];
};
$tracker = new ShipmentTrackingService($db, $config, (int) $saved['akun_pengguna_id'], $transport);
$pending = $tracker->trackWaybill('RESI-COD-UJI', 'JNT');
$check($pending['source'] === 'pending' && $pending['carrierStatus'] === null && str_contains($pending['message'], 'enam jam') && $tracked === 0,
  'A new parcel does not trigger a request during the first six hours.');
$db->prepare("UPDATE pengiriman SET status_pengiriman = 'TERKIRIM' WHERE id = ?")->execute([$saved['id']]);
$internal = $tracker->trackWaybill('RESI-COD-UJI', 'J&T Express · EZ');
$check($internal['trackingStatus'] === 'DELIVERED' && $internal['carrierStatus'] === null && $tracked === 0,
  'A delivery recorded by the store is not attributed to BinderByte.');
$db->prepare("UPDATE pengiriman SET status_pengiriman = 'DALAM_PENGIRIMAN', waktu_diserahkan_ke_kurir = UTC_TIMESTAMP() - INTERVAL 7 HOUR,
  terakhir_dilacak_pada = UTC_TIMESTAMP() - INTERVAL 2 HOUR, riwayat_pelacakan_json = '[]' WHERE id = ?")->execute([$saved['id']]);
$check($tracker->trackWaybill('RESI-COD-UJI', 'J&T')['source'] === 'database_cooldown' && $tracked === 0,
  'A recent successful tracking lookup respects the four-hour cooldown.');
$db->prepare('UPDATE pengiriman SET terakhir_dilacak_pada = UTC_TIMESTAMP() - INTERVAL 5 HOUR WHERE id = ?')->execute([$saved['id']]);
try
{
  (new ShipmentTrackingService($db, $config, (int) $saved['akun_pengguna_id'],
    static fn (): array => ['status' => 404, 'body' => ['message' => 'Tracking not found']]))->trackWaybill('RESI-COD-UJI', 'jnt');
  throw new RuntimeException('A tracking reference unknown to the carrier was accepted.');
}
catch (HttpException $error)
{
  $check($error->errorCode === 'TRACKING_NOT_READY' && str_contains($error->getMessage(), 'belum terbaca'),
    'The tracking service explains why an unreadable reference has no history.');
}
foreach ([[400, 400, 'Credit tidak cukup', 'SHIPPING_QUOTA'], [200, 403, 'API key invalid', 'SHIPPING_ACCESS_UNAVAILABLE'],
  [503, 503, 'Maintenance', 'SHIPPING_UNAVAILABLE']] as [$httpStatus, $bodyStatus, $message, $expected])
{
  try
  {
    (new ShipmentTrackingService($db, $config, (int) $saved['akun_pengguna_id'], static fn (): array =>
      ['status' => $httpStatus, 'body' => ['status' => $bodyStatus, 'message' => $message]]))->trackWaybill('RESI-COD-UJI', 'jnt');
    throw new RuntimeException('A BinderByte failure was accepted.');
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $expected, 'BinderByte failure maps to ' . $expected . '.');
  }
}
$check($tracker->trackWaybill('RESI-COD-UJI', 'jnt')['source'] === 'api' && $tracked === 1,
  'One provider call writes the latest final status and history.');
$final = $tracker->trackWaybill('RESI-COD-UJI', 'jnt');
$check($final['source'] === 'database_final' && $final['carrierStatus'] === 'DELIVERED'
  && $final['history'][0]['location'] === 'Bandung' && $tracked === 1,
  'Terminal tracking returns durable history without another provider call.');
try
{
  (new ShipmentTrackingService($db, $config, 0, $transport))->trackWaybill('RESI-COD-UJI', 'jnt');
  throw new RuntimeException('A different account accessed the tracking record.');
}
catch (HttpException $error)
{
  $check($error->status === 404 && $tracked === 1, 'Account isolation protects tracking and its API quota.');
}
try
{
  $tracker->trackWaybill('RESI-COD-UJI', 'jnt_cargo');
  throw new RuntimeException('A shipment from a different courier matched.');
}
catch (HttpException $error)
{
  $check($error->status === 404 && $tracked === 1, 'J&T Cargo does not match a J&T Express shipment.');
}
foreach (['JNE Express' => 'jne', 'SiCepat Ekspres' => 'sicepat', 'POS Indonesia' => 'pos', 'J&T Cargo' => 'jnt_cargo'] as $label => $code)
{
  $check(\RylvaGreen\Domain\Orders\TrackingCourier::code($label) === $code, 'Maps courier label ' . $label . '.');
}
echo json_encode(['shippingChecks' => $checks], JSON_THROW_ON_ERROR) . PHP_EOL;
