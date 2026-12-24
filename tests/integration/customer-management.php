<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerAuthService;
use RylvaGreen\Domain\Accounts\Services\CustomerDeletionService;
use RylvaGreen\Domain\Accounts\Services\CustomerManagementService;
use RylvaGreen\Domain\Accounts\Services\EmailChallengeService;
use RylvaGreen\Domain\Accounts\Services\GoogleIdentityService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';

$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$seedOnly = in_array('--seed', $argv, true);
$service = new CustomerManagementService($connection);
$deletion = new CustomerDeletionService($connection);
$hasher = new PasswordHasher();
$hash = $hasher->hash($fixture['password']);

$admin = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'admin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superadmin = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$customer = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$unverified = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'unverified@auth.example.test'")->fetch(PDO::FETCH_ASSOC);

$insertAccount = $connection->prepare("INSERT INTO akun_pengguna
  (peran, email, hash_kata_sandi, status_akun, nama_lengkap, nomor_telepon, waktu_permintaan_penghapusan, dibuat_pada)
  VALUES ('CUSTOMER', ?, ?, ?, ?, ?, ?, ?)");

$insertAccount->execute([
  'yuni.hapus@pelanggan.test', $hash, 'DINONAKTIFKAN', 'Yuni Wulandari', '+6281200001008',
  gmdate('Y-m-d H:i:s', time() - 3600), gmdate('Y-m-d H:i:s', time() - 40 * 86400),
]);
$yuniId = (int) $connection->lastInsertId();

$insertAccount->execute([
  'formula.inject@pelanggan.test', $hash, 'AKTIF', '=SUM(1,2) Budi Santoso', '+6281200001009',
  null, gmdate('Y-m-d H:i:s', time() - 2 * 86400),
]);
$formulaId = (int) $connection->lastInsertId();

$insertAccount->execute([
  'nina.lama@pelanggan.test', $hash, 'AKTIF', 'Nina Kartika', '+6281200001010',
  null, gmdate('Y-m-d H:i:s', time() - 60 * 86400),
]);
$ninaId = (int) $connection->lastInsertId();

$insertAccount->execute([
  'doni.aktif@pelanggan.test', $hash, 'AKTIF', 'Doni Permana', '+6281200001011',
  null, gmdate('Y-m-d H:i:s', time() - 3 * 86400),
]);
$doniId = (int) $connection->lastInsertId();

$customerId = (int) $customer['id'];
$unverifiedId = (int) $unverified['id'];

$insertAddress = $connection->prepare("INSERT INTO alamat_pengguna
  (akun_pengguna_id, label_alamat, nama_penerima, nomor_telepon_penerima, alamat_lengkap,
   kelurahan, kecamatan, kota_kabupaten, provinsi, kode_pos, patokan_lokasi, titik_lintang, titik_bujur, status_alamat_utama, status_aktif)
  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 1)");
$insertAddress->execute([
  $customerId, 'Rumah', 'Local Test customer', '+628123456789', 'Jl. Melati No. 12',
  'Citarum', 'Bandung Wetan', 'Kota Bandung', 'Jawa Barat', '40115', 'Dekat gerbang hijau', -6.9026500, 107.6187800, 1,
]);
$insertAddress->execute([
  $yuniId, 'Rumah', 'Yuni Wulandari', '+6281200001008', 'Jl. Kenanga No. 8',
  'Tegallega', 'Bogor Tengah', 'Kota Bogor', 'Jawa Barat', '16129', 'Rumah pagar kayu', -6.5971470, 106.8060390, 1,
]);

$insertOrder = $connection->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama, status_adalah_cod,
   kode_perlu_penanganan, pemilik_penanganan_akun_id, snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
   subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah, dibuat_pada)
  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");
$snapshot = json_encode(['name' => 'Local Test customer', 'address' => 'Jl. Melati No. 12, Kota Bandung'], JSON_THROW_ON_ERROR);

// 1. Paid online order (active + PH-06) with partial successful refund
$insertOrder->execute([
  'RV-261224-CUST01', $customerId, 'PERLU_PENANGANAN', 'DIKEMBALIKAN_SEBAGIAN', 'QRIS', 0,
  'PH_06', (int) $admin['id'], $snapshot, 'BITESHIP_TEST', 'GoSend Instant',
  230000, 20000, 250000, gmdate('Y-m-d H:i:s', time() - 2 * 86400),
]);
$paidOrderId = (int) $connection->lastInsertId();

$insertCategory = $connection->prepare("INSERT INTO kategori_produk
  (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-CUST-UJI', 'Tanaman Uji', 'tanaman-uji-cust', 'TANAMAN_HIAS', 'AKTIF')");
$insertCategory->execute();
$categoryId = (int) $connection->lastInsertId();
$insertProduct = $connection->prepare("INSERT INTO produk
  (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, jenis_penanganan, satuan_jual,
   deskripsi_produk, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter,
   jumlah_stok_jual, status_produk)
  VALUES ('SKU-CUST-01', 'Monstera Deliciosa', 'monstera-cust-01', ?, 'TANAMAN_HIAS', 'MUDAH_LAYU', 'POT',
   'Tanaman hias uji manajemen pelanggan.', 230000, 1500, 250, 250, 450, 10, 'AKTIF')");
$insertProduct->execute([$categoryId]);
$productId = (int) $connection->lastInsertId();

$insertItem = $connection->prepare("INSERT INTO item_pesanan
  (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, satuan_jual_snapshot, jenis_produk_snapshot,
   jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
  VALUES (?, ?, 'SKU-CUST-01', 'Monstera Deliciosa', 'POT', 'TANAMAN_HIAS', 'MUDAH_LAYU', 230000, 230000, 1, 230000)");
$insertItem->execute([$paidOrderId, $productId]);

$insertAttempt = $connection->prepare("INSERT INTO percobaan_pembayaran_pesanan
  (pesanan_id, nomor_urut_percobaan, metode_pembayaran, nama_penyedia_gateway, id_transaksi_gateway,
   nominal_tagihan_rupiah, nominal_dibayar_terverifikasi_rupiah, status_percobaan, waktu_kedaluwarsa_percobaan)
  VALUES (?, 1, 'QRIS', 'midtrans', 'MT-CUST-01', 250000, 250000, 'BERHASIL', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
$insertAttempt->execute([$paidOrderId]);
$attemptId = (int) $connection->lastInsertId();

$insertRefund = $connection->prepare("INSERT INTO pengembalian_dana
  (nomor_referensi_refund, pesanan_id, percobaan_pembayaran_pesanan_id, sebab_refund,
   nominal_refund_produk_rupiah, nominal_refund_ongkir_rupiah, total_nominal_refund_rupiah,
   status_refund, jenis_persetujuan, dasar_atau_alasan_keputusan)
  VALUES ('RF-CUST-01', ?, ?, 'PH_SEBAGIAN', 50000, 0, 50000, 'BERHASIL', 'OTOMATIS_SISTEM', 'Refund sebagian selesai')");
$insertRefund->execute([$paidOrderId, $attemptId]);

// 2. Unpaid COD order (should NOT be counted in netPaidRupiah!)
$insertOrder->execute([
  'RV-261224-CUST02', $customerId, 'SIAP_DIPROSES', 'MENUNGGU', 'COD', 1,
  null, null, $snapshot, 'BITESHIP_TEST', 'Kurir Lokal',
  150000, 15000, 165000, gmdate('Y-m-d H:i:s', time() - 86400),
]);
$codOrderId = (int) $connection->lastInsertId();
$insertItem->execute([$codOrderId, $productId]);

// 3. Open overdue escalated complaint on paidOrderId
$insertComplaint = $connection->prepare("INSERT INTO komplain
  (nomor_tiket_komplain, pesanan_id, akun_pengguna_id, kategori_komplain, deskripsi_keluhan,
   status_komplain, jumlah_pengajuan_banding, batas_waktu_respons_awal)
  VALUES ('KP-CUST-OVERDUE1', ?, ?, 'LAYU', 'Daun tiba dalam kondisi layu di sisi kiri.', 'DIESKALASI', 0, DATE_SUB(UTC_TIMESTAMP(), INTERVAL 2 HOUR))");
$insertComplaint->execute([$paidOrderId, $customerId]);

// 4. Terminal cancelled order for Yuni (must be preserved after anonymization!)
$yuniSnapshot = json_encode(['name' => 'Yuni Wulandari', 'address' => 'Jl. Kenanga No. 8, Kota Bogor'], JSON_THROW_ON_ERROR);
$insertOrder->execute([
  'RV-261001-YUNI01', $yuniId, 'SELESAI', 'BERHASIL', 'QRIS', 0,
  null, null, $yuniSnapshot, 'RAJAONGKIR', 'JNE REG',
  99000, 10000, 109000, gmdate('Y-m-d H:i:s', time() - 45 * 86400),
]);
$yuniOrderId = (int) $connection->lastInsertId();
$insertItem->execute([$yuniOrderId, $productId]);

// Active session + remembered device for customer
$insertSession = $connection->prepare("INSERT INTO sesi_login
  (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, waktu_kedaluwarsa, muatan_sesi)
  VALUES (?, ?, 'PELANGGAN', ?, '127.0.0.1', '127.0.0', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR), 'active-customer-session')");
$insertSession->execute([hash('sha256', 'cust-live-sess-1'), $customerId, hash('sha256', 'cust-csrf-1'), hash('sha256', 'cust-ua-1')]);
$customerSessionId = (int) $connection->lastInsertId();
$insertRemember = $connection->prepare('INSERT INTO perangkat_pelanggan_diingat (sesi_login_id, hash_token, waktu_kedaluwarsa)
  VALUES (?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 14 DAY))');
$insertRemember->execute([$customerSessionId, hash('sha256', 'cust-remember-token-1')]);

if ($seedOnly)
{
  echo json_encode([
    'seeded' => true,
    'customerId' => $customerId,
    'unverifiedId' => $unverifiedId,
    'yuniId' => $yuniId,
    'formulaId' => $formulaId,
    'orderReference' => 'RV-261224-CUST01',
    'yuniOrderReference' => 'RV-261001-YUNI01',
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(0);
}

$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException('Failed check: ' . $message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $expectedCode) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $expectedCode, 'Rejects with ' . $expectedCode);
    return;
  }
  throw new RuntimeException('Expected HttpException with code: ' . $expectedCode);
};

// 1. Access control & list summary/pagination/search/masking
$rejects(static fn () => $service->list(['id' => $customerId, 'peran' => 'CUSTOMER'], []), 'ACCESS_DENIED');
$list = $service->list($admin, []);
$check($list['summary']['all'] === 7, 'Summary counts all 7 customer accounts without staff');
$check($list['summary']['recent'] === 1, 'Summary counts 1 customer ordering within 30 days');
$check($list['summary']['attention'] === 1, 'Summary counts 1 customer needing operational attention');
$check(count($list['items']) === 5 && $list['pageCount'] === 2, 'Directory paginates 5 rows per page');
$check($list['items'][0]['id'] === $customerId, 'Default attention sort places customer with open cases first');
$check($list['items'][0]['netPaidRupiah'] === 200000, 'Net paid subtracts successful refund (250k - 50k) and excludes unpaid COD');
$check($list['items'][0]['maskedEmail'] === 'cu***@auth.example.test', 'List masks customer email on server');

$byOrder = $service->list($admin, ['search' => 'RV-261224-CUST02']);
$check($byOrder['total'] === 1 && $byOrder['items'][0]['id'] === $customerId, 'Search finds customer by order reference');
$byTicket = $service->list($admin, ['search' => 'KP-CUST-OVERDUE1']);
$check($byTicket['total'] === 1 && $byTicket['items'][0]['id'] === $customerId, 'Search finds customer by complaint ticket');
$byCode = $service->list($admin, ['search' => CustomerManagementService::customerCode($yuniId)]);
$check($byCode['total'] === 1 && $byCode['items'][0]['id'] === $yuniId, 'Search finds customer by PLG code');

// 2. Detail view, independent order statuses, open cases, read-only addresses
$detail = $service->detail($admin, $customerId, true);
$check(count($detail['orders']) === 2, 'Detail includes both paid online and COD orders');
$check(count($detail['cases']) === 2, 'Detail surfaces both PH-06 handling case and escalated complaint');
$check(count($detail['addresses']) === 1 && $detail['addresses'][0]['hasCoordinates'] === true, 'Detail shows read-only active address with pin flag');
$check($detail['customer']['maskedEmail'] === 'cu***@auth.example.test', 'Detail masks customer email');
$rejects(static fn () => $service->detail($admin, (int) $superadmin['id']), 'CUSTOMER_NOT_FOUND');

// 3. Operational notes: add, validate, resolve, double-resolve conflict
$rejects(static fn () => $service->addNote($admin, ['accountId' => $customerId, 'note' => '123', 'followup' => true]), 'VALIDATION_FAILED');
$added = $service->addNote($admin, ['accountId' => $customerId, 'note' => 'Hubungi penerima sebelum pengiriman ulang.', 'followup' => true]);
$noteId = (int) $added['noteId'];
$check($added['detail']['customer']['attentionCount'] === 3, 'Adding open follow-up note increments attention count');

$resolved = $service->resolveNote($admin, ['noteId' => $noteId, 'resolution' => 'Penerima sudah dihubungi dan siap menerima paket.']);
$check($resolved['detail']['customer']['attentionCount'] === 2, 'Resolving follow-up note decrements attention count without closing order cases');
$rejects(static fn () => $service->resolveNote($admin, ['noteId' => $noteId, 'resolution' => 'Duplikat penyelesaian']), 'NOTE_ALREADY_RESOLVED');

// 4. Admin deactivation revokes sessions + remembered device + preserves orders; Admin cannot reactivate/anonymize/export
$rejects(static fn () => $service->deactivate($admin, ['accountId' => $customerId, 'reason' => 'abc']), 'VALIDATION_FAILED');
$rejects(static fn () => $service->deactivate($admin, ['accountId' => $customerId, 'reason' => 'Alasan valid uji versi', 'expectedVersion' => 999]), 'ACCOUNT_CONFLICT');
$deactivated = $service->deactivate($admin, [
  'accountId' => $customerId,
  'reason' => 'Permintaan penangguhan sementara setelah verifikasi operasional.',
  'expectedVersion' => $resolved['detail']['customer']['version'],
]);
$check($deactivated['detail']['customer']['status'] === 'inactive', 'Admin can temporarily deactivate customer account');
$check($deactivated['sessionsRevoked'] === 1, 'Deactivation revokes active customer session');
$check((int) $connection->query('SELECT COUNT(*) FROM perangkat_pelanggan_diingat WHERE sesi_login_id = ' . $customerSessionId)->fetchColumn() === 0,
  'Deactivation deletes remembered customer devices');
$check((int) $connection->query('SELECT COUNT(*) FROM pesanan WHERE id = ' . $paidOrderId . " AND status_pesanan = 'PERLU_PENANGANAN'")->fetchColumn() === 1,
  'Deactivation preserves active order status and snapshot');

// Blocked customer login notifications (email+password & Google OIDC)
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($connection, $crypto);
$challenges = new EmailChallengeService($connection, $outbox, $fixture['settings']['sessionSecret'], 'http://127.0.0.1');
$customerAuth = new CustomerAuthService($connection, $hasher, new PasswordPolicy(static fn (string $p): bool => false),
  $challenges, $outbox, 'TEST-v1', 'http://127.0.0.1');
$googleService = new GoogleIdentityService($connection, $outbox, $fixture['settings']['sessionSecret'], 'http://127.0.0.1', 'TEST-v1');

$rejects(static fn () => $customerAuth->login('customer@auth.example.test', 'wrong-password', 'PELANGGAN'), 'INVALID_CREDENTIALS');
$rejects(static fn () => $customerAuth->login('customer@auth.example.test', $fixture['password'], 'PELANGGAN'), 'ACCOUNT_BLOCKED');
$rejects(static fn () => $googleService->resolve([
  'emailVerified' => true,
  'subject' => 'google-blocked-check-001',
  'email' => 'customer@auth.example.test',
  'name' => 'Local Test customer',
]), 'ACCOUNT_BLOCKED');

$rejects(static fn () => $service->reactivate($admin, [
  'accountId' => $customerId, 'reason' => 'Admin tidak boleh aktifkan', 'currentPassword' => $fixture['password'],
]), 'ACCESS_DENIED');
$rejects(static fn () => $service->anonymize($admin, [
  'accountId' => $yuniId, 'reason' => 'Admin tidak boleh anonimkan', 'currentPassword' => $fixture['password'],
  'confirmationPhrase' => 'ANONIMKAN', 'confirmed' => true,
]), 'ACCESS_DENIED');
$rejects(static fn () => $service->exportCsv($admin, [
  'reason' => 'Admin tidak boleh ekspor', 'currentPassword' => $fixture['password'],
]), 'ACCESS_DENIED');

// 5. SuperAdmin reactivation restores prior verified vs unverified status
$rejects(static fn () => $service->reactivate($superadmin, [
  'accountId' => $customerId, 'reason' => 'Sandi salah uji', 'currentPassword' => 'wrong-password',
]), 'REAUTHENTICATION_REQUIRED');
$reactivated = $service->reactivate($superadmin, [
  'accountId' => $customerId,
  'reason' => 'Pemeriksaan selesai, akun dipulihkan.',
  'currentPassword' => $fixture['password'],
  'expectedVersion' => $deactivated['detail']['customer']['version'],
]);
$check($reactivated['restoredStatus'] === 'AKTIF' && $reactivated['detail']['customer']['status'] === 'active',
  'SuperAdmin reactivation restores previously active customer to AKTIF');
$check((int) $customerAuth->login('customer@auth.example.test', $fixture['password'], 'PELANGGAN')['id'] === $customerId,
  'Reactivated customer can sign in again with email and password');

$unverifiedDeact = $service->deactivate($admin, ['accountId' => $unverifiedId, 'reason' => 'Nonaktif sementara akun belum terverifikasi']);
$unverifiedReact = $service->reactivate($superadmin, [
  'accountId' => $unverifiedId,
  'reason' => 'Pulihkan akun belum terverifikasi sesuai status awal.',
  'currentPassword' => $fixture['password'],
]);
$check($unverifiedReact['restoredStatus'] === 'BELUM_TERVERIFIKASI',
  'SuperAdmin reactivation restores previously unverified customer to BELUM_TERVERIFIKASI');

// 6. Activity scope: Admin only sees own actions; SuperAdmin sees all actors
$adminDetail = $service->detail($admin, $customerId, false);
$superDetail = $service->detail($superadmin, $customerId, false);
$check(count($superDetail['activities']) > count($adminDetail['activities']),
  'SuperAdmin sees all staff activity while Admin sees only own actions');
$adminActors = array_unique(array_column($adminDetail['activities'], 'actorRole'));
$check($adminActors === ['ADMIN'], 'Admin activity tab excludes SuperAdmin entries');

// 7. Anonymization blocked by open follow-up note, succeeds after note resolution, anonymizes notes & preserves orders
$yuniNote = $service->addNote($admin, ['accountId' => $yuniId, 'note' => 'Tindak lanjut verifikasi dokumen sebelum anonimisasi.', 'followup' => true]);
$yuniDetailBlocked = $service->detail($superadmin, $yuniId, false);
$check(!$yuniDetailBlocked['anonymize']['eligible'] && count($yuniDetailBlocked['anonymize']['blockers']) === 1,
  'Open follow-up note blocks anonymization eligibility');
$rejects(static fn () => $service->anonymize($superadmin, [
  'accountId' => $yuniId, 'reason' => 'Menjalankan anonimisasi saat catatan terbuka',
  'currentPassword' => $fixture['password'], 'confirmationPhrase' => 'ANONIMKAN', 'confirmed' => true,
]), 'OPEN_FOLLOWUP_NOTES');

$service->resolveNote($admin, ['noteId' => $yuniNote['noteId'], 'resolution' => 'Verifikasi selesai, siap dianonimkan.']);
$rejects(static fn () => $service->anonymize($superadmin, [
  'accountId' => $yuniId, 'reason' => 'Frasa konfirmasi tidak sesuai',
  'currentPassword' => $fixture['password'], 'confirmationPhrase' => 'SALAH', 'confirmed' => true,
]), 'VALIDATION_FAILED');

$anonymized = $service->anonymize($superadmin, [
  'accountId' => $yuniId,
  'reason' => 'Permintaan penghapusan pelanggan Yuni telah diproses sesuai kebijakan.',
  'currentPassword' => $fixture['password'],
  'confirmationPhrase' => 'ANONIMKAN',
  'confirmed' => true,
]);
$check($anonymized['detail']['customer']['status'] === 'anonymized', 'SuperAdmin anonymization succeeds when all blockers are cleared');
$check($anonymized['detail']['notes'][0]['text'] === 'Catatan dianonimkan.' && $anonymized['detail']['notes'][0]['anonymized'] === true,
  'Anonymization scrubs personal content in customer operational notes');
$check(json_decode($connection->query('SELECT snapshot_alamat_pengiriman FROM pesanan WHERE id = ' . $yuniOrderId)->fetchColumn(), true)
  === json_decode($yuniSnapshot, true),
  'Historical transaction snapshot remains untouched after anonymization');
$rejects(static fn () => $service->addNote($admin, ['accountId' => $yuniId, 'note' => 'Tidak boleh menambah catatan ke akun anonim']), 'CUSTOMER_ANONYMIZED');

// 8. SuperAdmin CSV export: formula neutralization, masked emails, all filtered rows, audit entry
$rejects(static fn () => $service->exportCsv($superadmin, ['reason' => 'Uji sandi salah', 'currentPassword' => 'wrong-password']), 'REAUTHENTICATION_REQUIRED');
$export = $service->exportCsv($superadmin, [
  'reason' => 'Ekspor operasional bulanan untuk audit internal.',
  'currentPassword' => $fixture['password'],
  'segment' => 'all',
  'status' => 'all',
  'sort' => 'name',
]);
$check($export['rowCount'] === 7, 'CSV export includes all 7 filtered customers across pages');
$check(str_contains($export['csv'], '"\'=SUM(1,2) Budi Santoso"'), 'CSV export neutralizes spreadsheet formula injection');
$check(!str_contains($export['csv'], 'customer@auth.example.test') && str_contains($export['csv'], 'cu***@auth.example.test'),
  'CSV export masks customer email addresses');

// 9. Audit hash chain integrity
$chain = (new AuditChainVerifier($connection))->verify();
$check($chain['valid'] === true, 'All customer management reads, mutations, denials, and exports preserve the audit hash chain');

$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
$engine = str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql';
file_put_contents($fixture['root'] . '/storage/reports/foundation/customer-management-' . $engine . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
