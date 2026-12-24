<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\SensitiveApprovalService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Catalog\CatalogStockMovements;
use RylvaGreen\Domain\Orders\OrderReader;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryRepository;
use RylvaGreen\Domain\Stock\Services\MaterialInventoryService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';

$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$seedOnly = in_array('--seed', $argv, true);
$service = new SensitiveApprovalService($connection);

// Siapkan SuperAdmin kedua (recovery-owner) & SuperAdmin ketiga (target pemulihan MFA)
$connection->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'SuperAdmin Kedua', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");
$connection->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-target@auth.example.test', 'SuperAdmin Cadangan', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");

$admin = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'admin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superA = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superB = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'recovery-owner@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superTarget = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'recovery-target@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$customer = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);

// Buat sesi aktif STAF MFA untuk admin, superA, dan superB agar CatalogStockMovements & MaterialInventoryService memverifikasi sesi
$createSession = static function (PDO $db, int $accountId, string $seed): string
{
  $hash = hash('sha256', $seed);
  $db->prepare("INSERT INTO sesi_login
    (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir,
     hash_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa, muatan_sesi)
    VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0', ?, 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR), 'test')")
    ->execute([$hash, $accountId, hash('sha256', 'csrf-' . $seed), hash('sha256', 'ua-' . $seed)]);
  return $hash;
};
$adminSession = $createSession($connection, (int) $admin['id'], 'sen-sess-admin');
$superASession = $createSession($connection, (int) $superA['id'], 'sen-sess-super-a');
$superBSession = $createSession($connection, (int) $superB['id'], 'sen-sess-super-b');

// Pastikan ada lokasi stok aktif
$locationId = (int) ($connection->query("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
if ($locationId === 0)
{
  $connection->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, jenis_lokasi, status_lokasi_default_jual, status_aktif)
    VALUES ('GUDANG-UJI', 'Gudang Pusat Uji', 'GUDANG_PENYIMPANAN', 1, 'AKTIF')");
  $locationId = (int) $connection->lastInsertId();
}

// 1. Produk & pengajuan penyesuaian stok produk > P-23 (diajukan SuperAdmin A: +30)
$connection->exec("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-SEN-UJI', 'Kategori Uji Sensitif', 'kategori-uji-sensitif', 'TANAMAN_HIAS', 'AKTIF')");
$categoryId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO produk
  (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, jenis_penanganan, satuan_jual,
   deskripsi_produk, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter,
   jumlah_stok_jual, status_produk)
  VALUES ('SKU-SEN-01', 'Anggrek Bulan Premium', 'anggrek-bulan-sen-01', ?, 'TANAMAN_HIAS', 'MUDAH_LAYU', 'POT',
   'Produk uji persetujuan sensitif.', 250000, 1200, 200, 200, 400, 10, 'AKTIF')")
  ->execute([$categoryId]);
$productId = (int) $connection->lastInsertId();
$connection->prepare('INSERT INTO stok_varian_produk (produk_id, varian_produk_id, lokasi_stok_id, jumlah_stok_saldo, jumlah_stok_direservasi)
  VALUES (?, NULL, ?, 10, 2)')->execute([$productId, $locationId]);

$productMovement = (new CatalogStockMovements($connection))->record($superA, $superASession, [
  'productId' => $productId,
  'locationId' => $locationId,
  'type' => 'adjustment',
  'quantity' => 30,
  'reference' => 'OPNAME-SEN-001',
  'reason' => 'Selisih opname bulanan pengiriman anggrek baru dari kebun',
  'idempotencyKey' => '11111111-1111-4111-8111-111111111111',
]);
$productApprovalId = 'sen-' . $productMovement['approvalId'];

// 2. Bahan produksi & pengajuan penyesuaian bahan > P-23 (diajukan Admin: +35 tangkai)
$connection->exec("INSERT INTO bahan_produksi
  (kode_bahan, nama_bahan, kelompok_bahan, satuan_bahan, jenis_ketahanan_bahan, masa_simpan_hari,
   biaya_pokok_satuan_rupiah, ambang_stok_rendah, jumlah_stok_bahan, status_aktif)
  VALUES ('BHN-SEN-01', 'Mawar Merah Ecuador', 'BUNGA_UTAMA', 'TANGKAI', 'SEGAR_MUDAH_LAYU', 5, 18000, 10.00, 15.00, 'AKTIF')");
$materialId = (int) $connection->lastInsertId();
$connection->prepare('INSERT INTO stok_bahan_produksi (bahan_produksi_id, lokasi_stok_id, jumlah_stok_saldo, jumlah_stok_dialokasikan)
  VALUES (?, ?, 15.00, 5.00)')->execute([$materialId, $locationId]);

$materialService = new MaterialInventoryService($connection);
$materialMovement = $materialService->mutate($admin, $adminSession, 'movement', [
  'materialId' => $materialId,
  'locationId' => $locationId,
  'type' => 'adjustment',
  'quantity' => 35,
  'unit' => 'batang',
  'reference' => 'OPNAME-BHN-001',
  'reason' => 'Selisih stok opname bahan bunga mawar segar mingguan',
  'idempotencyKey' => '22222222-2222-4222-8222-222222222222',
]);
$materialApprovalId = 'sen-' . $materialMovement['approvalId'];

// 3. Pesanan terbayar + pengajuan Refund > P-18 (Rp 650.000, diajukan SuperAdmin A)
$snapshot = json_encode(['recipient' => 'Local Test customer', 'street' => 'Jl. Melati No. 1', 'city' => 'Bandung'], JSON_THROW_ON_ERROR);
$insertOrder = $connection->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama, status_adalah_cod,
   kode_perlu_penanganan, snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
   subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah, dibuat_pada)
  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)");

$insertOrder->execute([
  'RV-261224-SENRF1', (int) $customer['id'], 'TERKIRIM', 'BERHASIL', 'QRIS', 0, null,
  $snapshot, 'BITESHIP_TEST', 'GoSend Instant', 780000, 20000, 800000, gmdate('Y-m-d H:i:s', time() - 7200),
]);
$refundOrderId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO percobaan_pembayaran_pesanan
  (pesanan_id, nomor_urut_percobaan, metode_pembayaran, nama_penyedia_gateway, id_transaksi_gateway,
   nominal_tagihan_rupiah, nominal_dibayar_terverifikasi_rupiah, status_percobaan, waktu_kedaluwarsa_percobaan)
  VALUES (?, 1, 'QRIS', 'MIDTRANS_SANDBOX', 'MT-SEN-RF-01', 800000, 800000, 'BERHASIL', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
  ->execute([$refundOrderId]);
$refundAttemptId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO pengembalian_dana
  (nomor_referensi_refund, pesanan_id, percobaan_pembayaran_pesanan_id, sebab_refund,
   nominal_refund_produk_rupiah, nominal_refund_ongkir_rupiah, total_nominal_refund_rupiah,
   status_refund, jenis_persetujuan, diajukan_oleh_akun_id, dasar_atau_alasan_keputusan)
  VALUES ('RF-RV-261224-SEN01', ?, ?, 'KOMPLAIN', 650000, 0, 650000, 'DIAJUKAN', 'MANUAL_MAKER_CHECKER', ?,
   'Komplain tanaman rusak mayor di atas batas P-18')")
  ->execute([$refundOrderId, $refundAttemptId, (int) $superA['id']]);
$refundApprovalId = 'ref-' . (int) $connection->lastInsertId();

// 4. Pesanan PH_03 + bukti manual rekonsiliasi tanpa API (diajukan SuperAdmin A)
$insertOrder->execute([
  'RV-261224-SENRC1', (int) $customer['id'], 'PERLU_PENANGANAN', 'PERLU_DITINJAU', 'QRIS', 0, 'PH_03',
  $snapshot, 'BITESHIP_TEST', 'GoSend Instant', 250000, 25000, 275000, gmdate('Y-m-d H:i:s', time() - 5400),
]);
$reconOrderId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO item_pesanan
  (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, satuan_jual_snapshot, jenis_produk_snapshot,
   jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
  VALUES (?, ?, 'SKU-SEN-01', 'Anggrek Bulan Premium', 'POT', 'TANAMAN_HIAS', 'MUDAH_LAYU', 250000, 250000, 1, 250000)")
  ->execute([$reconOrderId, $productId]);
$connection->prepare("INSERT INTO reservasi_stok_pesanan
  (pesanan_id, produk_id, lokasi_stok_id, metode_pembayaran, kuantitas_direservasi, status_reservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, ?, 'QRIS', 1, 'ACTIVE', 'res-sen-rc-01', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
  ->execute([$reconOrderId, $productId, $locationId]);
$connection->prepare("INSERT INTO percobaan_pembayaran_pesanan
  (pesanan_id, nomor_urut_percobaan, metode_pembayaran, nama_penyedia_gateway, id_transaksi_gateway,
   nominal_tagihan_rupiah, nominal_dibayar_terverifikasi_rupiah, status_percobaan, waktu_kedaluwarsa_percobaan)
  VALUES (?, 1, 'QRIS', 'MIDTRANS_SANDBOX', 'MT-SEN-RC-01', 275000, NULL, 'PERLU_DITINJAU', DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))")
  ->execute([$reconOrderId]);
$reconAttemptId = (int) $connection->lastInsertId();

$paymentStorage = new CatalogMediaStorage($fixture['directory'] . '/payment-review-evidence', $fixture['settings']['sessionSecret']);
$evidenceService = new ManualPaymentEvidence($connection, $paymentStorage);
$reconProposal = $evidenceService->propose(
  (int) $superA['id'],
  ['id' => (string) $reconAttemptId, 'reference' => 'MT-SEN-RC-01', 'expected' => 275000],
  [
    'id' => (string) $reconAttemptId,
    'reference' => 'MT-SEN-RC-01',
    'reason' => 'Bukti settle dari dasbor Midtrans saat API mengalami gangguan.',
    'amount' => 275000,
    'evidence' => base64_encode(file_get_contents(dirname(__DIR__, 2) . '/public/assets/images/products/plant.jpg')),
  ],
  false
);
$reconApprovalId = 'sen-' . $reconProposal['id'];

// 5. Permintaan pemulihan MFA untuk SuperAdmin Cadangan
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($connection, $crypto);
$enrollment = new StaffEnrollmentService(
  $connection,
  $crypto,
  new PasswordPolicy(static fn (string $password): bool => false),
  $outbox,
  $fixture['settings']['sessionSecret'],
  'http://127.0.0.1:4186'
);
$recoveryService = new SuperAdminRecoveryService(
  $connection,
  $enrollment,
  $outbox,
  $fixture['settings']['sessionSecret'],
  'http://127.0.0.1:4186'
);
$issued = $recoveryService->issue((int) $superTarget['id'], $recoveryService->passwordProof($superTarget['hash_kata_sandi']));
$outboxRow = $connection->prepare('SELECT muatan_data_json FROM antrean_keluar WHERE id = ?');
$outboxRow->execute([$issued['messageId']]);
$outboxPayload = json_decode((string) $outboxRow->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$mailData = json_decode($crypto->decrypt($outboxPayload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
preg_match('/\b([0-9]{6})\b/', (string) $mailData['body'], $otpMatch);
$recoveryRequestId = $recoveryService->request($issued['proof'], $otpMatch[1], 'Perangkat autentikator SuperAdmin cadangan rusak dan perlu pendaftaran ulang.');
$recoveryApprovalId = 'sen-' . $recoveryRequestId;

// 6. Dua pesanan terminal untuk uji Koreksi Status Akhir T-19:
//    a) SELESAI dengan pembayaran BERHASIL (boleh dikoreksi ke TERKIRIM / PERLU_PENANGANAN / DIBATALKAN)
//    b) DIBATALKAN dengan pembayaran GAGAL (TIDAK boleh dikoreksi ke SELESAI!)
$insertOrder->execute([
  'RV-261224-TERM01', (int) $customer['id'], 'SELESAI', 'BERHASIL', 'QRIS', 0, null,
  $snapshot, 'BITESHIP_TEST', 'GoSend Instant', 250000, 15000, 265000, gmdate('Y-m-d H:i:s', time() - 86400),
]);
$termPaidId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO riwayat_status_pesanan
  (pesanan_id, kode_transisi, status_pesanan_asal, status_pesanan_tujuan, status_pembayaran_saat_itu,
   jenis_pelaku, pelaku_akun_id, alasan_transisi, dibuat_pada)
  VALUES (?, 'T_13', 'TERKIRIM', 'SELESAI', 'BERHASIL', 'SISTEM', NULL, 'Selesai otomatis setelah jendela komplain', UTC_TIMESTAMP())")
  ->execute([$termPaidId]);
$termOriginalEventId = (int) $connection->lastInsertId();

$insertOrder->execute([
  'RV-261224-TERM02', (int) $customer['id'], 'DIBATALKAN', 'GAGAL', 'QRIS', 0, null,
  $snapshot, 'RAJAONGKIR', 'JNE REG', 120000, 15000, 135000, gmdate('Y-m-d H:i:s', time() - 90000),
]);
$termUnpaidId = (int) $connection->lastInsertId();

//    c) Pesanan hasil T-19 lama yang terlanjur berada di PERLU_PENANGANAN (PH_06, pembayaran KEDALUWARSA, sebelumnya DIBATALKAN)
$connection->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama, status_adalah_cod,
   kode_perlu_penanganan, status_sebelum_penanganan, snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
   subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah, dibuat_pada)
  VALUES ('RV-261224-TERM03', ?, 'PERLU_PENANGANAN', 'KEDALUWARSA', 'QRIS', 0,
   'PH_06', 'DIBATALKAN', ?, 'RAJAONGKIR', 'JNE CTC', 25000, 10000, 35000, ?)")
  ->execute([(int) $customer['id'], $snapshot, gmdate('Y-m-d H:i:s', time() - 95000)]);
$termRecoveryId = (int) $connection->lastInsertId();
$connection->prepare("INSERT INTO item_pesanan
  (pesanan_id, produk_id, sku_snapshot, nama_produk_snapshot, satuan_jual_snapshot, jenis_produk_snapshot,
   jenis_penanganan_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot, kuantitas, subtotal_baris_rupiah)
  VALUES (?, ?, 'SKU-SEN-01', 'Anggrek Bulan Premium', 'POT', 'TANAMAN_HIAS', 'MUDAH_LAYU', 25000, 25000, 1, 25000)")
  ->execute([$termRecoveryId, $productId]);
$connection->prepare("INSERT INTO riwayat_status_pesanan
  (pesanan_id, kode_transisi, status_pesanan_asal, status_pesanan_tujuan, status_pembayaran_saat_itu,
   jenis_pelaku, pelaku_akun_id, alasan_transisi, dibuat_pada)
  VALUES (?, 'T_19', 'DIBATALKAN', 'PERLU_PENANGANAN', 'KEDALUWARSA', 'SUPERADMIN', ?, 'Koreksi uji sebelumnya ke Perlu Penanganan', UTC_TIMESTAMP())")
  ->execute([$termRecoveryId, (int) $superB['id']]);
$termRecoveryEventId = (int) $connection->lastInsertId();

if ($seedOnly)
{
  echo json_encode([
    'seeded' => true,
    'productApprovalId' => $productApprovalId,
    'materialApprovalId' => $materialApprovalId,
    'refundApprovalId' => $refundApprovalId,
    'reconApprovalId' => $reconApprovalId,
    'reconNumericId' => (int) $reconProposal['id'],
    'recoveryApprovalId' => $recoveryApprovalId,
    'terminalPaidOrder' => 'RV-261224-TERM01',
    'terminalUnpaidOrder' => 'RV-261224-TERM02',
    'terminalRecoveryOrder' => 'RV-261224-TERM03',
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

// 1. Otorisasi: hanya SUPERADMIN
$rejects(static fn () => $service->list($admin, []), 'ACCESS_DENIED');
$rejects(static fn () => $service->list($customer, []), 'ACCESS_DENIED');
$rejects(static fn () => $service->detail($admin, $refundApprovalId), 'ACCESS_DENIED');
$rejects(static fn () => $service->terminalOrders($admin, []), 'ACCESS_DENIED');
$rejects(static fn () => $service->proposeCorrection($admin, []), 'ACCESS_DENIED');

// 2. Daftar teragregasi, ringkasan, pencarian & filter
$listA = $service->list($superA, []);
$check($listA['total'] === 5, 'Aggregates all 5 sensitive approvals across 5 domains');
$check($listA['summary']['pending'] === 5, 'Summary pending = 5');
$check($listA['summary']['own'] === 3, 'SuperAdmin A sees 3 own pending proposals (product-stock, refund, reconciliation)');
$check($listA['summary']['reviewable'] === 2, 'SuperAdmin A can review 2 proposals (material-stock by Admin + MFA recovery by backup SuperAdmin)');

$listB = $service->list($superB, []);
$check($listB['summary']['reviewable'] === 5, 'SuperAdmin B can review all 5 pending proposals');

$searchRefund = $service->list($superB, ['q' => 'RV-261224-SENRF1']);
$check($searchRefund['total'] === 1 && $searchRefund['items'][0]['id'] === $refundApprovalId, 'Search finds refund by order number');
$filterOwnA = $service->list($superA, ['filter' => 'own']);
$check($filterOwnA['total'] === 3, 'Filter own returns 3 proposals for SuperAdmin A');
$filterCat = $service->list($superB, ['category' => 'material-stock']);
$check($filterCat['total'] === 1 && $filterCat['items'][0]['id'] === $materialApprovalId, 'Category filter isolates material-stock');

// 3. Maker-checker (larangan self-approve & self-reject), kata sandi salah, optimistic lock
$refundDetailA = $service->detail($superA, $refundApprovalId)['item'];
$check($refundDetailA['canApprove'] === false && $refundDetailA['canReject'] === false, 'Maker sees both approve and reject disabled');
$rejects(static fn () => $service->decide($superA, $superASession, [
  'id' => $refundApprovalId, 'approve' => true, 'reason' => 'Mencoba menyetujui refund sendiri',
  'currentPassword' => $fixture['password'], 'version' => $refundDetailA['version'],
]), 'SECOND_APPROVER_REQUIRED');
$rejects(static fn () => $service->decide($superA, $superASession, [
  'id' => $refundApprovalId, 'approve' => false, 'reason' => 'Mencoba menolak refund sendiri',
  'currentPassword' => $fixture['password'], 'version' => $refundDetailA['version'],
]), 'SECOND_APPROVER_REQUIRED');

$refundDetailB = $service->detail($superB, $refundApprovalId)['item'];
$rejects(static fn () => $service->decide($superB, $superBSession, [
  'id' => $refundApprovalId, 'approve' => true, 'reason' => 'Uji versi basi',
  'currentPassword' => $fixture['password'], 'version' => 'stale-version-000',
]), 'APPROVAL_CONFLICT');
$rejects(static fn () => $service->decide($superB, $superBSession, [
  'id' => $refundApprovalId, 'approve' => true, 'reason' => 'Uji sandi salah',
  'currentPassword' => 'wrong-password-123', 'version' => $refundDetailB['version'],
]), 'REAUTHENTICATION_REQUIRED');

// 4. SuperAdmin B menyetujui Refund > P-18
$approvedRefund = $service->decide($superB, $superBSession, [
  'id' => $refundApprovalId, 'approve' => true, 'reason' => 'Bukti kerusakan dan batas P-18 sudah diperiksa.',
  'currentPassword' => $fixture['password'], 'version' => $refundDetailB['version'],
]);
$check($approvedRefund['status'] === 'approved', 'SuperAdmin B approves refund > P-18');
$refundRow = $connection->query('SELECT status_refund, disetujui_oleh_akun_id FROM pengembalian_dana WHERE pesanan_id = ' . $refundOrderId)->fetch(PDO::FETCH_ASSOC);
$orderPayStatus = $connection->query('SELECT status_pembayaran FROM pesanan WHERE id = ' . $refundOrderId)->fetchColumn();
$check($refundRow['status_refund'] === 'DISETUJUI' && (int) $refundRow['disetujui_oleh_akun_id'] === (int) $superB['id'], 'pengembalian_dana updated to DISETUJUI');
$check($orderPayStatus === 'REFUND_DIPROSES', 'pesanan.status_pembayaran updated to REFUND_DIPROSES');
$rejects(static fn () => $service->decide($superB, $superBSession, [
  'id' => $refundApprovalId, 'approve' => true, 'reason' => 'Keputusan ganda harus ditolak',
  'currentPassword' => $fixture['password'], 'version' => $approvedRefund['detail']['version'],
]), 'APPROVAL_STALE');

// 5. SuperAdmin B menyetujui Penyesuaian Stok Produk > P-23
$prodDetailB = $service->detail($superB, $productApprovalId)['item'];
$approvedProd = $service->decide($superB, $superBSession, [
  'id' => $productApprovalId, 'approve' => true, 'reason' => 'Hasil stok opname anggrek telah dicocokkan.',
  'currentPassword' => $fixture['password'], 'version' => $prodDetailB['version'],
]);
$check($approvedProd['status'] === 'approved', 'SuperAdmin B approves product stock adjustment > P-23');
$prodBalance = (int) $connection->query("SELECT jumlah_stok_saldo FROM stok_varian_produk WHERE produk_id = $productId AND lokasi_stok_id = $locationId")->fetchColumn();
$check($prodBalance === 40, 'Product stock ledger incremented balance from 10 to 40');

// 6. SuperAdmin A menolak Penyesuaian Stok Bahan Produksi > P-23 (diajukan Admin -> SuperAdmin A berwenang!)
$matDetailA = $service->detail($superA, $materialApprovalId)['item'];
$rejectedMat = $service->decide($superA, $superASession, [
  'id' => $materialApprovalId, 'approve' => false, 'reason' => 'Perlu verifikasi ulang jumlah tangkai fisik sebelum penyesuaian.',
  'currentPassword' => $fixture['password'], 'version' => $matDetailA['version'],
]);
$check($rejectedMat['status'] === 'rejected', 'SuperAdmin A rejects material stock adjustment proposed by Admin');
$matBalance = (float) $connection->query("SELECT jumlah_stok_saldo FROM stok_bahan_produksi WHERE bahan_produksi_id = $materialId AND lokasi_stok_id = $locationId")->fetchColumn();
$check($matBalance === 15.0, 'Rejected material adjustment leaves stock balance unchanged at 15.00');

// 7. SuperAdmin B menyetujui Rekonsiliasi Pembayaran Manual Tanpa API
$reconDetailB = $service->detail($superB, $reconApprovalId)['item'];
$check(str_starts_with($evidenceService->image((int) $reconProposal['id']), 'RIFF'), 'Manual payment evidence image is valid WebP');
$approvedRecon = $service->decide($superB, $superBSession, [
  'id' => $reconApprovalId, 'approve' => true, 'reason' => 'Foto bukti dasbor Midtrans cocok dengan tagihan pesanan.',
  'currentPassword' => $fixture['password'], 'version' => $reconDetailB['version'],
], $paymentStorage);
$check($approvedRecon['status'] === 'approved', 'SuperAdmin B approves manual payment reconciliation evidence');
$reconOrderState = $connection->query("SELECT status_pesanan, status_pembayaran FROM pesanan WHERE id = $reconOrderId")->fetch(PDO::FETCH_ASSOC);
$check($reconOrderState['status_pesanan'] === 'SIAP_DIPROSES' && $reconOrderState['status_pembayaran'] === 'BERHASIL',
  'Approved manual evidence settles payment BERHASIL and order SIAP_DIPROSES');

// 8. Koreksi Status Akhir T-19 (Spec Bagian 8.9)
$terminalList = $service->terminalOrders($superA, []);
$check(count($terminalList['orders']) >= 3, 'Terminal orders endpoint lists SELESAI, DIBATALKAN, and T-19 recovery orders');
$unpaidTerm = array_values(array_filter($terminalList['orders'], static fn (array $o): bool => $o['orderNo'] === 'RV-261224-TERM02'))[0];
$check($unpaidTerm['allowedTargets'] === [] && str_contains((string) $unpaidTerm['correctionBlockReason'], 'Rekonsiliasi Pembayaran'),
  'Cancelled unpaid order has NO direct T-19 target (prevents dead-end PH-06 without payment proof)');
$rejects(static fn () => $service->proposeCorrection($superA, [
  'orderNo' => 'RV-261224-TERM02', 'orderVersion' => $unpaidTerm['version'], 'targetStatus' => 'PERLU_PENANGANAN',
  'reference' => 'DOC-ERR-01', 'reason' => 'Mencoba mengubah pesanan gagal bayar ke perlu penanganan', 'currentPassword' => $fixture['password'],
]), 'INVALID_CORRECTION_TARGET');
$rejects(static fn () => $service->proposeCorrection($superA, [
  'orderNo' => 'RV-261224-TERM02', 'orderVersion' => $unpaidTerm['version'], 'targetStatus' => 'SELESAI',
  'reference' => 'DOC-ERR-02', 'reason' => 'Mencoba mengubah pesanan gagal bayar ke selesai', 'currentPassword' => $fixture['password'],
]), 'INVALID_CORRECTION_TARGET');

// Verifikasi OrderReader::detail() & pemulihan pesanan T-19 yang terlanjur masuk PERLU_PENANGANAN (PH_06 + KEDALUWARSA)
$orderDetailSuper = (new OrderReader($connection, true, 'sandbox', 'SUPERADMIN'))->detail(null, 'RV-261224-TERM03');
$check(($orderDetailSuper['caseInfo']['title'] ?? '') === 'Pembayaran belum terverifikasi lunas'
  && !empty($orderDetailSuper['caseInfo']['nextAction'])
  && str_contains((string) ($orderDetailSuper['caseInfo']['actionHref'] ?? ''), '/pages/superadmin/sensitive-approvals.html?source=RV-261224-TERM03'),
  'OrderReader provides explicit description, nextAction, and recovery link for unpaid PH-06 attention case');

$recoveryTerm = array_values(array_filter($terminalList['orders'], static fn (array $o): bool => $o['orderNo'] === 'RV-261224-TERM03'))[0];
$check($recoveryTerm['isRecoveryFromCorrection'] === true && array_column($recoveryTerm['allowedTargets'], 'value') === ['DIBATALKAN'],
  'Unpaid T-19 attention order can only be recovered back to DIBATALKAN');
$proposedRec = $service->proposeCorrection($superA, [
  'orderNo' => 'RV-261224-TERM03',
  'orderVersion' => $recoveryTerm['version'],
  'targetStatus' => 'DIBATALKAN',
  'reference' => 'BA-PULIH-T19-01',
  'reason' => 'Memulihkan pesanan pembayaran kedaluwarsa kembali ke status Dibatalkan.',
  'currentPassword' => $fixture['password'],
]);
$recDetailB = $service->detail($superB, $proposedRec['id'])['item'];
$approvedRec = $service->decide($superB, $superBSession, [
  'id' => $proposedRec['id'], 'approve' => true, 'reason' => 'Pemulihan ke Dibatalkan disetujui SuperAdmin kedua.',
  'currentPassword' => $fixture['password'], 'version' => $recDetailB['version'],
]);
$check($approvedRec['status'] === 'approved', 'SuperAdmin B approves recovery T-19 back to DIBATALKAN');
$recAfter = $connection->query("SELECT status_pesanan, status_pembayaran, kode_perlu_penanganan, status_sebelum_penanganan FROM pesanan WHERE id = $termRecoveryId")->fetch(PDO::FETCH_ASSOC);
$check($recAfter['status_pesanan'] === 'DIBATALKAN' && $recAfter['status_pembayaran'] === 'KEDALUWARSA'
  && $recAfter['kode_perlu_penanganan'] === null && $recAfter['status_sebelum_penanganan'] === null,
  'Recovery T-19 restores DIBATALKAN, clears PH-06 & previous status, and keeps KEDALUWARSA payment untouched');

$paidTerm = array_values(array_filter($terminalList['orders'], static fn (array $o): bool => $o['orderNo'] === 'RV-261224-TERM01'))[0];
$proposedCorr = $service->proposeCorrection($superA, [
  'orderNo' => 'RV-261224-TERM01',
  'orderVersion' => $paidTerm['version'],
  'targetStatus' => 'TERKIRIM',
  'reference' => 'BA-KOREKSI-2026-01',
  'reason' => 'Pesanan keliru ditutup selesai lebih awal sebelum komplain pelanggan selesai diperiksa.',
  'currentPassword' => $fixture['password'],
]);
$corrId = $proposedCorr['id'];
$check($proposedCorr['status'] === 'pending', 'SuperAdmin A proposes T-19 terminal correction');
$rejects(static fn () => $service->proposeCorrection($superA, [
  'orderNo' => 'RV-261224-TERM01', 'orderVersion' => $paidTerm['version'], 'targetStatus' => 'DIBATALKAN',
  'reference' => 'BA-DUP-01', 'reason' => 'Usulan duplikat pada pesanan yang sama.', 'currentPassword' => $fixture['password'],
]), 'CORRECTION_ALREADY_PENDING');

// Self-approve koreksi ditolak
$rejects(static fn () => $service->decide($superA, $superASession, [
  'id' => $corrId, 'approve' => true, 'reason' => 'Mencoba menyetujui koreksi sendiri',
  'currentPassword' => $fixture['password'], 'version' => $proposedCorr['detail']['version'],
]), 'SECOND_APPROVER_REQUIRED');

// SuperAdmin B menyetujui koreksi T-19
$corrDetailB = $service->detail($superB, $corrId)['item'];
$approvedCorr = $service->decide($superB, $superBSession, [
  'id' => $corrId, 'approve' => true, 'reason' => 'Berita acara pemeriksaan sudah sesuai, buka kembali ke Terkirim.',
  'currentPassword' => $fixture['password'], 'version' => $corrDetailB['version'],
]);
$check($approvedCorr['status'] === 'approved', 'SuperAdmin B approves T-19 terminal correction');
$termAfter = $connection->query("SELECT status_pesanan, status_pembayaran, versi_kunci_optimis FROM pesanan WHERE id = $termPaidId")->fetch(PDO::FETCH_ASSOC);
$check($termAfter['status_pesanan'] === 'TERKIRIM' && $termAfter['status_pembayaran'] === 'BERHASIL',
  'T-19 updates status_pesanan to TERKIRIM while keeping status_pembayaran untouched (BERHASIL)');
$historyRows = $connection->query("SELECT id, kode_transisi, referensi_koreksi_riwayat_id FROM riwayat_status_pesanan WHERE pesanan_id = $termPaidId ORDER BY id")->fetchAll(PDO::FETCH_ASSOC);
$check(count($historyRows) === 2
  && (int) $historyRows[0]['id'] === $termOriginalEventId
  && $historyRows[1]['kode_transisi'] === 'T_19'
  && (int) $historyRows[1]['referensi_koreksi_riwayat_id'] === $termOriginalEventId,
  'T-19 preserves original history row untouched and appends T_19 linked via referensi_koreksi_riwayat_id');

// 9. Pemulihan MFA SuperAdmin (wajib identityVerified saat approve; SuperAdmin B menolak atau menyetujui)
$mfaDetailB = $service->detail($superB, $recoveryApprovalId)['item'];
$rejects(static fn () => $service->decide($superB, $superBSession, [
  'id' => $recoveryApprovalId, 'approve' => true, 'reason' => 'Tanpa centang verifikasi identitas langsung',
  'currentPassword' => $fixture['password'], 'version' => $mfaDetailB['version'], 'identityVerified' => false,
], null, $recoveryService, true), 'VALIDATION_FAILED');
$approvedMfa = $service->decide($superB, $superBSession, [
  'id' => $recoveryApprovalId, 'approve' => true, 'reason' => 'Identitas pemilik akun cadangan sudah diverifikasi melalui panggilan video.',
  'currentPassword' => $fixture['password'], 'version' => $mfaDetailB['version'], 'identityVerified' => true,
], null, $recoveryService, true);
$check($approvedMfa['status'] === 'approved' && !empty($approvedMfa['messageId']),
  'SuperAdmin B approves MFA recovery and queues re-enrollment invitation email');
$targetAfterMfa = $connection->query("SELECT status_akun, status_mfa_aktif FROM akun_pengguna WHERE id = " . (int) $superTarget['id'])->fetch(PDO::FETCH_ASSOC);
$check($targetAfterMfa['status_akun'] === 'BELUM_TERVERIFIKASI' && (int) $targetAfterMfa['status_mfa_aktif'] === 0,
  'Approved MFA recovery resets target MFA and status to BELUM_TERVERIFIKASI');

// 10. Verifikasi rantai hash audit log tetap 100% utuh!
$auditChain = (new AuditChainVerifier($connection))->verify();
$check($auditChain['valid'] === true, 'Audit log SHA-256 hash chain remains 100% valid after all cross-domain decisions');

echo json_encode(['passed' => true, 'checks' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
