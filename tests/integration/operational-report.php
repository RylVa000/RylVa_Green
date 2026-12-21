<?php
declare(strict_types=1);

use RylvaGreen\Domain\Orders\DeliverySchedule;
use RylvaGreen\Domain\Orders\OperationalReport;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$db = authFixtureConnection($fixture);
$report = new OperationalReport($db);
$checks = 0;
$check = static function (bool $ok, string $message) use (&$checks): void
{
  if (!$ok)
  {
    throw new RuntimeException($message);
  }
  $checks++;
};
$now = DeliverySchedule::now();
$start = $now->modify('-1 day')->format('Y-m-d');
$end = $now->modify('+7 days')->format('Y-m-d');
$data = $report->read(['start' => $start, 'end' => $end], 'ADMIN');
$check($data['role'] === 'ADMIN' && $data['start'] === $start && $data['end'] === $end, 'Report returns explicit period and role.');
$refs = array_column($data['orders'], 'id');
$check(count($refs) === count(array_unique($refs)) && count($refs) > 0, 'Orders are not multiplied by their items.');
$jobs = array_column($data['production'], null, 'id');
$job = $db->query('SELECT id, status_produksi_buket, nomor_instruksi_kerja FROM produksi_buket_pesanan ORDER BY id LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$check(isset($jobs[$job['id']]) && $jobs[$job['id']]['code'] === $job['nomor_instruksi_kerja'] && $jobs[$job['id']]['status'] === 'complete', 'Completed production comes from persisted jobs.');
$material = $db->query("SELECT b.id, s.jumlah_stok_saldo, s.jumlah_stok_dialokasikan, s.lokasi_stok_id
  FROM bahan_produksi b JOIN stok_bahan_produksi s ON b.id = s.bahan_produksi_id WHERE b.nama_bahan = 'Mawar uji buket'")->fetch(PDO::FETCH_ASSOC);
$found = array_values(array_filter($data['inventory'], static fn (array $item): bool => $item['type'] === 'bahan'
  && $item['entityId'] === (string) $material['id'] && $item['locationId'] === (string) $material['lokasi_stok_id']))[0];
$check($found['balance'] === (float) $material['jumlah_stok_saldo'] && $found['held'] === (float) $material['jumlah_stok_dialokasikan'], 'Material saldo and allocation match the database.');
$product = array_values(array_filter($data['inventory'], static fn (array $item): bool => $item['code'] === 'QUICK-UJI-1'))[0];
$check($product['balance'] === 8.0 && $product['available'] === 8.0, 'Variant stock comes from its location ledger.');
$check(!in_array('BUKET-UJI', array_column($data['inventory'], 'code'), true), 'Made-to-order bouquets are not reported as unstocked finished goods.');
$check(count(array_filter($data['movements'], static fn (array $item): bool => $item['type'] === 'produk' && $item['code'] === 'QUICK-UJI-1' && $item['amount'] === 8.0)) === 1,
  'Stock receipt exists in the movement report.');
$check(count(array_filter($data['movements'], static fn (array $item): bool => $item['type'] === 'bahan' && $item['amount'] < 0)) > 0, 'Production consumption is present in the material ledger.');
$batch = $db->query('SELECT id, tanggal_kedaluwarsa, saldo, dialokasikan FROM batch_bahan_produksi WHERE saldo > dialokasikan ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$db->prepare('UPDATE batch_bahan_produksi SET tanggal_kedaluwarsa = ? WHERE id = ?')->execute([$now->modify('-1 day')->format('Y-m-d'), $batch['id']]);
try
{
  $withExpiry = $report->read(['start' => $start, 'end' => $end], 'ADMIN');
  $expired = array_values(array_filter($withExpiry['inventory'], static fn (array $item): bool => $item['type'] === 'bahan'
    && $item['locationId'] === $found['locationId'] && $item['code'] === $found['code']))[0];
  $check($expired['expired'] === (float) $batch['saldo'] - (float) $batch['dialokasikan']
    && $expired['available'] === round($found['available'] - $expired['expired'], 2), 'Expired free material is excluded from availability.');
}
finally
{
  $db->prepare('UPDATE batch_bahan_produksi SET tanggal_kedaluwarsa = ? WHERE id = ?')->execute([$batch['tanggal_kedaluwarsa'], $batch['id']]);
}
$order = $db->query('SELECT id, nomor_pesanan, tanggal_pengiriman FROM pesanan ORDER BY id DESC LIMIT 1')->fetch(PDO::FETCH_ASSOC);
$tomorrow = $now->modify('+1 day')->format('Y-m-d');
$db->prepare('UPDATE pesanan SET tanggal_pengiriman = ? WHERE id = ?')->execute([$tomorrow, $order['id']]);
try
{
  $scheduled = $report->read(['start' => $tomorrow, 'end' => $tomorrow], 'ADMIN');
  $scheduledOrder = array_column($scheduled['orders'], null, 'id')[$order['nomor_pesanan']];
  $check($scheduledOrder['delivery'] === $tomorrow && $scheduledOrder['created'] !== $tomorrow, 'The delivery-date basis includes orders created on other dates.');
}
finally
{
  $db->prepare('UPDATE pesanan SET tanggal_pengiriman = ? WHERE id = ?')->execute([$order['tanggal_pengiriman'], $order['id']]);
}
$empty = $report->read(['start' => '2000-01-01', 'end' => '2000-01-01'], 'SUPERADMIN');
$check(!$empty['orders'] && !$empty['movements'] && !$empty['production'] && $empty['inventory'] === $data['inventory'],
  'An empty historical period preserves the independent current stock snapshot.');
try
{
  $report->read(['start' => '2026-02-30', 'end' => '2026-03-01'], 'ADMIN');
  throw new RuntimeException('Invalid dates must be rejected.');
}
catch (HttpException $error)
{
  $check($error->errorCode === 'VALIDATION_FAILED', 'Invalid dates are rejected.');
}
echo json_encode(['passed' => true, 'count' => $checks], JSON_THROW_ON_ERROR);
