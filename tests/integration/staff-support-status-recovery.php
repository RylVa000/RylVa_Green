<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminEmergencyResetService;
use RylvaGreen\Domain\Accounts\Services\SuperAdminRecoveryService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Domain\Audit\Services\SensitiveApprovalService;
use RylvaGreen\Domain\System\StaffSystemStatusService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';

$fixture = authFixture();
$db = authFixtureConnection($fixture);
$seedOnly = in_array('--seed', $argv, true);

// Siapkan SuperAdmin kedua untuk menguji isolasi dan pemulihan penuh
$db->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, hash_kata_sandi,
    rahasia_mfa_terenkripsi, status_mfa_aktif, status_akun)
  SELECT 'SUPERADMIN', 'recovery-owner@auth.example.test', 'SuperAdmin Kedua', hash_kata_sandi,
    rahasia_mfa_terenkripsi, 1, 'AKTIF' FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'");

// Siapkan SuperAdmin nonaktif untuk menguji penolakan reset akun nonaktif
$db->exec("INSERT IGNORE INTO akun_pengguna (peran, email, nama_lengkap, status_mfa_aktif, status_akun)
  VALUES ('SUPERADMIN', 'disabled-sa@auth.example.test', 'SuperAdmin Nonaktif', 0, 'DINONAKTIFKAN')");

// Siapkan 1 email outbox terkirim + 1 email outbox gagal permanen aman dalam 24 jam terakhir
$superA = $db->query("SELECT * FROM akun_pengguna WHERE email = 'superadmin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$superB = $db->query("SELECT * FROM akun_pengguna WHERE email = 'recovery-owner@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$admin = $db->query("SELECT * FROM akun_pengguna WHERE email = 'admin@auth.example.test'")->fetch(PDO::FETCH_ASSOC);
$customer = $db->query("SELECT * FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetch(PDO::FETCH_ASSOC);

$insertOutbox = $db->prepare("INSERT INTO antrean_keluar
  (kode_templat_notifikasi, kanal_pengiriman, akun_penerima_id, alamat_tujuan, subjek_pesan, muatan_data_json,
   kunci_idempotensi_kirim, status_pengiriman_pesan, jumlah_percobaan_kirim, waktu_percobaan_berikutnya,
   pesan_kesalahan_terakhir, waktu_terkirim)
  VALUES (?, 'EMAIL', ?, ?, ?, ?, ?, ?, ?, UTC_TIMESTAMP(), ?, ?)");
$insertOutbox->execute([
  'N_06', (int) $customer['id'], $customer['email'], 'Pesanan dikonfirmasi',
  json_encode(['purpose' => 'business'], JSON_THROW_ON_ERROR),
  'p4-sent-' . bin2hex(random_bytes(4)), 'TERKIRIM', 1, null, gmdate('Y-m-d H:i:s'),
]);
$insertOutbox->execute([
  'N_07', (int) $superA['id'], $superA['email'], 'Notifikasi uji gagal',
  json_encode(['purpose' => 'business'], JSON_THROW_ON_ERROR),
  'p4-fail-' . bin2hex(random_bytes(4)), 'GAGAL_PERMANEN', 6, 'SMTP_RATE_LIMITED', null,
]);

if ($seedOnly)
{
  echo json_encode([
    'seeded' => true,
    'adminEmail' => $admin['email'],
    'superAdminEmail' => $superA['email'],
    'secondSuperAdminEmail' => $superB['email'],
  ], JSON_THROW_ON_ERROR) . PHP_EOL;
  exit(0);
}

$passed = 0;
$check = static function (bool $condition, string $label) use (&$passed): void
{
  if (!$condition)
  {
    fwrite(STDERR, "FAIL: {$label}\n");
    exit(1);
  }
  $passed++;
};

$expectException = static function (callable $fn, string $expectedCode, string $label) use (&$passed): void
{
  try
  {
    $fn();
  }
  catch (HttpException $error)
  {
    if ($error->errorCode === $expectedCode)
    {
      $passed++;
      return;
    }
    fwrite(STDERR, "FAIL: {$label} (expected {$expectedCode}, got {$error->errorCode})\n");
    exit(1);
  }
  fwrite(STDERR, "FAIL: {$label} (no HttpException thrown)\n");
  exit(1);
};

// 1. Uji StaffSystemStatusService untuk ADMIN vs SUPERADMIN
$statusService = new StaffSystemStatusService($db);
$adminStatus = $statusService->snapshot('ADMIN');
$superStatus = $statusService->snapshot('SUPERADMIN');

$check($adminStatus['role'] === 'ADMIN', 'Admin status role is ADMIN');
$check($adminStatus['environment']['databaseConnected'] === true, 'Database connected in Admin status');
$check(count($adminStatus['services']) === 5, 'Five core services reported');
$check($adminStatus['sessionPolicy']['idleMinutes'] === 30 && $adminStatus['sessionPolicy']['maxHours'] === 8, 'Admin session policy matches 30m/8h');
$check($adminStatus['auditIntegrity'] === null, 'Admin does not receive SuperAdmin audit integrity details');
$check($adminStatus['operationalQueue']['pendingSensitiveApprovals'] === null, 'Admin does not receive sensitive approvals count');
$check($adminStatus['mailOutbox']['lastErrorCode'] === null, 'Admin does not receive outbox error diagnostics');
$check($adminStatus['mailOutbox']['sent24h'] >= 1, 'Sent outbox count reflects 24h sent email');
$check($adminStatus['mailOutbox']['permFailed24h'] >= 1, 'Permanent failed outbox count reflects 24h failure');

$check($superStatus['role'] === 'SUPERADMIN', 'SuperAdmin status role is SUPERADMIN');
$check($superStatus['sessionPolicy']['idleMinutes'] === 15 && $superStatus['sessionPolicy']['maxHours'] === 4, 'SuperAdmin session policy matches 15m/4h');
$check(is_array($superStatus['auditIntegrity']) && $superStatus['auditIntegrity']['chainHealthy'] === true, 'SuperAdmin receives healthy audit chain status');
$check($superStatus['mailOutbox']['lastErrorCode'] === 'SMTP_RATE_LIMITED', 'SuperAdmin receives safe outbox error code');
$check(is_int($superStatus['operationalQueue']['pendingSensitiveApprovals']), 'SuperAdmin receives pending sensitive approvals count');
$encodedStatus = json_encode($superStatus, JSON_THROW_ON_ERROR);
$check(!str_contains($encodedStatus, (string) $customer['email']), 'Status payload leaks zero customer emails');
$check(!str_contains($encodedStatus, (string) $superA['email']), 'Status payload leaks zero staff emails');

// 2. Uji SuperAdminEmergencyResetService (inspect + penolakan + reset penuh + re-aktivasi)
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($db, $crypto);
$enrollment = new StaffEnrollmentService(
  $db,
  $crypto,
  new PasswordPolicy(static fn (string $password): bool => false),
  $outbox,
  $fixture['settings']['sessionSecret'],
  'https://uat.rylvagreen.biz.id'
);
$emergency = new SuperAdminEmergencyResetService($db, $enrollment, new AuditLogService($db));

// Tambahkan sesi aktif + kode verifikasi aktif + permintaan recovery terbuka pada SuperAdmin kedua
$db->prepare("INSERT INTO sesi_login
  (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi, token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir,
   hash_agen_pengguna, info_agen_pengguna, status_mfa_terverifikasi, waktu_kedaluwarsa)
  VALUES (?, ?, 'STAF', ?, '127.0.0.1', '127.0.0.0/24', ?, 'Test Browser', 1, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 4 HOUR))")
  ->execute([
    hash('sha256', 'sa-b-session-' . bin2hex(random_bytes(8))),
    (int) $superB['id'],
    bin2hex(random_bytes(32)),
    hash('sha256', 'Test Browser'),
  ]);
$db->prepare("INSERT INTO kode_verifikasi
  (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
  VALUES (?, 'AKTIVASI_AKUN_ADMIN', ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 5 MINUTE), '127.0.0.1')")
  ->execute([(int) $superB['id'], $superB['email'], hash('sha256', 'old-code')]);
$db->prepare("INSERT INTO persetujuan_operasi_sensitif
  (jenis_operasi, jenis_objek_target, id_objek_target, pengaju_akun_id, alasan_tertulis_pengajuan, usulan_perubahan_json, status_persetujuan)
  VALUES ('RESET_MFA_SUPERADMIN', 'akun_pengguna', ?, ?, 'Uji permintaan recovery terbuka', '{}', 'MENUNGGU_PERSETUJUAN_KEDUA')")
  ->execute([(int) $superB['id'], (int) $superB['id']]);

$inspectedSa = $emergency->inspect($superB['email']);
$check($inspectedSa['found'] === true && $inspectedSa['eligible'] === true, 'Inspect finds eligible SuperAdmin');
$check($inspectedSa['activeSessions'] === 1 && $inspectedSa['pendingRecoveries'] === 1, 'Inspect counts active session and pending recovery');

$inspectedAdmin = $emergency->inspect($admin['email']);
$check($inspectedAdmin['found'] === false && $inspectedAdmin['eligible'] === false && $inspectedAdmin['role'] === 'NON_SUPERADMIN', 'Inspect marks Admin as non-SuperAdmin');

$inspectedMissing = $emergency->inspect('tidak-ada@auth.example.test');
$check($inspectedMissing['found'] === false && $inspectedMissing['eligible'] === false, 'Inspect handles missing email safely');

$expectException(
  static fn () => $emergency->reset($superB['email'], 'Pemilik kehilangan sandi dan perangkat autentikator.', false),
  'CONFIRMATION_REQUIRED',
  'Reject reset without owner confirmation flag'
);
$expectException(
  static fn () => $emergency->reset($superB['email'], 'singkat', true),
  'VALIDATION_FAILED',
  'Reject reset with short reason'
);
$expectException(
  static fn () => $emergency->reset($admin['email'], 'Mencoba reset Admin via CLI darurat SuperAdmin.', true),
  'SUPERADMIN_ONLY',
  'Reject Admin account in SuperAdmin CLI emergency reset'
);
$expectException(
  static fn () => $emergency->reset($customer['email'], 'Mencoba reset Customer via CLI darurat SuperAdmin.', true),
  'SUPERADMIN_ONLY',
  'Reject Customer account in SuperAdmin CLI emergency reset'
);
$expectException(
  static fn () => $emergency->reset('disabled-sa@auth.example.test', 'Mencoba reset SuperAdmin yang sudah nonaktif.', true),
  'ACCOUNT_INACTIVE',
  'Reject deactivated SuperAdmin account'
);

$resetResult = $emergency->reset(
  $superB['email'],
  'Pemilik SuperAdmin kedua kehilangan sandi dan autentikator; diverifikasi langsung.',
  true
);
$check($resetResult['status'] === 'BELUM_TERVERIFIKASI' && $resetResult['mfaActive'] === false, 'Reset sets account to BELUM_TERVERIFIKASI and disables old MFA');
$check($resetResult['sessionsRevoked'] === 1, 'Reset revokes active SuperAdmin session');
$check($resetResult['codesCancelled'] >= 1, 'Reset cancels existing verification codes');
$check($resetResult['recoveriesClosed'] === 1, 'Reset closes stale pending recovery request');
$check($resetResult['auditId'] > 0 && $resetResult['messageId'] > 0, 'Reset records audit log and queues activation email');

$refreshedSa = $db->prepare('SELECT * FROM akun_pengguna WHERE id = ?');
$refreshedSa->execute([(int) $superB['id']]);
$saAfter = $refreshedSa->fetch(PDO::FETCH_ASSOC);
$check($saAfter['hash_kata_sandi'] === null && $saAfter['rahasia_mfa_terenkripsi'] === null && $saAfter['hash_kode_cadangan_mfa'] === null, 'All old credentials wiped from DB');

$revokedCount = (int) $db->query("SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id = " . (int) $superB['id'] . " AND waktu_dicabut IS NOT NULL AND alasan_pencabutan = 'RESET_MFA'")->fetchColumn();
$check($revokedCount === 1, 'Session marked revoked with RESET_MFA reason');

$auditRow = $db->prepare('SELECT kode_tindakan, hasil_tindakan, peran_pelaku FROM vw_log_audit WHERE id = ?');
$auditRow->execute([$resetResult['auditId']]);
$auditEntry = $auditRow->fetch(PDO::FETCH_ASSOC);
$check($auditEntry['kode_tindakan'] === 'SUPERADMIN_EMERGENCY_CREDENTIAL_RESET' && $auditEntry['hasil_tindakan'] === 'BERHASIL', 'Audit log records SUPERADMIN_EMERGENCY_CREDENTIAL_RESET');

$chain = (new AuditChainVerifier($db))->verify();
$check($chain['valid'] === true, 'Audit log hash chain remains 100% valid after emergency reset');

// 3. Verifikasi email N_17 dan N_01 di antrean keluar serta alur aktivasi ulang end-to-end
$mailRows = $db->prepare('SELECT kode_templat_notifikasi, alamat_tujuan, muatan_data_json FROM antrean_keluar WHERE akun_penerima_id = ? ORDER BY id DESC LIMIT 2');
$mailRows->execute([(int) $superB['id']]);
$queuedMails = $mailRows->fetchAll(PDO::FETCH_ASSOC);
$templates = array_column($queuedMails, 'kode_templat_notifikasi');
$check(in_array('N_01', $templates, true) && in_array('N_17', $templates, true), 'Both N_01 activation and N_17 security alert emails are queued');

$activationRow = null;
foreach ($queuedMails as $m)
{
  if ($m['kode_templat_notifikasi'] === 'N_01')
  {
    $activationRow = $m;
    break;
  }
}
$payloadJson = json_decode((string) $activationRow['muatan_data_json'], true, 16, JSON_THROW_ON_ERROR);
$decryptedPayload = json_decode($crypto->decrypt((string) $payloadJson['encrypted']), true, 16, JSON_THROW_ON_ERROR);
$decryptedBody = (string) ($decryptedPayload['body'] ?? '');
$check(preg_match('/#activation=([a-f0-9]{64})/', $decryptedBody, $tokenMatch) === 1, 'Activation email contains valid 64-hex token link');

$prepared = $enrollment->prepare($tokenMatch[1], 'SandiBaruSuperAdmin#2026!');
$check($prepared['public']['role'] === 'SUPERADMIN' && is_string($prepared['public']['secret']), 'SuperAdmin can prepare new password & MFA secret from emergency link');
$totp = (new TotpMfaService())->code($prepared['public']['secret'], time());
$activated = $enrollment->complete($prepared['pending'], $totp);
$check($activated['role'] === 'SUPERADMIN' && count($activated['backupCodes']) >= 8, 'SuperAdmin re-activation completes with new MFA and fresh backup codes');

$finalSa = $db->prepare('SELECT status_akun, status_mfa_aktif FROM akun_pengguna WHERE id = ?');
$finalSa->execute([(int) $superB['id']]);
$finalRow = $finalSa->fetch(PDO::FETCH_ASSOC);
$check($finalRow['status_akun'] === 'AKTIF' && (int) $finalRow['status_mfa_aktif'] === 1, 'SuperAdmin account is AKTIF with MFA re-enabled');

// 4. Uji eksekusi CLI bin/staff-recovery.php (--check dan --apply) dengan .env uji terisolasi
$envFile = $fixture['directory'] . '/recovery-cli-test.env';
$dbCfg = $fixture['connection'];
$envLines = [
  'APP_ENV=testing',
  'BACKEND_ENABLED=true',
  'APP_BASE_URL=https://uat.rylvagreen.biz.id',
  'DB_HOST=' . $dbCfg['host'],
  'DB_PORT=' . $dbCfg['port'],
  'DB_NAME=' . $fixture['database'],
  'DB_USER=' . $dbCfg['user'],
  'DB_PASSWORD=' . $dbCfg['password'],
  'APP_KEY=' . $fixture['settings']['appKey'],
  'SESSION_SECRET=' . $fixture['settings']['sessionSecret'],
  'SMTP_HOST=smtp.example.test',
  'SMTP_PORT=587',
  'SMTP_USER=noreply@example.test',
  'SMTP_PASSWORD=test-only-not-sent',
  'EMAIL_FROM=noreply@example.test',
  'SMTP_ENCRYPTION=tls',
];
file_put_contents($envFile, implode("\n", $envLines) . "\n");

$runCli = static function (array $args) use ($envFile): array
{
  $descriptors = [1 => ['pipe', 'w'], 2 => ['pipe', 'w']];
  $cmd = array_merge([PHP_BINARY, dirname(__DIR__, 2) . '/bin/staff-recovery.php'], $args);
  $env = array_merge($_ENV, getenv() ?: [], ['RYLVA_ENV_FILE' => $envFile]);
  $proc = proc_open($cmd, $descriptors, $pipes, dirname(__DIR__, 2), $env);
  $stdout = stream_get_contents($pipes[1]);
  $stderr = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $code = proc_close($proc);
  return ['code' => $code, 'stdout' => trim((string) $stdout), 'stderr' => trim((string) $stderr)];
};

$cliCheck = $runCli(['--check', '--email=' . $superB['email']]);
$check($cliCheck['code'] === 0, 'CLI --check exits with 0');
$cliCheckData = json_decode($cliCheck['stdout'], true, 16, JSON_THROW_ON_ERROR);
$check($cliCheckData['found'] === true && $cliCheckData['eligible'] === true && $cliCheckData['smtpConfigured'] === true && $cliCheckData['databaseChanges'] === 0, 'CLI --check reports eligible SuperAdmin with zero DB changes');

$cliRefused = $runCli(['--apply', '--email=' . $admin['email'], '--reason=Alasan uji penolakan admin CLI', '--confirm-owner']);
$check($cliRefused['code'] === 1 && str_contains($cliRefused['stderr'], 'SUPERADMIN_ONLY'), 'CLI --apply refuses Admin target');

$cliApply = $runCli(['--apply', '--email=' . $superB['email'], '--reason=Uji CLI pemulihan darurat kedua tanpa kebocoran rahasia', '--confirm-owner']);
$check($cliApply['code'] === 0, 'CLI --apply exits with 0 for SuperAdmin');
$cliApplyData = json_decode($cliApply['stdout'], true, 16, JSON_THROW_ON_ERROR);
$check($cliApplyData['resetCompleted'] === true && $cliApplyData['activationQueued'] === true && $cliApplyData['passwordsCreated'] === 0, 'CLI --apply outputs safe summary JSON');
$check(!str_contains($cliApply['stdout'], '#activation='), 'CLI --apply never prints activation token to stdout');

// Aktifkan kembali SuperAdmin kedua agar bisa menguji alur banding web hilang sandi & MFA (P4 R2)
$mailAfterCli = $db->prepare("SELECT muatan_data_json FROM antrean_keluar WHERE akun_penerima_id = ? AND kode_templat_notifikasi = 'N_01' ORDER BY id DESC LIMIT 1");
$mailAfterCli->execute([(int) $superB['id']]);
$cliPayload = json_decode((string) $mailAfterCli->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$cliDecrypted = json_decode($crypto->decrypt((string) $cliPayload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
preg_match('/#activation=([a-f0-9]{64})/', (string) ($cliDecrypted['body'] ?? ''), $cliToken);
$prepReactivate = $enrollment->prepare($cliToken[1], 'SandiAktifLagi#2026!');
$enrollment->complete($prepReactivate['pending'], (new TotpMfaService())->code($prepReactivate['public']['secret'], time()));

// 5. Uji alur banding web SuperAdmin hilang kata sandi / MFA ke SuperAdmin kedua
$recoveryService = new SuperAdminRecoveryService(
  $db,
  $enrollment,
  $outbox,
  $fixture['settings']['sessionSecret'],
  'https://uat.rylvagreen.biz.id'
);
$check($recoveryService->issueLostCredentials($admin['email']) === null, 'Lost-access issue returns null for Admin (anti-enumeration)');
$check($recoveryService->issueLostCredentials($customer['email']) === null, 'Lost-access issue returns null for Customer (anti-enumeration)');
$check($recoveryService->issueLostCredentials('disabled-sa@auth.example.test') === null, 'Lost-access issue returns null for deactivated SuperAdmin');
$check($recoveryService->issueLostCredentials('unknown@auth.example.test') === null, 'Lost-access issue returns null for unknown email');

$issuedLost = $recoveryService->issueLostCredentials($superB['email']);
$check(is_array($issuedLost) && ($issuedLost['proof']['identityProof'] ?? '') === SuperAdminRecoveryService::PROOF_EMAIL_LOST_CREDENTIALS, 'Lost-access code issued for active SuperAdmin with backup owner');

$codeRow = $db->prepare('SELECT muatan_data_json FROM antrean_keluar WHERE id = ?');
$codeRow->execute([$issuedLost['messageId']]);
$codePayload = json_decode((string) $codeRow->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$codeBody = json_decode($crypto->decrypt((string) $codePayload['encrypted']), true, 16, JSON_THROW_ON_ERROR)['body'] ?? '';
$check(preg_match('/Kode konfirmasi Anda:\s*([0-9]{6})/', $codeBody, $codeMatch) === 1, 'Lost-access email contains 6-digit code');

$expectException(
  static fn () => $recoveryService->requestLostCredentials($issuedLost['proof'], '000000', 'Pemilik kehilangan sandi dan MFA.'),
  'RECOVERY_PROOF_INVALID',
  'Reject invalid 6-digit lost-access code'
);

$appealId = $recoveryService->requestLostCredentials(
  $issuedLost['proof'],
  $codeMatch[1],
  'Pemilik lupa kata sandi sekaligus kehilangan perangkat autentikator.'
);
$check($appealId > 0, 'Lost-access appeal recorded in persetujuan_operasi_sensitif');

$pendingList = $recoveryService->pending();
$foundPending = array_values(array_filter($pendingList, static fn (array $r): bool => $r['id'] === $appealId));
$check(count($foundPending) === 1 && $foundPending[0]['identityProof'] === SuperAdminRecoveryService::PROOF_EMAIL_LOST_CREDENTIALS, 'Pending recovery list exposes EMAIL_ONLY_LOST_CREDENTIALS proof mode');

$sensitiveService = new SensitiveApprovalService($db);
$detail = $sensitiveService->detail($superA, 'sen-' . $appealId);
$check(str_contains((string) ($detail['item']['title'] ?? ''), 'Banding hilang sandi/MFA'), 'Sensitive approval detail shows lost-credentials appeal title');

$expectException(
  static fn () => $recoveryService->decide($superB, [
    'requestId' => $appealId,
    'reason' => 'Mencoba menyetujui pengajuan diri sendiri',
    'currentPassword' => 'SandiAktifLagi#2026!',
    'identityVerified' => true,
  ], true),
  'SECOND_APPROVER_REQUIRED',
  'Reject self-approval of SuperAdmin lost-access appeal'
);
$expectException(
  static fn () => $recoveryService->decide($admin, [
    'requestId' => $appealId,
    'reason' => 'Admin mencoba menyetujui pemulihan SuperAdmin',
    'currentPassword' => $fixture['password'],
    'identityVerified' => true,
  ], true),
  'ACCESS_DENIED',
  'Reject Admin approving SuperAdmin lost-access appeal'
);

$approved = $sensitiveService->decide($superA, 'test-session-hash', [
  'id' => 'sen-' . $appealId,
  'approve' => true,
  'version' => $detail['item']['version'],
  'reason' => 'Identitas pemilik diverifikasi langsung via video call dan dokumen internal.',
  'currentPassword' => $fixture['password'],
  'identityVerified' => true,
], null, $recoveryService, true);
$check(($approved['status'] ?? '') === 'approved' && !empty($approved['messageId']), 'Second SuperAdmin approves lost-access appeal through SensitiveApprovalService');

$saAfterAppeal = $db->prepare('SELECT status_akun, status_mfa_aktif, hash_kata_sandi FROM akun_pengguna WHERE id = ?');
$saAfterAppeal->execute([(int) $superB['id']]);
$saAppealRow = $saAfterAppeal->fetch(PDO::FETCH_ASSOC);
$check($saAppealRow['status_akun'] === 'BELUM_TERVERIFIKASI' && (int) $saAppealRow['status_mfa_aktif'] === 0 && $saAppealRow['hash_kata_sandi'] === null, 'Approved lost-access appeal clears old password/MFA and queues re-activation');

$finalChain = (new AuditChainVerifier($db))->verify();
$check($finalChain['valid'] === true, 'Final audit hash chain remains valid after CLI and web appeal flows');

echo json_encode([
  'passed' => $passed,
  'auditChainValid' => $finalChain['valid'],
  'auditEntriesChecked' => $finalChain['checked'],
], JSON_THROW_ON_ERROR) . PHP_EOL;
