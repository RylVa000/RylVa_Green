<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAddressService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\BouquetCustomization\Services\BouquetOrders;
use RylvaGreen\Domain\Catalog\CartService;
use RylvaGreen\Domain\Orders\CheckoutService;
use RylvaGreen\Domain\Orders\DeliveryCalendar;
use RylvaGreen\Domain\Orders\DeliverySchedule;
use RylvaGreen\Domain\Orders\OrderFulfillment;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$db = authFixtureConnection($fixture);
$db->exec(file_get_contents(dirname(__DIR__, 2) . '/database/migrations/0009_delivery_calendar.sql'));
$count = 0;
$check = static function (bool $ok, string $description) use (&$count): void
{
  if (!$ok)
  {
    throw new RuntimeException($description);
  }
  $count++;
};
$reject = static function (callable $action, string $code) use ($check): void
{
  try
  {
    $action();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Expected ' . $code . ' got ' . $error->errorCode);
    return;
  }
  throw new RuntimeException('Expected rejection ' . $code);
};
$row = static function (string $sql, array $values = []) use ($db): array
{
  $statement = $db->prepare($sql);
  $statement->execute($values);
  return $statement->fetch(PDO::FETCH_ASSOC) ?: [];
};
$staff = $row("SELECT * FROM akun_pengguna WHERE peran = 'ADMIN' LIMIT 1");
$owner = $row("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN' LIMIT 1");
$session = static fn (array $actor): string => $row("SELECT hash_id_sesi FROM sesi_login WHERE akun_pengguna_id = ?
  AND jenis_kanal_sesi = 'STAF' AND status_mfa_terverifikasi = 1 ORDER BY id LIMIT 1", [$actor['id']])['hash_id_sesi'];
$hash = $session($staff);
$superHash = $session($owner);
$calendar = new DeliveryCalendar($db);
$schedule = new DeliverySchedule($db);
$now = DeliverySchedule::now();
$date = $now->modify('+2 days')->format('Y-m-d');
$alternate = $now->modify('+3 days')->format('Y-m-d');
$third = $now->modify('+4 days')->format('Y-m-d');
$read = static fn (string $day): array => $calendar->read($staff, $hash, substr($day, 0, 7));
$mutate = static fn (string $action, array $input): array => $calendar->mutate($staff, $hash, $action, $input);
$slot = array_column($read($date)['slots'], null, 'code')['PAGI'];
$mutate('capacity', ['code' => 'PAGI', 'capacity' => 1, 'expectedCapacity' => $slot['capacity'], 'reason' => 'Batasi kapasitas untuk uji']);
$check($schedule->state()['slotDetails']['PAGI']['capacity'] === 1, 'Capacity appears in live checkout configuration.');
$mutate('capacity', ['code' => 'PAGI', 'date' => $date, 'capacity' => 0, 'expectedCapacity' => 1, 'reason' => 'Tutup pagi khusus tanggal uji']);
$update = $schedule->state();
$check($update['capacityByDate'][$date]['PAGI'] === 0 && $update['capacityByDate'][$alternate]['PAGI'] === 1
  && $update['slotDetails']['PAGI']['capacity'] === 1, 'Date override closes one day without changing the default or other dates.');
$reject(static fn () => $schedule->validate($date, 'PAGI', true), 'CUTOFF_CHANGED');
$reject(static fn () => $mutate('capacity', ['code' => 'PAGI', 'date' => $date, 'capacity' => 2,
  'expectedCapacity' => 1, 'reason' => 'Versi kuota tanggal lama']), 'CALENDAR_CONFLICT');
$mutate('capacity', ['code' => 'PAGI', 'date' => $date, 'capacity' => null, 'expectedCapacity' => 0, 'reason' => 'Kembali ke default']);
$check($schedule->state()['capacityByDate'][$date]['PAGI'] === 1, 'Reset restores the daily default on the selected date.');
$reject(static fn () => $mutate('capacity', ['code' => 'PAGI', 'capacity' => 2, 'expectedCapacity' => 999, 'reason' => 'Versi lama']), 'CALENDAR_CONFLICT');

$customer = (int) $row("SELECT akun_pengguna_id FROM pesanan ORDER BY id LIMIT 1")['akun_pengguna_id'];
$product = $row("SELECT id FROM produk WHERE jenis_produk = 'BUKET_KUSTOM' LIMIT 1")['id'];
$db->prepare("UPDATE produk SET jenis_penanganan = 'MUDAH_LAYU' WHERE id = ?")->execute([$product]);
$address = (new CustomerAddressService($db))->list($customer)[0]['id'];
$db->prepare('UPDATE alamat_pengguna SET titik_lintang = -6.9, titik_bujur = 107.6 WHERE id = ?')->execute([$address]);
$drafts = new BouquetOrders($db);
$recipe = $drafts->configurations()[0];
$cart = new CartService($db);
putenv('SHIPPING_RATES_ENABLED=false');
$checkout = new CheckoutService($db, $fixture['settings']['sessionSecret'], 'fixture', 'testing', 'sandbox');
$draft = ['productId' => $recipe['id'], 'quantity' => 1, 'selections' => ['rose' => 1], 'label' => '', 'theme' => '', 'message' => '', 'sender' => '', 'note' => 'Uji kalender'];
$save = static function (string $idempotencyKey) use ($drafts, $cart, $customer, $draft): array
{
  $quote = $drafts->quote($draft);
  $saved = $cart->saveBouquet($customer, ['draft' => $draft, 'revision' => $cart->read($customer)['revision'], 'lineId' => null,
    'idempotencyKey' => $idempotencyKey, 'unitPrice' => $quote['unitPrice'], 'version' => $quote['version']])['cart'];
  return ['revision' => $saved['revision'], 'items' => [['lineId' => $saved['items'][0]['lineId'], 'quantity' => 1]]];
};
$request = [...$save('652f4311-1111-4111-8111-000000000001'), 'addressId' => $address, 'date' => $date, 'slot' => 'PAGI',
  'serviceId' => 'SAME-DAY-UJI', 'method' => 'cod', 'gift' => []];
$quote = $checkout->quote($customer, $request);
$check($quote['signature'] !== null, 'Perishable bouquet can choose a scheduled slot.');
$placed = $checkout->place($customer, ['checkout' => $request, 'signature' => $quote['signature'], 'expires' => $quote['expires'], 'consent' => true],
  '652f4311-1111-4111-8111-000000000002');
$id = (int) $placed['orderId'];
$ref = $placed['orderNo'];
$check($schedule->state()['availability'][$date]['PAGI'] === 0, 'Slot is full after one real checkout.');
$request = [...$request, ...$save('652f4311-1111-4111-8111-000000000003')];
$reject(static fn () => $checkout->quote($customer, $request), 'CUTOFF_CHANGED');
$other = [...$request, 'date' => $alternate];
$quote = $checkout->quote($customer, $other);
$mutate('add', ['date' => $alternate, 'reason' => 'Libur operasional uji', 'version' => null, 'affected' => [], 'acknowledged' => false]);
$reject(static fn () => $checkout->place($customer, ['checkout' => $other, 'signature' => $quote['signature'], 'expires' => $quote['expires'], 'consent' => true],
  '652f4311-1111-4111-8111-000000000004'), 'CUTOFF_CHANGED');
$check(in_array($alternate, $schedule->state()['closedDates'], true), 'Closed date appears in checkout configuration.');
$reject(static fn () => $mutate('add', ['date' => $date, 'reason' => 'Libur uji pesanan', 'version' => null, 'affected' => [], 'acknowledged' => true]), 'CALENDAR_CONFLICT');
$mutate('add', ['date' => $date, 'reason' => 'Libur uji pesanan', 'version' => null, 'affected' => [$ref], 'acknowledged' => true]);
$reader = new OrderReader($db, true);
$detail = $reader->detail(null, $ref);
$check($detail['scheduleClosed'] && $reader->detail($customer, (string) $id)['scheduleClosed'], 'Closure visible in both staff and customer order detail.');
$check($reader->staffPage(['q' => $ref, 'tab' => 'attention'])['records'][0]['id'] === $ref, 'Affected order appears under staff attention.');
$orders = array_column($read($date)['orders'], null, 'id');
$check($orders[$ref]['affected'] && $orders[$ref]['editable'], 'Affected order is projected from real data.');
$notifications = static fn (string $title): int => (int) $row('SELECT COUNT(*) AS total FROM notifikasi n JOIN antrean_keluar a ON a.id = n.antrean_keluar_id
  WHERE n.akun_pengguna_id = ? AND n.judul_notifikasi = ? AND n.kode_notifikasi = ? AND a.kanal_pengiriman = ?', [$customer, $title, 'N_08', 'EMAIL'])['total'];
$check($notifications('Jadwal pengiriman perlu ditinjau') === 1, 'Customer notice and email are queued once.');
$entry = array_column($read($date)['dates'], null, 'date')[$date];
$mutate('edit', ['date' => $date, 'reason' => 'Keterangan libur diperbarui', 'version' => $entry['version'], 'affected' => [$ref], 'acknowledged' => true]);
$reject(static fn () => $mutate('reopen', ['date' => $date, 'reason' => 'Versi lama', 'version' => $entry['version'], 'affected' => [], 'acknowledged' => false]), 'CALENDAR_CONFLICT');
$check($notifications('Jadwal pengiriman perlu ditinjau') === 1, 'Editing closure does not send duplicate notices.');
$entry = array_column($read($alternate)['dates'], null, 'date')[$alternate];
$mutate('reopen', ['date' => $alternate, 'reason' => 'Buka kembali untuk pengiriman', 'version' => $entry['version'], 'affected' => [], 'acknowledged' => false]);
$check($checkout->quote($customer, $other)['signature'] !== null, 'Reopened date can be selected in checkout.');
$fulfillment = new OrderFulfillment($db);
$fulfillment->staff($staff, ['order' => $ref, 'action' => 'prepare', 'version' => $detail['version']]);
$detail = $reader->detail(null, $ref);
$reject(static fn () => $fulfillment->staff($staff, ['order' => $ref, 'action' => 'handoff', 'version' => $detail['version'], 'tracking' => 'UJI-RESA']), 'CALENDAR_CONFLICT');
$change = ['order' => $ref, 'version' => $detail['version'], 'date' => $alternate, 'slot' => 'PAGI', 'reason' => 'Pelanggan menyetujui jadwal baru',
  'channel' => 'WhatsApp', 'agreedAt' => DeliverySchedule::now()->format('Y-m-d\TH:i'), 'agreed' => true];
$reject(static fn () => $mutate('reschedule', [...$change, 'agreed' => false]), 'VALIDATION_FAILED');
$reject(static fn () => $mutate('reschedule', [...$change, 'channel' => 'Chat toko']), 'VALIDATION_FAILED');
$before = $row('SELECT biaya_pengiriman_rupiah, total_tagihan_rupiah, kode_kurir_pilihan, layanan_kurir_pilihan FROM pesanan WHERE id = ?', [$id]);
$mutate('reschedule', $change);
$check($row('SELECT biaya_pengiriman_rupiah, total_tagihan_rupiah, kode_kurir_pilihan, layanan_kurir_pilihan FROM pesanan WHERE id = ?', [$id]) === $before,
  'Reschedule preserves carrier, shipping charge and original total.');
$check($row('SELECT waktu_target_selesai FROM produksi_buket_pesanan WHERE pesanan_id = ?', [$id])['waktu_target_selesai'] === $schedule->productionTarget($alternate, 'PAGI'),
  'Pending bouquet production deadline follows the new delivery slot.');
$detail = $reader->detail($customer, (string) $id);
$check($detail['deliveryDate'] === $alternate && !$detail['scheduleClosed'] && in_array('Jadwal pengiriman diperbarui', array_column($detail['history'], 'title'), true),
  'Customer sees new date and history of schedule change.');
$check($notifications('Jadwal pengiriman diperbarui') === 1 && $row("SELECT COUNT(*) AS total FROM catatan_pesanan
  WHERE pesanan_id = ? AND jenis_catatan = 'PERSETUJUAN_PELANGGAN' AND kanal_komunikasi = 'WhatsApp'", [$id])['total'] == 1, 'Customer confirmation and consent record persisted.');
$reject(static fn () => $mutate('reschedule', $change), 'CALENDAR_CONFLICT');
$reject(static fn () => $checkout->quote($customer, $other), 'CUTOFF_CHANGED');
$check($schedule->state()['availability'][$alternate]['PAGI'] === 0, 'Rescheduled order occupies destination capacity.');
$unscheduled = $row("SELECT nomor_pesanan, versi_kunci_optimis FROM pesanan WHERE tanggal_pengiriman IS NULL AND status_pesanan = 'SEDANG_DISIAPKAN' ORDER BY id LIMIT 1");
$selection = $calendar->read($staff, $hash, substr($third, 0, 7), $unscheduled['nomor_pesanan'])['selectedOrder'];
$check($selection['date'] === null && $selection['editable'], 'Staff can open a paid or committed order without a schedule.');
$mutate('reschedule', ['order' => $unscheduled['nomor_pesanan'], 'version' => (int) $unscheduled['versi_kunci_optimis'],
  'date' => $third, 'slot' => '', 'reason' => 'Pelanggan menyepakati tanggal pengiriman', 'channel' => 'Telepon',
  'agreedAt' => DeliverySchedule::now()->format('Y-m-d\TH:i'), 'agreed' => true]);
$check($reader->detail(null, $unscheduled['nomor_pesanan'])['deliveryDay'] === $third, 'Unscheduled durable order can receive an agreed delivery date.');
$reject(static fn () => $mutate('add', ['date' => $now->modify('-1 day')->format('Y-m-d'), 'reason' => 'Tanggal lampau', 'version' => null,
  'affected' => [], 'acknowledged' => false]), 'VALIDATION_FAILED');
$super = $calendar->read($owner, $superHash, substr($alternate, 0, 7));
$check(in_array('Jadwal pesanan ' . $ref . ' diperbarui', array_column($super['history'], 'action'), true), 'SuperAdmin can see schedule audit history.');
$check((new AuditChainVerifier($db))->verify()['valid'], 'Audit chain remains valid.');
if (in_array('--browser', $argv, true))
{
  $mutate('add', ['date' => $alternate, 'reason' => 'Penutupan untuk pengujian browser', 'version' => null, 'affected' => [$ref], 'acknowledged' => true]);
  file_put_contents($fixture['directory'] . '/delivery-calendar-fixture.json', json_encode(['order' => $ref, 'date' => $alternate, 'newDate' => $third], JSON_THROW_ON_ERROR));
}
echo json_encode(['passed' => true, 'count' => $count], JSON_THROW_ON_ERROR) . PHP_EOL;
