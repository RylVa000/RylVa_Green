<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffProfileService;
use RylvaGreen\Domain\Accounts\Services\StaffMfaService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Security\MySqlSessionHandler;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\SessionService;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$settings = [...$fixture['settings'], 'baseUrl' => 'http://127.0.0.1'];
$service = new StaffProfileService($connection, $settings, static fn (string $password): bool => false);
$checks = [];
$check = static function (bool $passed, string $message) use (&$checks, $fixture): void
{
  if (!$passed)
  {
    file_put_contents($fixture['directory'] . '/staff-profile-failure.json', json_encode(['failedCheck' => $message,
      'completedChecks' => $checks], JSON_THROW_ON_ERROR));
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$reject = static function (callable $operation, string $code) use ($check): void
{
  try
  {
    $operation();
  }
  catch (HttpException $error)
  {
    $check($error->errorCode === $code, 'Expected rejection: ' . $code);
    return;
  }
  throw new RuntimeException('Expected rejection was not raised: ' . $code);
};
$accounts = $connection->query('SELECT * FROM akun_pengguna')->fetchAll(PDO::FETCH_ASSOC);
$byRole = array_column($accounts, null, 'peran');
$owner = $byRole['SUPERADMIN'];
$admin = $byRole['ADMIN'];
$customer = $byRole['CUSTOMER'];
$makeSession = static function (array $account, string $channel = 'STAF', bool $verified = true, bool $expired = false) use ($connection): array
{
  $rawId = bin2hex(random_bytes(24));
  $csrf = bin2hex(random_bytes(32));
  $payload = serialize(['accountId' => (int) $account['id'], 'role' => $account['peran'],
    'mfaVerified' => $verified, 'issuedAt' => time(), 'csrfToken' => $csrf]);
  $create = $connection->prepare('INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, jenis_kanal_sesi,
    token_csrf_sesi, alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, info_agen_pengguna,
    status_mfa_terverifikasi, waktu_kedaluwarsa, muatan_sesi) VALUES (?, ?, ?, ?, ?, ?, ?, ?, ?, ?, ?)');
  $create->execute([hash('sha256', $rawId), $account['id'], $channel, $csrf, '127.0.0.1', '127.0.0.0',
    hash('sha256', 'Fixture'), 'Fixture browser', (int) $verified, gmdate('Y-m-d H:i:s', time() + ($expired ? -60 : 900)), $payload]);
  return ['id' => (string) $connection->lastInsertId(), 'rawId' => $rawId, 'hash' => hash('sha256', $rawId), 'payload' => $payload];
};
$current = $makeSession($owner);
$other = $makeSession($owner);
$foreign = $makeSession($admin);
$customerSession = $makeSession($customer, 'PELANGGAN', false);
$expired = $makeSession($owner, expired: true);
$pending = $makeSession($owner, verified: false);
$countAudit = static fn (): int => (int) $connection->query('SELECT COUNT(*) FROM vw_log_audit')->fetchColumn();
$rawAccount = static function (int $id) use ($connection): array
{
  $read = $connection->prepare('SELECT * FROM akun_pengguna WHERE id = ?');
  $read->execute([$id]);
  return $read->fetch(PDO::FETCH_ASSOC);
};
$readSession = static function (string $id) use ($connection): array
{
  $read = $connection->prepare('SELECT * FROM sesi_login WHERE id = ?');
  $read->execute([$id]);
  return $read->fetch(PDO::FETCH_ASSOC);
};
$snapshot = static fn (): array => $service->snapshot($owner, $current['hash']);
$input = static fn (array $values): array => ['expectedVersion' => $snapshot()['version'], ...$values];
$profile = ['name' => 'Pemilik Uji Baru', 'phone' => '08123456789'];
$check($countAudit() === 0 && count($snapshot()['sessions']) === 2, 'Reading the profile does not write audit and lists only live own MFA sessions');
$check($snapshot()['email'] === $owner['email'] && $snapshot()['email'] !== $admin['email'] && !isset($snapshot()['hash_kata_sandi']),
  'The snapshot excludes other identities and credential hashes');
$reject(static fn () => $service->snapshot($customer, $customerSession['hash']), 'ACCESS_DENIED');
$reject(static fn () => $service->snapshot([...$owner, 'peran' => 'ADMIN'], $current['hash']), 'ACCESS_DENIED');
$reject(static fn () => $service->snapshot($owner, $foreign['hash']), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'profile', $input([...$profile, 'peran' => 'SUPERADMIN'])), 'VALIDATION_FAILED');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'profile', $input([...$profile, 'email' => 'other@example.test'])), 'VALIDATION_FAILED');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'profile', $input([...$profile, 'phone' => 'abc'])), 'VALIDATION_FAILED');
$oldVersion = $snapshot()['version'];
$result = $service->mutate($owner, $current['hash'], 'profile', $input($profile));
$check($result['account']['version'] === $oldVersion + 1 && $result['account']['name'] === $profile['name']
  && $result['account']['phone'] === '+628123456789' && $result['account']['email'] === $owner['email'],
  'The profile saves a normalized name and phone without changing identity or role');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'profile', ['expectedVersion' => $oldVersion, ...$profile]), 'ACCOUNT_CONFLICT');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'profile', $input($profile)), 'ACCOUNT_UNCHANGED');
$service->mutate($admin, $foreign['hash'], 'profile', ['expectedVersion' => (int) $admin['versi_profil'],
  'name' => 'Admin Uji Baru', 'phone' => '']);
$check($service->snapshot($admin, $foreign['hash'])['name'] === 'Admin Uji Baru', 'Admin and SuperAdmin can each edit their own profile');
$newPassword = 'Staff-Changed-' . bin2hex(random_bytes(12));
$passwordInput = ['currentPassword' => $fixture['password'], 'newPassword' => $newPassword, 'confirmPassword' => $newPassword];
$reject(static fn () => $service->mutate($owner, $current['hash'], 'password', $input([...$passwordInput, 'currentPassword' => 'wrong'])), 'WRONG_PASSWORD');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'password', $input([...$passwordInput, 'newPassword' => 'short', 'confirmPassword' => 'short'])), 'PASSWORD_INVALID');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'password', $input([...$passwordInput, 'confirmPassword' => 'different'])), 'VALIDATION_FAILED');
$reject(static fn () => $service->mutate($owner, $current['hash'], 'password', $input([...$passwordInput,
  'newPassword' => $fixture['password'], 'confirmPassword' => $fixture['password']])), 'PASSWORD_REUSED');
$breached = new StaffProfileService($connection, $settings, static fn (string $password): bool => true);
$reject(static fn () => $breached->mutate($owner, $current['hash'], 'password', $input($passwordInput)), 'PASSWORD_COMMON');
$offline = new StaffProfileService($connection, $settings, static fn (string $password): bool => false, false);
$reject(static fn () => $offline->mutate($owner, $current['hash'], 'password', $input($passwordInput)), 'EMAIL_UNAVAILABLE');
$check(!$offline->snapshot($owner, $current['hash'])['capabilities']['password'], 'Unavailable notification configuration disables only password changes');
foreach ([$foreign, $current, $customerSession, $expired, $pending] as $ineligible)
{
  $reject(static fn () => $service->mutate($owner, $current['hash'], 'revokeSession',
    $input(['id' => $ineligible['id'], 'currentPassword' => $fixture['password']])), 'SESSION_NOT_FOUND');
}
$beforeFailure = $rawAccount((int) $owner['id']);
$beforeAudit = $countAudit();
$connection->exec("CREATE TRIGGER test_staff_profile_audit_failure AFTER INSERT ON log_audit FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Controlled fixture failure'");
try
{
  foreach (['profile' => [...$profile, 'name' => 'Rollback Test'], 'password' => $passwordInput,
    'revokeSession' => ['id' => $other['id'], 'currentPassword' => $fixture['password']]] as $action => $values)
  {
    try
    {
      $service->mutate($owner, $current['hash'], $action, $input($values));
      throw new RuntimeException('Controlled audit failure was ignored.');
    }
    catch (PDOException)
    {
      $check($rawAccount((int) $owner['id']) === $beforeFailure && $countAudit() === $beforeAudit,
        'Audit failure rolls back account changes for ' . $action);
      $check($readSession($other['id'])['waktu_dicabut'] === null
        && (int) $connection->query('SELECT COUNT(*) FROM antrean_keluar')->fetchColumn() === 0,
        'Audit failure also preserves sessions and outbox for ' . $action);
    }
  }
}
finally
{
  $connection->exec('DROP TRIGGER test_staff_profile_audit_failure');
}
$revoked = $service->mutate($owner, $current['hash'], 'revokeSession', $input(['id' => $other['id'], 'currentPassword' => $fixture['password']]));
$check($revoked['sessionsRevoked'] === 1 && count($snapshot()['sessions']) === 1
  && $readSession($other['id'])['muatan_sesi'] === null, 'Revoking a selected device clears its payload and preserves this device');
$reject(static fn () => $service->mutate($owner, $other['hash'], 'profile', $input([...$profile, 'name' => 'Late Request'])), 'AUTHENTICATION_REQUIRED');
$_SESSION = unserialize($other['payload'], ['allowed_classes' => false]);
$handler = new MySqlSessionHandler($connection, 'STAF', '127.0.0.1', 'Fixture browser');
try
{
  $handler->write($other['rawId'], serialize($_SESSION));
  $check(!$handler->validateId($other['rawId']) && $readSession($other['id'])['muatan_sesi'] === null
    && (int) $readSession($other['id'])['akun_pengguna_id'] === (int) $owner['id'],
    'A delayed session write cannot restore revoked payloads or replace their owner');
}
finally
{
  $handler->close();
}
$another = $makeSession($owner);
$oldProof = hash_hmac('sha256', 'staff-pending-password:' . $beforeFailure['hash_kata_sandi'], $settings['sessionSecret']);
$saved = $service->mutate($owner, $current['hash'], 'password', $input($passwordInput));
$latest = $rawAccount((int) $owner['id']);
$hasher = new PasswordHasher();
$check($hasher->verify($newPassword, $latest['hash_kata_sandi']) && !$hasher->verify($fixture['password'], $latest['hash_kata_sandi']),
  'The new password works and the old password no longer matches');
$check($saved['notificationQueued'] && $readSession($another['id'])['muatan_sesi'] === null
  && $readSession($foreign['id'])['waktu_dicabut'] === null && count($snapshot()['sessions']) === 1,
  'Changing password revokes other own sessions while preserving this device and other staff');
$check($latest['rahasia_mfa_terenkripsi'] === $beforeFailure['rahasia_mfa_terenkripsi']
  && $latest['hash_kode_cadangan_mfa'] === $beforeFailure['hash_kode_cadangan_mfa'], 'Password changes preserve the authenticator and backup codes');
$check((int) $connection->query("SELECT COUNT(*) FROM antrean_keluar WHERE kode_templat_notifikasi = 'N_17'")->fetchColumn() === 1,
  'Exactly one encrypted security notification is queued with the password change');
$mfa = new StaffMfaService($connection, new SecretBoxCrypto($settings['appKey']), $settings['sessionSecret']);
$totp = (new TotpMfaService())->code($fixture['totpSecret'], time());
$reject(static fn () => $mfa->verify((int) $owner['id'], $totp, $oldProof), 'AUTHENTICATION_REQUIRED');
$reject(static fn () => $mfa->verifyBackup((int) $owner['id'], 'AAAA-BBBB-CCCC-DDDD-EEEE', $oldProof), 'AUTHENTICATION_REQUIRED');
$check($rawAccount((int) $owner['id'])['counter_mfa_terakhir'] === $beforeFailure['counter_mfa_terakhir'],
  'A stale password challenge consumes neither TOTP nor backup proof');
$proof = hash_hmac('sha256', 'staff-pending-password:' . $latest['hash_kata_sandi'], $settings['sessionSecret']);
$check($mfa->verify((int) $owner['id'], $totp, $proof)['id'] === $latest['id'], 'A fresh password challenge can still complete MFA');
$lateLogin = new SessionService($connection, 'STAF');
try
{
  $reject(static fn () => $lateLogin->authenticate($beforeFailure, true), 'AUTHENTICATION_REQUIRED');
}
finally
{
  $lateLogin->close();
}
$check(count($snapshot()['sessions']) === 1, 'A stale MFA result cannot register an active session after a concurrent password change');
$audit = json_encode($connection->query('SELECT nilai_sebelum_json, nilai_sesudah_json FROM vw_log_audit')->fetchAll(PDO::FETCH_ASSOC));
$check(!str_contains($audit, $fixture['password']) && !str_contains($audit, $newPassword)
  && !str_contains($audit, $fixture['totpSecret']) && !str_contains($audit, $oldProof), 'Audit contains no passwords, MFA secrets or credential proofs');
$check(count($snapshot()['activity']) > 0 && count($snapshot()['activity']) <= 30, 'The profile reads real own account activity');
$check((new AuditChainVerifier($connection))->verify()['valid'], 'The complete audit chain remains valid');
echo json_encode(['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'hostingOperations' => 0, 'realProvidersUsed' => false], JSON_THROW_ON_ERROR) . PHP_EOL;
