<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\CustomerDeletionService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new CustomerDeletionService($connection);
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Customer deletion refuses ' . $code);
    return;
  }
  throw new RuntimeException('Expected deletion refusal: ' . $code);
};
$customer = $connection->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$actor = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN'")->fetch(PDO::FETCH_ASSOC);
$id = (int) $customer['id'];
$command = ['accountId' => $id, 'currentPassword' => $fixture['password'], 'reason' => 'Pengajuan pelanggan telah diperiksa dan diproses', 'confirmed' => true];
$check($service->available(), 'The numbered migration enables deletion requests');
$rejects(static fn () => $service->anonymize($actor, $command), 'DELETION_NOT_REQUESTED');
$rejects(static fn () => $service->request($id, ['expectedVersion' => 999, 'currentPassword' => $fixture['password']]), 'ACCOUNT_CONFLICT');
$rejects(static fn () => $service->request($id, ['expectedVersion' => $customer['versi_profil'], 'currentPassword' => 'wrong-password']), 'WRONG_PASSWORD');
$service->request($id, ['expectedVersion' => $customer['versi_profil'], 'currentPassword' => $fixture['password']]);
$check($service->summary($id)['deletion'] !== null && count($service->pending()) === 1, 'The customer request persists without anonymizing the account');
$rejects(static fn () => $service->anonymize(['peran' => 'ADMIN'], $command), 'ACCESS_DENIED');
$rejects(static fn () => $service->anonymize($actor, [...$command, 'confirmed' => false]), 'VALIDATION_FAILED');
$rejects(static fn () => $service->anonymize($actor, [...$command, 'currentPassword' => 'wrong-password']), 'REAUTHENTICATION_REQUIRED');
$order = $connection->prepare("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, snapshot_alamat_pengiriman,
  kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  VALUES ('RV-TEST-DELETE', ?, ?, 'MOCK', 'MOCK', 1000, 0, 1000)");
$snapshot = json_encode(['name' => 'Retained transaction recipient', 'address' => 'Historical address'], JSON_THROW_ON_ERROR);
$order->execute([$id, $snapshot]);
$orderId = (int) $connection->lastInsertId();
$check($service->summary($id)['hasActiveTransactions'], 'An active order blocks anonymization');
$rejects(static fn () => $service->anonymize($actor, $command), 'ACTIVE_TRANSACTIONS');
$connection->exec("UPDATE pesanan SET status_pesanan = 'DIBATALKAN', status_pembayaran = 'DIBATALKAN', alasan_pembatalan_kode = 'PELANGGAN' WHERE id = " . $orderId);
$check(!$service->summary($id)['hasActiveTransactions'], 'A terminal order without unresolved payment permits review');
$connection->exec("UPDATE pesanan SET status_pembayaran = 'SENGKETA' WHERE id = " . $orderId);
$rejects(static fn () => $service->anonymize($actor, $command), 'ACTIVE_TRANSACTIONS');
$connection->exec("UPDATE pesanan SET status_pembayaran = 'DIBATALKAN' WHERE id = " . $orderId);
$address = $connection->prepare("INSERT INTO alamat_pengguna (akun_pengguna_id, nama_penerima,
  nomor_telepon_penerima, alamat_lengkap, kelurahan, kecamatan, kota_kabupaten, provinsi, kode_pos)
  VALUES (?, 'Penerima Fixture', '+628123456789', 'Alamat privat fixture', 'Wilayah', 'Kecamatan', 'Kota', 'Provinsi', '12345')");
$address->execute([$id]);
$identity = $connection->prepare("INSERT INTO identitas_eksternal (akun_pengguna_id, subjek_penyedia_id, email_penyedia)
  VALUES (?, 'deletion-fixture-subject', 'private@auth.example.test')");
$identity->execute([$id]);
$session = $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi,
  token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, waktu_kedaluwarsa, muatan_sesi)
  VALUES (?, ?, 'PELANGGAN', ?, '127.0.0.1', '127.0.0', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 'private-fixture')");
$session->execute([hash('sha256', 'deletion-session'), $id, hash('sha256', 'deletion-csrf'), hash('sha256', 'deletion-agent')]);
$service->anonymize($actor, $command);
$account = $connection->query('SELECT * FROM akun_pengguna WHERE id = ' . $id)->fetch(PDO::FETCH_ASSOC);
$check($account['status_akun'] === 'DIANONIMKAN' && $account['hash_kata_sandi'] === null
  && $account['nomor_telepon'] === null && $account['email'] !== $customer['email'], 'Anonimization removes account credentials and direct identity');
$check((int) $connection->query('SELECT COUNT(*) FROM identitas_eksternal WHERE akun_pengguna_id = ' . $id)->fetchColumn() === 0,
  'Anonymization unlinks external identities');
$check((int) $connection->query('SELECT COUNT(*) FROM alamat_pengguna WHERE akun_pengguna_id = ' . $id
  . " AND (status_aktif = 1 OR nomor_telepon_penerima <> '' OR titik_lintang IS NOT NULL)")->fetchColumn() === 0,
  'Anonymization removes address contact details and coordinates');
$check((int) $connection->query('SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id = ' . $id
  . ' AND (waktu_dicabut IS NULL OR muatan_sesi IS NOT NULL)')->fetchColumn() === 0,
  'Anonymization revokes and clears existing sessions');
$check($service->pending() === [], 'An anonymized account leaves the pending queue');
$check(json_decode($connection->query('SELECT snapshot_alamat_pengiriman FROM pesanan WHERE id = ' . $orderId)->fetchColumn(), true)
  === json_decode($snapshot, true),
  'Transaction snapshots and amounts remain unchanged for retention');
$check($service->anonymize($actor, $command)['alreadyAnonymized'], 'Repeating a confirmed operation is idempotent');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'Deletion request and anonymization preserve the audit chain');
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
$engine = str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql';
file_put_contents($fixture['root'] . '/storage/reports/foundation/customer-deletion-' . $engine . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
