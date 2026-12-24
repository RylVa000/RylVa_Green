<?php
declare(strict_types=1);

use RylvaGreen\Domain\Notifications\BusinessNotifications;
use RylvaGreen\Infrastructure\Mail\BusinessMailWorker;
use RylvaGreen\Infrastructure\Mail\MailTransportInterface;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);

$db->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'SuperAdmin Kedua', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");

$customer = $db->query("SELECT id, email FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superA = $db->query("SELECT id, email FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superB = $db->query("SELECT id, email FROM akun_pengguna WHERE email = 'recovery-owner@auth.example.test'")->fetch(PDO::FETCH_ASSOC);

$passed = 0;
$assert = static function (bool $cond, string $label) use (&$passed): void
{
  if (!$cond)
  {
    throw new RuntimeException('Assertion failed: ' . $label);
  }
  $passed++;
};

// 1. Uji klasifikasi error non-sensitif (tidak membocorkan kredensial/host)
$assert(BusinessMailWorker::classifyError(new RuntimeException('SMTP Error: 421 4.7.0 Too many connections')) === 'SMTP_RATE_LIMITED', 'classify 421 rate limit');
$assert(BusinessMailWorker::classifyError(new RuntimeException('550 5.4.5 Daily user sending quota exceeded')) === 'SMTP_RATE_LIMITED', 'classify quota exceeded');
$assert(BusinessMailWorker::classifyError(new RuntimeException('SMTP Error: Could not authenticate. 535')) === 'SMTP_AUTH_FAILED', 'classify auth failed');
$assert(BusinessMailWorker::classifyError(new RuntimeException('SMTP connect() failed: Connection timed out')) === 'SMTP_CONNECT_FAILED', 'classify connect timeout');
$assert(BusinessMailWorker::classifyError(new RuntimeException('550 5.1.1 User unknown in recipient table')) === 'SMTP_RECIPIENT_REJECTED', 'classify recipient rejected');
$assert(BusinessMailWorker::classifyError(new RuntimeException('Application URL unavailable.')) === 'APP_URL_INVALID', 'classify invalid app url');
$assert(BusinessMailWorker::classifyError(new RuntimeException('Unknown failure')) === 'BUSINESS_MAIL_DELIVERY_FAILED', 'classify generic fallback');

// 2. Uji pengiriman sukses -> TERKIRIM & menyertakan waktu WIB
$sent = [];
$okTransport = new class ($sent) implements MailTransportInterface
{
  public function __construct(public array &$sent)
  {
  }
  public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void
  {
    $this->sent[] = ['to' => $recipient, 'subject' => $subject, 'body' => $body];
  }
};
$notif = new BusinessNotifications($db);
$notif->publish($customer, 'test-ok-1', 'N_06', 'Pembayaran berhasil', 'Pesanan uji dibayar.', '/pages/customer/order-detail.html?orderId=1', true);
$workerOk = new BusinessMailWorker($db, $okTransport, 'https://uat.rylvagreen.biz.id');
$assert($workerOk->deliverNext() === true, 'deliverNext sends pending email');
$assert(count($sent) === 1 && str_contains($sent[0]['body'], 'WIB'), 'email delivered with WIB timestamp');
$sentRow = $db->query("SELECT status_pengiriman_pesan FROM antrean_keluar WHERE kode_templat_notifikasi = 'N_06' ORDER BY id DESC LIMIT 1")->fetchColumn();
$assert($sentRow === 'TERKIRIM', 'outbox marked TERKIRIM');

// 3. Uji 6 email N_07 gagal permanen (rate limit) -> backoff 6 percobaan + deduplikasi menjadi HANYA 1 alert per SuperAdmin!
$failTransport = new class implements MailTransportInterface
{
  public function send(string $recipient, string $subject, string $body, string $messageId, ?string $htmlBody = null): void
  {
    throw new RuntimeException('SMTP Error: 421 4.7.0 Too many rapid connections from secret-host.internal');
  }
};
for ($i = 1; $i <= 6; $i++)
{
  $target = $i <= 2 ? $customer : ($i <= 4 ? $superA : $superB);
  $notif->publish($target, 'test-n07-burst-' . $i, 'N_07', 'Status pesanan diperbarui', 'Koreksi uji ' . $i, '/pages/staff/orders-queue.html?order=RV-UJI-' . $i, true);
}
// Simulasikan 5 percobaan sudah berlalu -> percobaan ke-6 menjadikan semuanya GAGAL_PERMANEN
$db->exec("UPDATE antrean_keluar SET jumlah_percobaan_kirim = 5, waktu_percobaan_berikutnya = DATE_SUB(UTC_TIMESTAMP(), INTERVAL 1 MINUTE)
  WHERE kode_templat_notifikasi = 'N_07'");
$workerFail = new BusinessMailWorker($db, $failTransport, 'https://uat.rylvagreen.biz.id');
$countProcessed = 0;
while ($workerFail->deliverNext())
{
  $countProcessed++;
}
$assert($countProcessed === 6, 'all 6 N_07 messages processed on 6th attempt');
$failedRows = $db->query("SELECT status_pengiriman_pesan, pesan_kesalahan_terakhir FROM antrean_keluar WHERE kode_templat_notifikasi = 'N_07'")->fetchAll(PDO::FETCH_ASSOC);
$assert(count($failedRows) === 6, '6 N_07 outbox rows exist');
foreach ($failedRows as $row)
{
  $assert($row['status_pengiriman_pesan'] === 'GAGAL_PERMANEN', 'N_07 marked GAGAL_PERMANEN after 6th attempt');
  $assert($row['pesan_kesalahan_terakhir'] === 'SMTP_RATE_LIMITED', 'error classified safely as SMTP_RATE_LIMITED');
}

// Periksa deduplikasi alert SuperAdmin: meskipun 6 email gagal bersamaan, tiap SuperAdmin hanya menerima 1 alert N_18!
$alertsA = $db->query("SELECT judul_notifikasi, isi_ringkasan FROM notifikasi WHERE akun_pengguna_id = {$superA['id']} AND kode_notifikasi = 'N_18'")->fetchAll(PDO::FETCH_ASSOC);
$alertsB = $db->query("SELECT judul_notifikasi, isi_ringkasan FROM notifikasi WHERE akun_pengguna_id = {$superB['id']} AND kode_notifikasi = 'N_18'")->fetchAll(PDO::FETCH_ASSOC);
$assert(count($alertsA) === 1 && count($alertsB) === 1, 'deduplicated to 1 alert per SuperAdmin instead of 6');
$assert(str_contains($alertsA[0]['isi_ringkasan'], 'N-07') && str_contains($alertsA[0]['isi_ringkasan'], 'SMTP_RATE_LIMITED'), 'alert includes N-07 & safe error code');
$assert(!str_contains($alertsA[0]['isi_ringkasan'], 'secret-host.internal'), 'alert never leaks host or credentials');

// 4. Uji kegagalan percobaan ke-1 -> GAGAL_SEMENTARA dengan delay 120 detik (bukan langsung GAGAL_PERMANEN)
$notif->publish($customer, 'test-retry-1', 'N_03', 'Pesanan dibuat', 'Tagihan pesanan uji.', '/pages/customer/order-detail.html?orderId=99', true);
$assert($workerFail->deliverNext() === true, 'first failure handled');
$retryRow = $db->query("SELECT status_pengiriman_pesan, jumlah_percobaan_kirim, pesan_kesalahan_terakhir
  FROM antrean_keluar WHERE kode_templat_notifikasi = 'N_03' ORDER BY id DESC LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$assert($retryRow['status_pengiriman_pesan'] === 'GAGAL_SEMENTARA' && (int) $retryRow['jumlah_percobaan_kirim'] === 1
  && $retryRow['pesan_kesalahan_terakhir'] === 'SMTP_RATE_LIMITED', 'first failure stays GAGAL_SEMENTARA for retry');

echo json_encode(['passed' => $passed], JSON_THROW_ON_ERROR) . PHP_EOL;
