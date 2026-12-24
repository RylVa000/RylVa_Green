<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\SensitiveApprovalService;
use RylvaGreen\Domain\Catalog\CatalogMediaStorage;
use RylvaGreen\Domain\Payments\Services\FinancialReport;
use RylvaGreen\Domain\Payments\Services\ManualPaymentEvidence;
use RylvaGreen\Domain\Payments\Services\PaymentConfirmationAlgorithm;
use RylvaGreen\Domain\Payments\Services\PaymentReviewQueue;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Payment\VendorPaymentGatewayAdapter;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
require dirname(__DIR__) . '/fixtures/midtrans-sandbox.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$seedOnly = in_array('--seed', $argv, true);

// Siapkan SuperAdmin kedua untuk uji maker-checker
$db->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'SuperAdmin Kedua', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");

$admin = $db->query("SELECT * FROM akun_pengguna WHERE email = 'admin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superA = $db->query("SELECT * FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superB = $db->query("SELECT * FROM akun_pengguna WHERE email = 'recovery-owner@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$customer = $db->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);

// Pastikan lokasi & produk uji tersedia untuk reservasi dan komit stok
$locationId = (int) ($db->query("SELECT id FROM lokasi_stok WHERE status_aktif = 'AKTIF' ORDER BY id LIMIT 1")->fetchColumn() ?: 0);
if ($locationId === 0)
{
  $db->exec("INSERT INTO lokasi_stok (kode_lokasi, nama_lokasi, jenis_lokasi, status_lokasi_default_jual, status_aktif)
    VALUES ('GUDANG-P3', 'Gudang Pusat P3', 'GUDANG_PENYIMPANAN', 1, 'AKTIF')");
  $locationId = (int) $db->lastInsertId();
}
$db->exec("INSERT INTO kategori_produk (kode_kategori, nama_kategori, slug_kategori, kelompok_domain, status_aktif)
  VALUES ('KAT-P3-UJI', 'Kategori P3 Uji', 'kategori-p3-uji', 'TANAMAN_HIAS', 'AKTIF')");
$categoryId = (int) $db->lastInsertId();
$db->prepare("INSERT INTO produk
  (sku, nama_produk, slug_produk, kategori_utama_id, jenis_produk, jenis_penanganan, satuan_jual,
   deskripsi_produk, harga_dasar_rupiah, berat_gram, panjang_milimeter, lebar_milimeter, tinggi_milimeter,
   jumlah_stok_jual, status_produk)
  VALUES ('SKU-P3-01', 'Monstera Deliciosa P3', 'monstera-p3-01', ?, 'TANAMAN_HIAS', 'MUDAH_LAYU', 'POT',
   'Produk uji rekonsiliasi dan laporan keuangan.', 150000, 1000, 200, 200, 300, 30, 'AKTIF')")
  ->execute([$categoryId]);
$productId = (int) $db->lastInsertId();
$db->prepare('INSERT INTO stok_varian_produk (produk_id, varian_produk_id, lokasi_stok_id, jumlah_stok_saldo, jumlah_stok_direservasi)
  VALUES (?, NULL, ?, 30, 4)')->execute([$productId, $locationId]);

$snapshot = json_encode(['recipient' => 'Pelanggan P3', 'street' => 'Jl. Anggrek 3', 'city' => 'Bandung'], JSON_THROW_ON_ERROR);
$nowWib = new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta'));
$utcAt = static fn (int $daysAgo, int $hourOffset = 0): string =>
  $nowWib->modify('-' . $daysAgo . ' days')->setTime(10 + $hourOffset, 0, 0)
    ->setTimezone(new DateTimeZone('UTC'))->format('Y-m-d H:i:s');

$insertOrder = $db->prepare("INSERT INTO pesanan
  (nomor_pesanan, akun_pengguna_id, status_pesanan, status_pembayaran, metode_pembayaran_utama, status_adalah_cod,
   kode_perlu_penanganan, waktu_batas_pembayaran, batas_waktu_tindakan_awal_ph, snapshot_alamat_pengiriman,
   kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah,
   waktu_pembayaran_terverifikasi, dibuat_pada, diperbarui_pada)
  VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, 'JNE', 'REG', ?, 20000, ?, ?, ?, ?)");
$insertAttempt = $db->prepare("INSERT INTO percobaan_pembayaran_pesanan
  (pesanan_id, nomor_urut_percobaan, nama_penyedia_gateway, id_transaksi_gateway, metode_pembayaran,
   nominal_tagihan_rupiah, nominal_dibayar_terverifikasi_rupiah, mata_uang, status_percobaan,
   waktu_kedaluwarsa_percobaan, waktu_berhasil_dibayar, dibuat_pada, diperbarui_pada)
  VALUES (?, 1, ?, ?, ?, ?, ?, 'IDR', ?, ?, ?, ?, ?)");
$insertItem = $db->prepare("INSERT INTO item_pesanan
  (pesanan_id, produk_id, varian_produk_id, jenis_produk_snapshot, jenis_penanganan_snapshot, sku_snapshot,
   nama_produk_snapshot, satuan_jual_snapshot, harga_normal_satuan_snapshot, harga_satuan_final_snapshot,
   kuantitas, subtotal_baris_rupiah)
  VALUES (?, ?, NULL, 'TANAMAN_HIAS', 'MUDAH_LAYU', 'SKU-P3-01', 'Monstera Deliciosa P3', 'POT', ?, ?, 1, ?)");
$insertRes = $db->prepare("INSERT INTO reservasi_stok_pesanan
  (pesanan_id, produk_id, varian_produk_id, lokasi_stok_id, metode_pembayaran, kuantitas_direservasi,
   status_reservasi, kunci_idempotensi, waktu_kedaluwarsa)
  VALUES (?, ?, NULL, ?, ?, 1, 'ACTIVE', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 2 HOUR))");

$writeProviderState = static function (string $dir, string $ref, array $body): void
{
  file_put_contents($dir . '/provider-' . $ref . '.json', json_encode($body, JSON_THROW_ON_ERROR));
};

// === DATA LAPORAN KEUANGAN ===
// 1. Online QRIS terverifikasi (2 hari lalu, Rp 320.000)
$t2 = $utcAt(2);
$insertOrder->execute(['RVG-P3-FIN01', $customer['id'], 'SELESAI', 'BERHASIL', 'QRIS', 0, null, null, null, $snapshot, 300000, 320000, $t2, $t2, $t2]);
$finOrder1 = (int) $db->lastInsertId();
$insertAttempt->execute([$finOrder1, 'MIDTRANS_SANDBOX', 'RVG-P3-FIN01-REF001', 'QRIS', 320000, 320000, 'BERHASIL', $t2, $t2, $t2, $t2]);
$finAttempt1 = (int) $db->lastInsertId();

// 2. Online Virtual Account terverifikasi (10 hari lalu, Rp 520.000) + refund selesai Rp 100.000 (KOMPLAIN)
$t10 = $utcAt(10);
$t9 = $utcAt(9);
$insertOrder->execute(['RVG-P3-FIN02', $customer['id'], 'SELESAI', 'DIKEMBALIKAN_SEBAGIAN', 'VIRTUAL_ACCOUNT', 0, null, null, null, $snapshot, 500000, 520000, $t10, $t10, $t9]);
$finOrder2 = (int) $db->lastInsertId();
$insertAttempt->execute([$finOrder2, 'MIDTRANS_SANDBOX', 'RVG-P3-FIN02-REF002', 'VIRTUAL_ACCOUNT', 520000, 520000, 'BERHASIL', $t10, $t10, $t10, $t10]);
$finAttempt2 = (int) $db->lastInsertId();
$db->prepare("INSERT INTO pengembalian_dana
  (nomor_referensi_refund, pesanan_id, percobaan_pembayaran_pesanan_id, sebab_refund,
   nominal_refund_produk_rupiah, nominal_refund_ongkir_rupiah, total_nominal_refund_rupiah,
   status_refund, jenis_persetujuan, diajukan_oleh_akun_id, disetujui_oleh_akun_id,
   dasar_atau_alasan_keputusan, metode_pengembalian, waktu_disetujui, waktu_berhasil_atau_selesai, dibuat_pada)
  VALUES ('RFD-P3-001', ?, ?, 'KOMPLAIN', 100000, 0, 100000, 'BERHASIL', 'MANUAL_MAKER_CHECKER', ?, ?,
    'Refund parsial komplain daun sobek.', 'METODE_ASAL_GATEWAY', ?, ?, ?)")
  ->execute([$finOrder2, $finAttempt2, $superA['id'], $superB['id'], $t9, $t9, $t9]);

// 3. Refund masih DIAJUKAN (Rp 75.000) -> tidak boleh masuk refundTotal, harus masuk refundPending
$db->prepare("INSERT INTO pengembalian_dana
  (nomor_referensi_refund, pesanan_id, percobaan_pembayaran_pesanan_id, sebab_refund,
   nominal_refund_produk_rupiah, nominal_refund_ongkir_rupiah, total_nominal_refund_rupiah,
   status_refund, jenis_persetujuan, diajukan_oleh_akun_id, dasar_atau_alasan_keputusan, metode_pengembalian, dibuat_pada)
  VALUES ('RFD-P3-PENDING', ?, ?, 'BATAL_TOKO', 75000, 0, 75000, 'DIAJUKAN', 'MANUAL_MAKER_CHECKER', ?,
    'Menunggu persetujuan kedua.', 'METODE_ASAL_GATEWAY', ?)")
  ->execute([$finOrder1, $finAttempt1, $superA['id'], $t2]);

// 4. COD lunas (4 hari lalu, Rp 180.000) -> masuk codPaid
$t4 = $utcAt(4);
$insertOrder->execute(['RVG-P3-CODOK', $customer['id'], 'SELESAI', 'BERHASIL', 'COD', 1, null, null, null, $snapshot, 160000, 180000, $t4, $t4, $t4]);
$codOkOrder = (int) $db->lastInsertId();
$insertAttempt->execute([$codOkOrder, 'COD_INTERNAL', 'COD-RVG-P3-CODOK', 'COD', 180000, 180000, 'BERHASIL', $t4, $t4, $t4, $t4]);

// 5. COD menunggu (Rp 240.000) -> TIDAK masuk paidTotal, harus masuk codPending
$t1 = $utcAt(1);
$insertOrder->execute(['RVG-P3-CODWAIT', $customer['id'], 'DIKIRIM', 'MENUNGGU', 'COD', 1, null, null, null, $snapshot, 220000, 240000, null, $t1, $t1]);

// 6. Periode 28 hari sebelumnya (35 hari lalu, Rp 400.000) -> untuk perbandingan tren
$t35 = $utcAt(35);
$insertOrder->execute(['RVG-P3-PRIOR', $customer['id'], 'SELESAI', 'BERHASIL', 'E_WALLET', 0, null, null, null, $snapshot, 380000, 400000, $t35, $t35, $t35]);
$priorOrder = (int) $db->lastInsertId();
$insertAttempt->execute([$priorOrder, 'MIDTRANS_SANDBOX', 'RVG-P3-PRIOR-REF', 'E_WALLET', 400000, 400000, 'BERHASIL', $t35, $t35, $t35, $t35]);

// 7. Pesanan SENGKETA (Rp 195.000) -> masuk disputedTotal
$t3 = $utcAt(3);
$insertOrder->execute(['RVG-P3-DISP', $customer['id'], 'PERLU_PENANGANAN', 'SENGKETA', 'KARTU_KREDIT_DEBIT', 0, 'PH_05', null, null, $snapshot, 175000, 195000, $t3, $t3, $t3]);

// === DATA KASUS REKONSILIASI ===
// Kasus A: PH_03 selisih nominal (Rp 270.000) -> mock gateway diset 503 UNAVAILABLE untuk uji fallback bukti manual
$refPh03 = VendorPaymentGatewayAdapter::reference('RVG-P3-PH03', PaymentConfirmationAlgorithm::key('RVG-P3-PH03'));
$insertOrder->execute(['RVG-P3-PH03', $customer['id'], 'PERLU_PENANGANAN', 'PERLU_DITINJAU', 'QRIS', 0, 'PH_03', $t1, $t1, $snapshot, 250000, 270000, null, $t1, $t1]);
$orderPh03 = (int) $db->lastInsertId();
$insertItem->execute([$orderPh03, $productId, 250000, 250000, 250000]);
$insertRes->execute([$orderPh03, $productId, $locationId, 'QRIS', 'res-p3-ph03']);
$insertAttempt->execute([$orderPh03, 'MIDTRANS_SANDBOX', $refPh03, 'QRIS', 270000, 250000, 'PERLU_DITINJAU', $t1, null, $t1, $t1]);
$attemptPh03 = (int) $db->lastInsertId();
$writeProviderState($fixture['directory'], $refPh03, ['fixture_status_http' => 503]);

// Kasus B: MENUNGGU_PEMBAYARAN lewat batas waktu (Rp 220.000) -> mock gateway diset settlement cocok
$refMatch = VendorPaymentGatewayAdapter::reference('RVG-P3-MATCH', PaymentConfirmationAlgorithm::key('RVG-P3-MATCH'));
$expiredAt = gmdate('Y-m-d H:i:s', time() - 7200);
$insertOrder->execute(['RVG-P3-MATCH', $customer['id'], 'MENUNGGU_PEMBAYARAN', 'MENUNGGU', 'QRIS', 0, null, $expiredAt, null, $snapshot, 200000, 220000, null, $t1, $t1]);
$orderMatch = (int) $db->lastInsertId();
$insertItem->execute([$orderMatch, $productId, 200000, 200000, 200000]);
$insertRes->execute([$orderMatch, $productId, $locationId, 'QRIS', 'res-p3-match']);
$insertAttempt->execute([$orderMatch, 'MIDTRANS_SANDBOX', $refMatch, 'QRIS', 220000, null, 'MENUNGGU', $expiredAt, null, $t1, $t1]);
$attemptMatch = (int) $db->lastInsertId();
$writeProviderState($fixture['directory'], $refMatch, [
  'order_id' => $refMatch,
  'custom_field1' => 'RVG-P3-MATCH',
  'transaction_id' => 'tx-' . $refMatch,
  'gross_amount' => '220000.00',
  'currency' => 'IDR',
  'payment_type' => 'qris',
  'merchant_id' => 'fixture-checkout',
  'status_code' => '200',
  'transaction_status' => 'settlement',
  'transaction_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600),
  'settlement_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600 - 10800),
]);

// Kasus C: MENUNGGU_PEMBAYARAN lewat batas waktu (Rp 170.000) -> mock gateway diset expire (uji penutupan otomatis T_04)
$refExpire = VendorPaymentGatewayAdapter::reference('RVG-P3-EXP', PaymentConfirmationAlgorithm::key('RVG-P3-EXP'));
$insertOrder->execute(['RVG-P3-EXP', $customer['id'], 'MENUNGGU_PEMBAYARAN', 'MENUNGGU', 'VIRTUAL_ACCOUNT', 0, null, $expiredAt, null, $snapshot, 150000, 170000, null, $t1, $t1]);
$orderExpire = (int) $db->lastInsertId();
$insertItem->execute([$orderExpire, $productId, 150000, 150000, 150000]);
$insertRes->execute([$orderExpire, $productId, $locationId, 'VIRTUAL_ACCOUNT', 'res-p3-exp']);
$insertAttempt->execute([$orderExpire, 'MIDTRANS_SANDBOX', $refExpire, 'VIRTUAL_ACCOUNT', 170000, null, 'MENUNGGU', $expiredAt, null, $t1, $t1]);
$attemptExpire = (int) $db->lastInsertId();
$writeProviderState($fixture['directory'], $refExpire, [
  'order_id' => $refExpire,
  'custom_field1' => 'RVG-P3-EXP',
  'transaction_id' => 'tx-' . $refExpire,
  'gross_amount' => '170000.00',
  'currency' => 'IDR',
  'payment_type' => 'bank_transfer',
  'merchant_id' => 'fixture-checkout',
  'status_code' => '407',
  'transaction_status' => 'expire',
  'transaction_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600),
]);

// Kasus D: PH_03 dengan respons gateway nominal tidak cocok (Rp 310.000 vs Rp 300.000)
$refMismatch = VendorPaymentGatewayAdapter::reference('RVG-P3-MISM', PaymentConfirmationAlgorithm::key('RVG-P3-MISM'));
$insertOrder->execute(['RVG-P3-MISM', $customer['id'], 'PERLU_PENANGANAN', 'PERLU_DITINJAU', 'QRIS', 0, 'PH_03', $t1, $t1, $snapshot, 290000, 310000, null, $t1, $t1]);
$orderMismatch = (int) $db->lastInsertId();
$insertItem->execute([$orderMismatch, $productId, 290000, 290000, 290000]);
$insertRes->execute([$orderMismatch, $productId, $locationId, 'QRIS', 'res-p3-mism']);
$insertAttempt->execute([$orderMismatch, 'MIDTRANS_SANDBOX', $refMismatch, 'QRIS', 310000, 300000, 'PERLU_DITINJAU', $t1, null, $t1, $t1]);
$attemptMismatch = (int) $db->lastInsertId();
$writeProviderState($fixture['directory'], $refMismatch, [
  'order_id' => $refMismatch,
  'custom_field1' => 'RVG-P3-MISM',
  'transaction_id' => 'tx-' . $refMismatch,
  'gross_amount' => '300000.00',
  'currency' => 'IDR',
  'payment_type' => 'qris',
  'merchant_id' => 'fixture-checkout',
  'status_code' => '200',
  'transaction_status' => 'settlement',
  'transaction_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600),
]);

if ($seedOnly)
{
  // Untuk seed browser E2E, pastikan kasus Match masih berada dalam batas bayar saat settlement terjadi
  $db->prepare('UPDATE pesanan SET waktu_batas_pembayaran = DATE_ADD(UTC_TIMESTAMP(), INTERVAL -5 MINUTE) WHERE id = ?')->execute([$orderMatch]);
  $writeProviderState($fixture['directory'], $refMatch, [
    'order_id' => $refMatch,
    'custom_field1' => 'RVG-P3-MATCH',
    'transaction_id' => 'tx-' . $refMatch,
    'gross_amount' => '220000.00',
    'currency' => 'IDR',
    'payment_type' => 'qris',
    'merchant_id' => 'fixture-checkout',
    'status_code' => '200',
    'transaction_status' => 'settlement',
    'transaction_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600 - 3600),
    'settlement_time' => gmdate('Y-m-d H:i:s', time() + 7 * 3600 - 1800),
  ]);
  echo json_encode([
    'seeded' => true,
    'attemptPh03' => (string) $attemptPh03,
    'refPh03' => $refPh03,
    'attemptMatch' => (string) $attemptMatch,
    'refMatch' => $refMatch,
    'attemptExpire' => (string) $attemptExpire,
    'refExpire' => $refExpire,
    'attemptMismatch' => (string) $attemptMismatch,
    'refMismatch' => $refMismatch,
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(0);
}

$passed = 0;
$assert = static function (bool $condition, string $label) use (&$passed): void
{
  if (!$condition)
  {
    throw new RuntimeException('Assertion failed: ' . $label);
  }
  $passed++;
};

$queue = new PaymentReviewQueue($db);
$gateway = checkoutFixtureGateway($fixture['directory']);
$algorithm = new PaymentConfirmationAlgorithm($db, $gateway);
$storage = new CatalogMediaStorage($fixture['directory'] . '/payment-review-evidence', $fixture['settings']['sessionSecret']);
$evidence = new ManualPaymentEvidence($db, $storage);
$finance = new FinancialReport($db);

// 1. Uji daftar & statistik PaymentReviewQueue awal
$listAll = $queue->page('', 1, 'all', 'attention', 5, true);
$assert($listAll['total'] === 4, 'initial open review cases count = 4');
$assert($listAll['summary']['review'] === 4, 'summary review = 4');
$assert($listAll['summary']['awaiting'] === 0, 'summary awaiting = 0');
$assert($listAll['summary']['resolved'] === 0, 'summary resolved = 0');
$assert($listAll['summary']['urgent'] === 4, 'summary urgent = 4');

$searchRes = $queue->page('RVG-P3-PH03', 1, 'all', 'newest', 5, true);
$assert($searchRes['total'] === 1 && $searchRes['items'][0]['id'] === (string) $attemptPh03, 'search finds PH_03 order');

$outstanding = $queue->outstanding();
$assert($outstanding['count'] === 4, 'outstanding count = 4');
$assert($outstanding['difference'] === 30000, 'verified difference = 20000 + 10000 = 30000');
$assert($outstanding['urgentCount'] === 4, 'outstanding urgent = 4');

// 2. Uji pemeriksaan gateway mismatch -> tidak mengubah status, menyimpan perbandingan nyata
$mismatchRes = $algorithm->review($attemptMismatch, $refMismatch, (int) $superA['id'], 'Periksa kasus selisih nominal 300rb vs 310rb.');
$assert($mismatchRes['matched'] === false, 'mismatch check returns matched=false');
$assert($mismatchRes['amount'] === 300000, 'mismatch returns gateway amount 300000');
$mismatchDetail = $queue->detail($attemptMismatch);
$assert($mismatchDetail['lastCheck'] === 'mismatch', 'mismatch detail lastCheck=mismatch');
$assert($mismatchDetail['comparison']['gatewayAmount'] === 300000, 'comparison captures gatewayAmount=300000');
$assert($mismatchDetail['comparison']['gatewayCurrency'] === 'IDR', 'comparison captures currency=IDR');
$assert($mismatchDetail['comparison']['gatewayOrder'] === 'RVG-P3-MISM', 'comparison captures gatewayOrder');
$assert($mismatchDetail['caseStatus'] === 'review', 'mismatch remains in review');

// 3. Uji pemeriksaan gateway KEDALUWARSA pada MENUNGGU_PEMBAYARAN -> menutup pesanan T_04 & menjadi resolved
$expRes = $algorithm->review($attemptExpire, $refExpire, (int) $superA['id'], 'Konfirmasi status kedaluwarsa transaksi VA.');
$assert($expRes['orderStatus'] === 'DIBATALKAN', 'expired review closes order to DIBATALKAN');
$expDetail = $queue->detail($attemptExpire);
$assert($expDetail['caseStatus'] === 'resolved', 'expired case moves to resolved');
$releasedRes = (int) $db->query("SELECT COUNT(*) FROM reservasi_stok_pesanan WHERE pesanan_id = $orderExpire AND status_reservasi = 'ACTIVE'")->fetchColumn();
$assert($releasedRes === 0, 'expired review releases active stock reservation');

// 4. Uji pemeriksaan gateway settlement cocok pada MENUNGGU_PEMBAYARAN -> jadi SIAP_DIPROSES & resolved
$matchRes = $algorithm->review($attemptMatch, $refMatch, (int) $superA['id'], 'Verifikasi settlement QRIS pesanan lewat batas.');
$assert($matchRes['matched'] === true && $matchRes['orderStatus'] === 'SIAP_DIPROSES', 'matched review settles order to SIAP_DIPROSES');
$matchDetail = $queue->detail($attemptMatch);
$assert($matchDetail['caseStatus'] === 'resolved' && $matchDetail['lastCheck'] === 'match', 'matched case moves to resolved with match');

// 5. Uji pemeriksaan gateway 503 UNAVAILABLE -> membuka jalur bukti manual & menolak propose sebelum gagal
$assert(!$evidence->canProposeWithoutApi($attemptPh03, 'MIDTRANS_SANDBOX', 'PERLU_DITINJAU', true, (int) $superA['id']),
  'cannot propose manual before gateway failure when gateway available');
$got503 = false;
try
{
  $algorithm->review($attemptPh03, $refPh03, (int) $superA['id'], 'Coba verifikasi saat gateway sedang gangguan 503.');
}
catch (HttpException $error)
{
  $got503 = $error->status === 503 && $error->errorCode === 'PAYMENT_GATEWAY_CHECK_FAILED';
}
$assert($got503, '503 gateway outage throws PAYMENT_GATEWAY_CHECK_FAILED');
$ph03AfterOutage = $queue->detail($attemptPh03);
$assert($ph03AfterOutage['lastCheck'] === 'unavailable', 'detail shows lastCheck=unavailable');
$assert($evidence->canProposeWithoutApi($attemptPh03, 'MIDTRANS_SANDBOX', 'PERLU_DITINJAU', true, (int) $superA['id']),
  'outage unlocks manual proposal');

// 6. Uji ajukan bukti manual -> status awaiting, terhubung ke SensitiveApprovalService (sen-...)
$imageB64 = base64_encode(file_get_contents(dirname(__DIR__, 2) . '/public/assets/images/products/plant.jpg'));
$proposal = $evidence->propose((int) $superA['id'], $ph03AfterOutage, [
  'id' => (string) $attemptPh03,
  'reference' => $refPh03,
  'amount' => 270000,
  'reason' => 'Bukti dasbor Midtrans menunjukkan pelunasan penuh 270000.',
  'evidence' => $imageB64,
], true);
$assert(str_starts_with($proposal['approvalId'], 'sen-'), 'proposal returns sen-* approvalId');
$assert(str_starts_with($proposal['approvalCode'], 'SEN-'), 'proposal returns SEN-* approvalCode');

$ph03Awaiting = $queue->detail($attemptPh03);
$assert($ph03Awaiting['caseStatus'] === 'awaiting', 'PH_03 moves to awaiting after proposal');
$assert($ph03Awaiting['activeApprovalId'] === $proposal['approvalId'], 'detail links activeApprovalId');

$senDetail = (new SensitiveApprovalService($db))->detail($superB, $proposal['approvalId'])['item'];
$assert($senDetail['type'] === 'reconciliation' && $senDetail['canApprove'] === true, 'SensitiveApprovalService sees reconciliation proposal as approvable by SuperAdmin B');

// Maker tidak boleh memutuskan usulannya sendiri
$makerBlocked = false;
try
{
  $evidence->decide((int) $superA['id'], [
    'id' => $proposal['id'],
    'approve' => true,
    'reason' => 'Coba setujui sendiri.',
    'currentPassword' => $fixture['password'],
  ]);
}
catch (HttpException $error)
{
  $makerBlocked = $error->status === 403 && $error->errorCode === 'SECOND_APPROVER_REQUIRED';
}
$assert($makerBlocked, 'maker cannot approve own manual evidence');

// Kata sandi salah ditolak 401
$badPwd = false;
try
{
  $evidence->decide((int) $superB['id'], [
    'id' => $proposal['id'],
    'approve' => true,
    'reason' => 'Coba kata sandi salah.',
    'currentPassword' => 'kata-sandi-keliru',
  ]);
}
catch (HttpException $error)
{
  $badPwd = $error->status === 401 && $error->errorCode === 'REAUTHENTICATION_REQUIRED';
}
$assert($badPwd, 'wrong password rejected with 401');

// SuperAdmin B menyetujui bukti manual -> pesanan SIAP_DIPROSES, kasus resolved, gambar WebP terbaca
$webp = $evidence->image((int) $proposal['id']);
$assert(str_starts_with($webp, 'RIFF'), 'stored manual evidence image is valid WebP');
$decided = $evidence->decide((int) $superB['id'], [
  'id' => $proposal['id'],
  'approve' => true,
  'reason' => 'Bukti dasbor Midtrans dan nominal 270000 cocok.',
  'currentPassword' => $fixture['password'],
]);
$assert($decided['status'] === 'DISETUJUI_DAN_DIEKSEKUSI', 'second SuperAdmin approves manual evidence');
$ph03Resolved = $queue->detail($attemptPh03);
$assert($ph03Resolved['caseStatus'] === 'resolved' && $ph03Resolved['orderStatus'] === 'SIAP_DIPROSES', 'PH_03 resolved and order SIAP_DIPROSES');

$afterSummary = $queue->page('', 1, 'all', 'newest', 5, true)['summary'];
$assert($afterSummary['review'] === 1 && $afterSummary['awaiting'] === 0 && $afterSummary['resolved'] === 3,
  'summary after resolutions: review=1, awaiting=0, resolved=3');

// 7. Uji Laporan Keuangan (FinancialReport)
$current = $finance->report(['period' => 'current']);
// Terverifikasi 28 hari terakhir: FIN01(320k) + FIN02(520k) + CODOK(180k) + MATCH(220k) + PH03(270k) = 1.510.000
$expectedPaid = 320000 + 520000 + 180000 + 220000 + 270000;
$assert($current['totals']['paid'] === $expectedPaid, 'current paid total = ' . $expectedPaid . ' (got ' . $current['totals']['paid'] . ')');
$assert($current['totals']['online'] === ($expectedPaid - 180000), 'current online total accurate');
$assert($current['totals']['codPaid'] === 180000, 'current codPaid = 180000');
$assert($current['totals']['refund'] === 100000, 'current settled refund = 100000 (excludes pending 75k)');
$assert($current['totals']['afterRefund'] === ($expectedPaid - 100000), 'afterRefund = paid - settled refund');
$assert($current['totals']['previousPaid'] === 400000, 'previous 28d comparison = 400000');
$assert($current['codPending'] === 240000 && $current['codPendingCount'] === 1, 'codPending excludes from paid and reports 240000');
$assert($current['refundPending'] === 75000 && $current['refundPendingCount'] === 1, 'refundPending reports 75000');
$assert($current['disputedTotal'] === 195000 && $current['disputedCount'] === 1, 'disputed reports 195000');
$assert(($current['refundReasons']['KOMPLAIN'] ?? 0) === 100000, 'refundReasons captures KOMPLAIN 100000');
$assert($current['review']['count'] === 1 && $current['review']['difference'] === 10000, 'financial report reflects remaining 1 review case diff 10000');
$assert(count($current['channels']) >= 3, 'channel breakdown populated');

$previous = $finance->report(['period' => 'previous']);
$assert($previous['totals']['paid'] === 400000, 'previous period paid = 400000');

$month = $finance->report(['period' => 'month']);
$assert($month['days'] >= 1 && count($month['weeks']) >= 1, 'month period works');

$customStart = $nowWib->modify('-14 days')->format('Y-m-d');
$customEnd = $nowWib->format('Y-m-d');
$custom = $finance->report(['period' => 'custom', 'start' => $customStart, 'end' => $customEnd]);
$assert($custom['totals']['paid'] === $expectedPaid, 'custom 15-day range matches current payments');

// Rentang custom invalid (> 366 hari) ditolak 422
$badRange = false;
try
{
  $finance->report(['period' => 'custom', 'start' => '2025-01-01', 'end' => '2026-12-24']);
}
catch (HttpException $error)
{
  $badRange = $error->status === 422;
}
$assert($badRange, 'custom range > 366 days rejected with 422');

// 8. Uji Ekspor CSV Teraudit
$adminDenied = false;
try
{
  $finance->exportCsv($admin, [
    'period' => 'current',
    'reason' => 'Admin tidak boleh ekspor keuangan.',
    'currentPassword' => $fixture['password'],
  ]);
}
catch (HttpException $error)
{
  $adminDenied = $error->status === 403;
}
$assert($adminDenied, 'Admin denied financial CSV export');

$exported = $finance->exportCsv($superA, [
  'period' => 'current',
  'reason' => 'Audit rekonsiliasi keuangan bulanan SuperAdmin.',
  'currentPassword' => $fixture['password'],
]);
$assert(str_starts_with($exported['csv'], "\xEF\xBB\xBF"), 'CSV starts with UTF-8 BOM');
$assert(str_contains($exported['csv'], 'RVG-P3-FIN01') && str_contains($exported['csv'], 'RFD-P3-001'), 'CSV includes paid & settled refund rows');
$assert(!str_contains($exported['csv'], 'customer@auth.example.test'), 'CSV excludes customer personal email');
$exportAudit = (int) $db->query("SELECT COUNT(*) FROM vw_log_audit WHERE kode_tindakan = 'FINANCIAL_REPORT_EXPORTED'")->fetchColumn();
$assert($exportAudit === 1, 'CSV export logged FINANCIAL_REPORT_EXPORTED in audit log');

// 8b. Uji Ekspor PDF Berdesain Teraudit
$adminPdfDenied = false;
try
{
  $finance->exportPdf($admin, [
    'period' => 'current',
    'reason' => 'Admin tidak boleh ekspor PDF keuangan.',
    'currentPassword' => $fixture['password'],
  ]);
}
catch (HttpException $error)
{
  $adminPdfDenied = $error->status === 403;
}
$assert($adminPdfDenied, 'Admin denied financial PDF export');

$exportedPdf = $finance->exportPdf($superA, [
  'period' => 'current',
  'reason' => 'Ekspor PDF berdesain untuk arsip laporan bulanan SuperAdmin.',
  'currentPassword' => $fixture['password'],
]);
$pdfBytes = base64_decode($exportedPdf['pdfBase64'], true);
$assert(is_string($pdfBytes) && str_starts_with($pdfBytes, '%PDF-1.4'), 'PDF starts with %PDF-1.4 header');
$assert(str_ends_with(trim($pdfBytes), '%%EOF'), 'PDF ends with %%EOF marker');
$assert(str_ends_with($exportedPdf['filename'], '.pdf') && strlen($pdfBytes) > 1500, 'PDF filename & size valid');
$assert($exportedPdf['rowCount'] === 6, 'PDF includes 5 verified payments + 1 settled refund = 6 rows');
$pdfAudit = (int) $db->query("SELECT COUNT(*) FROM vw_log_audit WHERE kode_tindakan = 'FINANCIAL_REPORT_EXPORTED'")->fetchColumn();
$assert($pdfAudit === 2, 'PDF export logged second FINANCIAL_REPORT_EXPORTED in audit log');

$sampleDir = dirname(__DIR__, 2) . '/storage/reports/uat-rekonsiliasi-keuangan';
if (!is_dir($sampleDir))
{
  mkdir($sampleDir, 0755, true);
}
file_put_contents($sampleDir . '/sample-financial-report.pdf', $pdfBytes);

// 9. Verifikasi rantai hash audit log tetap utuh
$chain = (new AuditChainVerifier($db))->verify();
$assert($chain['valid'] === true, 'audit hash chain remains valid');

echo json_encode(['passed' => $passed, 'auditEntries' => $chain['checked']], JSON_THROW_ON_ERROR) . PHP_EOL;
