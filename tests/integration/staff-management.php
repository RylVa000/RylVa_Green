<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\StaffManagementService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($connection, $crypto);
$enrollment = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(static fn (): bool => false),
  $outbox, $fixture['settings']['sessionSecret'], 'https://auth.example.test');
$management = new StaffManagementService($connection, $enrollment);
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$rejects = static function (callable $operation, string $code, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, $message . ' (got ' . $error->errorCode . ')');
    return;
  }
  throw new RuntimeException($message);
};
$passwordHash = (new PasswordHasher())->hash($fixture['password']);
$insertAccount = static function (string $role, string $email, string $name, string $status, bool $credentials)
  use ($connection, $crypto, $passwordHash): int
{
  $statement = $connection->prepare('INSERT INTO akun_pengguna (peran, email, nama_lengkap, status_akun,
    hash_kata_sandi, rahasia_mfa_terenkripsi, status_mfa_aktif) VALUES (?, ?, ?, ?, ?, ?, ?)');
  $statement->execute([$role, $email, $name, $status, $credentials ? $passwordHash : null,
    $credentials ? $crypto->encrypt('JBSWY3DPEHPK3PXP') : null, $credentials ? 1 : 0]);
  return (int) $connection->lastInsertId();
};
$insertSession = static function (int $accountId, string $label) use ($connection): void
{
  $statement = $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi,
    alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, waktu_kedaluwarsa)
    VALUES (?, ?, 'STAF', ?, '203.0.113.9', '203.0.113', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR))");
  $statement->execute([hash('sha256', 'session-' . $label), $accountId, hash('sha256', 'csrf-' . $label), hash('sha256', 'agent')]);
};
$activationToken = static function (int $messageId) use ($connection, $crypto): string
{
  $read = $connection->prepare('SELECT muatan_data_json FROM antrean_keluar WHERE id = ?');
  $read->execute([$messageId]);
  $payload = json_decode((string) $read->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
  $private = json_decode($crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
  preg_match('/#activation=([a-f0-9]{64})/', $private['body'], $matches);
  return $matches[1];
};
$auditCount = static function (string $action, string $result = 'BERHASIL') use ($connection): int
{
  $statement = $connection->prepare('SELECT COUNT(*) FROM log_audit WHERE kode_tindakan = ? AND hasil_tindakan = ?');
  $statement->execute([$action, $result]);
  return (int) $statement->fetchColumn();
};
$account = static function (int $id) use ($connection): array
{
  $statement = $connection->prepare('SELECT * FROM akun_pengguna WHERE id = ?');
  $statement->execute([$id]);
  return $statement->fetch(PDO::FETCH_ASSOC);
};
$activeInvitations = static function (int $id) use ($connection): int
{
  $statement = $connection->prepare("SELECT COUNT(*) FROM kode_verifikasi WHERE akun_pengguna_id = ?
    AND tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN' AND waktu_digunakan IS NULL AND waktu_dibatalkan IS NULL
    AND waktu_kedaluwarsa > UTC_TIMESTAMP()");
  $statement->execute([$id]);
  return (int) $statement->fetchColumn();
};
$managerId = $insertAccount('SUPERADMIN', 'manager@auth.example.test', 'Manager Staf', 'AKTIF', true);
$peerId = (int) $connection->query("SELECT id FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetchColumn();
$check($peerId > 0, 'The fixture provides its original SuperAdmin as the second SuperAdmin');
$adminId = $insertAccount('ADMIN', 'admin-active@auth.example.test', 'Admin Aktif', 'AKTIF', true);
$pendingId = $insertAccount('ADMIN', 'admin-pending@auth.example.test', 'Admin Menunggu', 'BELUM_TERVERIFIKASI', false);
$customerId = (int) $connection->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$insertSession($adminId, 'one');
$insertSession($adminId, 'two');
$manager = ['id' => $managerId, 'peran' => 'SUPERADMIN'];
$password = $fixture['password'];
$command = static fn (int $id, array $extra = []): array => [...['accountId' => $id, 'currentPassword' => $password,
  'reason' => 'Permintaan resmi pemilik toko untuk pengujian'], ...$extra];
$listing = $management->list($manager);
$ids = array_column($listing, 'id');
$check(in_array($adminId, $ids, true) && in_array($pendingId, $ids, true) && in_array($peerId, $ids, true)
  && !in_array($customerId, $ids, true), 'The staff list contains SuperAdmin and Admin accounts but no customers');
$pending = array_values(array_filter($listing, static fn (array $row): bool => $row['id'] === $pendingId))[0];
$check($pending['status'] === 'BELUM_TERVERIFIKASI' && $pending['invitationExpiresAt'] === null && $pending['mfaActive'] === false,
  'A pending Admin without an invitation shows no invitation expiry');
$rejects(static fn () => $management->list(['id' => $adminId, 'peran' => 'ADMIN']), 'ACCESS_DENIED', 'An Admin cannot list staff accounts');
$rejects(static fn () => $management->deactivate(['id' => $adminId, 'peran' => 'ADMIN'], $command($pendingId)), 'ACCESS_DENIED',
  'An Admin cannot run staff management commands');
$rejects(static fn () => $management->deactivate($manager, $command($adminId, ['currentPassword' => 'wrong-password'])),
  'REAUTHENTICATION_REQUIRED', 'A wrong SuperAdmin password is refused before any change');
$check($account($adminId)['status_akun'] === 'AKTIF' && $auditCount('STAFF_ACCOUNT_DEACTIVATED', 'DITOLAK') === 1
  && $auditCount('STAFF_ACCOUNT_DEACTIVATED') === 0, 'A refused reauthentication changes nothing and is audited as DITOLAK');
$rejects(static fn () => $management->deactivate($manager, $command($adminId, ['reason' => 'pendek'])),
  'VALIDATION_FAILED', 'A reason shorter than ten characters is refused');
$rejects(static fn () => $management->deactivate($manager, $command($peerId)), 'STAFF_TARGET_NOT_ALLOWED',
  'A SuperAdmin account cannot be managed through this service');
$rejects(static fn () => $management->deactivate($manager, $command($customerId)), 'STAFF_NOT_FOUND',
  'A customer account is not found as staff');
$rejects(static fn () => $management->deactivate($manager, $command(999999999)), 'STAFF_NOT_FOUND',
  'An unknown account is not found');
$rejects(static fn () => $management->resendInvitation($manager, $command($adminId)), 'STAFF_NOT_PENDING',
  'An already activated Admin cannot be re-invited');
$sent = $management->resendInvitation($manager, $command($pendingId));
$check($sent['accountId'] === $pendingId && $sent['messageId'] > 0 && $activeInvitations($pendingId) === 1
  && $auditCount('STAFF_INVITATION_REISSUED') === 1, 'Resending creates exactly one active invitation and one audit entry');
$firstToken = $activationToken($sent['messageId']);
$again = $management->resendInvitation($manager, $command($pendingId));
$check($activeInvitations($pendingId) === 1 && $activationToken($again['messageId']) !== $firstToken,
  'Resending again cancels the previous token and keeps a single active invitation');
$rejects(static fn () => $enrollment->prepare($firstToken, $fixture['password']), 'INVITATION_UNAVAILABLE',
  'A replaced invitation token cannot start enrollment');
$listed = array_values(array_filter($management->list($manager), static fn (array $row): bool => $row['id'] === $pendingId))[0];
$check($listed['invitationExpiresAt'] !== null && str_ends_with($listed['invitationExpiresAt'], 'Z'),
  'The staff list shows the invitation expiry in UTC');
$management->revokeInvitation($manager, $command($pendingId));
$check($activeInvitations($pendingId) === 0 && $account($pendingId)['status_akun'] === 'BELUM_TERVERIFIKASI'
  && $auditCount('STAFF_INVITATION_REVOKED') === 1, 'Revoking cancels the invitation while keeping the pending account');
$rejects(static fn () => $management->revokeInvitation($manager, $command($pendingId)), 'INVITATION_NOT_ACTIVE',
  'Revoking without an active invitation is refused');
$rejects(static fn () => $management->reactivate($manager, $command($pendingId)), 'STAFF_NOT_DEACTIVATED',
  'A pending account cannot be reactivated');
$customerId = (int) $connection->query("SELECT id FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$assignedOrder = $connection->prepare("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, pemilik_penanganan_akun_id,
  snapshot_alamat_pengiriman, kode_kurir_pilihan, layanan_kurir_pilihan,
  subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  VALUES ('RV-STAFF-ASSIGN', ?, ?, '{}', 'MOCK', 'MOCK', 1000, 0, 1000)");
$assignedOrder->execute([$customerId, $adminId]);
$assignedOrderId = (int) $connection->lastInsertId();
$deactivated = $management->deactivate($manager, $command($adminId, ['reason' => 'Admin berhenti bertugas pada toko']));
$check($deactivated['assignmentsReleased'] === 1
  && $connection->query('SELECT pemilik_penanganan_akun_id FROM pesanan WHERE id = ' . $assignedOrderId)->fetchColumn() === null,
  'Deactivation returns ongoing order assignments to the queue');
$row = $account($adminId);
$check($row['status_akun'] === 'DINONAKTIFKAN' && $row['alasan_penonaktifan'] === 'Admin berhenti bertugas pada toko'
  && (int) $row['dinonaktifkan_oleh_akun_id'] === $managerId && $deactivated['sessionsRevoked'] === 2,
  'Deactivation stores the reason and actor and reports two revoked sessions');
$check((int) $connection->query("SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id = $adminId AND waktu_dicabut IS NOT NULL
  AND alasan_pencabutan = 'AKUN_NONAKTIF'")->fetchColumn() === 2
  && (int) $connection->query("SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id = $adminId AND waktu_dicabut IS NULL")->fetchColumn() === 0,
  'Deactivation revokes every active session of the Admin immediately');
$rejects(static fn () => $management->deactivate($manager, $command($adminId)), 'STAFF_NOT_ACTIVE',
  'A deactivated Admin cannot be deactivated again');
$rejects(static fn () => $management->resetAdminMfa($manager, $command($adminId, ['identityVerified' => true])), 'STAFF_NOT_ACTIVE',
  'A deactivated Admin cannot have MFA reset');
$management->reactivate($manager, $command($adminId));
$row = $account($adminId);
$check($row['status_akun'] === 'AKTIF' && $row['alasan_penonaktifan'] === null && $row['dinonaktifkan_oleh_akun_id'] === null
  && $auditCount('STAFF_ACCOUNT_REACTIVATED') === 1, 'Reactivation restores access and clears the deactivation fields');
$unrecoverable = $insertAccount('ADMIN', 'admin-unrecoverable@auth.example.test', 'Admin Belum Aktif', 'BELUM_TERVERIFIKASI', false);
$connection->exec("UPDATE akun_pengguna SET status_akun = 'DINONAKTIFKAN', alasan_penonaktifan = 'Pengujian' WHERE id = $unrecoverable");
$rejects(static fn () => $management->reactivate($manager, $command($unrecoverable)), 'STAFF_NOT_RECOVERABLE',
  'An account that never finished activation cannot be reactivated');
$rejects(static fn () => $management->resetAdminMfa($manager, $command($adminId)), 'VALIDATION_FAILED',
  'MFA reset requires an explicit identity verification statement');
$insertSession($adminId, 'three');
$reset = $management->resetAdminMfa($manager, $command($adminId, ['identityVerified' => true,
  'reason' => 'Identitas diverifikasi lewat panggilan video dengan pemilik']));
$row = $account($adminId);
$check($row['status_akun'] === 'BELUM_TERVERIFIKASI' && $row['hash_kata_sandi'] === null && $row['rahasia_mfa_terenkripsi'] === null
  && !$row['status_mfa_aktif'] && $row['hash_kode_cadangan_mfa'] === null && $row['counter_mfa_terakhir'] === null,
  'MFA reset clears the password, authenticator secret, backup codes and counter');
$check($reset['sessionsRevoked'] === 1 && $activeInvitations($adminId) === 1 && $auditCount('STAFF_MFA_RESET') === 1,
  'MFA reset revokes sessions, issues one fresh activation link and writes one audit entry');
$check((int) $connection->query("SELECT COUNT(*) FROM antrean_keluar WHERE akun_penerima_id = $adminId
  AND kode_templat_notifikasi = 'N_17'")->fetchColumn() === 1, 'MFA reset queues a separate N-17 security notice');
$token = $activationToken($reset['messageId']);
$prepared = $enrollment->prepare($token, $fixture['password']);
$completed = $enrollment->complete($prepared['pending'], (new TotpMfaService())->code($prepared['public']['secret'], time()));
$row = $account($adminId);
$check($completed['role'] === 'ADMIN' && $row['status_akun'] === 'AKTIF' && $row['status_mfa_aktif']
  && is_string($row['hash_kata_sandi']) && is_string($row['rahasia_mfa_terenkripsi']),
  'The Admin re-enrolls through the activation link and regains active access with new MFA');
$invitedByEmail = $enrollment->invite($manager, ['email' => 'new-admin@auth.example.test', 'name' => 'Admin Baru',
  'currentPassword' => $password]);
$enrollment->invite($manager, ['email' => 'new-admin@auth.example.test', 'name' => 'Admin Baru', 'currentPassword' => $password]);
$check($invitedByEmail > 0 && $auditCount('STAFF_INVITATION_CREATED') === 1 && $auditCount('STAFF_INVITATION_REISSUED') === 3,
  'The existing invite flow now writes CREATED and REISSUED audit entries');
$rejects(static fn () => $enrollment->invite($manager, ['email' => 'rejected-admin@auth.example.test', 'name' => 'Ditolak',
  'currentPassword' => 'wrong-password']), 'REAUTHENTICATION_REQUIRED', 'Invite still requires SuperAdmin reauthentication');
$check((int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE email = 'rejected-admin@auth.example.test'")->fetchColumn() === 0,
  'A refused invite creates no account');
$leaks = (int) $connection->query("SELECT COUNT(*) FROM log_audit WHERE CAST(nilai_sebelum_json AS CHAR) LIKE '%example.test%'
  OR CAST(nilai_sesudah_json AS CHAR) LIKE '%example.test%' OR alasan_tindakan LIKE '%example.test%'")->fetchColumn();
$check($leaks === 0, 'Audit snapshots hold account ids and statuses, never email addresses');
$chain = (new AuditChainVerifier($connection))->verify();
$check($chain['valid'] === true && $chain['checked'] >= 12, 'The audit chain stays valid after all staff management operations');
$report = ['passed' => true, 'count' => count($checks), 'engine' => str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql',
  'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
file_put_contents($fixture['root'] . '/storage/reports/foundation/staff-management-' . $report['engine'] . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'engine' => $report['engine']], JSON_THROW_ON_ERROR) . PHP_EOL;
