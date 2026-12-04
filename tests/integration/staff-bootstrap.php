<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\InitialStaffOwners;
use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Http\HttpException;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$outbox = new AuthMailOutbox($connection, $crypto);
$service = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(static fn (): bool => false),
  $outbox, $fixture['settings']['sessionSecret'], 'https://auth.example.test');
$owners = [['name' => 'Local Owner One', 'email' => 'owner-one@auth.example.test'],
  ['name' => 'Local Owner Two', 'email' => 'owner-two@auth.example.test']];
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
    $check($error->errorCode === $code, $message);
    return;
  }
  throw new RuntimeException($message);
};
foreach ([[$owners[0]], [$owners[0], $owners[0]],
  [[...$owners[0], 'role' => 'SUPERADMIN'], $owners[1]]] as $invalid)
{
  try
  {
    InitialStaffOwners::validate($invalid);
    throw new RuntimeException('Invalid initial owners were accepted.');
  }
  catch (InvalidArgumentException)
  {
    $check(true, 'Invalid owner count, duplicate address or extra privileges are refused: ' . count($checks));
  }
}
$rejects(static fn () => $service->bootstrap($owners), 'BOOTSTRAP_ALREADY_STARTED',
  'An existing active SuperAdmin closes initial bootstrap');
// This generated, guarded fixture has only one synthetic SuperAdmin and no business records.
$delete = $connection->prepare("DELETE FROM akun_pengguna WHERE email = ? AND peran = 'SUPERADMIN'");
$delete->execute(['superadmin@auth.example.test']);
$collision = [$owners[0], ['name' => 'Local Collision', 'email' => 'customer@auth.example.test']];
$rejects(static fn () => $service->bootstrap($collision), 'BOOTSTRAP_EMAIL_UNAVAILABLE',
  'An existing customer email cannot be elevated to SuperAdmin');
$check((int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN'")->fetchColumn() === 0
  && (int) $connection->query('SELECT COUNT(*) FROM antrean_keluar')->fetchColumn() === 0,
  'A second-owner collision rolls back both account creation and email enqueue');
$other = authFixtureConnection($fixture);
$lockName = 'rylva-initial-staff-' . substr(hash('sha256', $fixture['database']), 0, 40);
$lock = $other->prepare('SELECT GET_LOCK(?, 0)');
$lock->execute([$lockName]);
try
{
  $rejects(static fn () => $service->bootstrap($owners), 'BOOTSTRAP_BUSY',
    'A competing CLI connection cannot run bootstrap while the database lock is held');
}
finally
{
  $release = $other->prepare('SELECT RELEASE_LOCK(?)');
  $release->execute([$lockName]);
}
$result = $service->bootstrap($owners);
$check($result['queued'] === 2 && count($result['messageIds']) === 2, 'Bootstrap queues exactly two owner invitations atomically');
$accounts = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN' ORDER BY email")->fetchAll(PDO::FETCH_ASSOC);
$check(count($accounts) === 2 && array_reduce($accounts, static fn (bool $valid, array $account): bool => $valid
  && $account['status_akun'] === 'BELUM_TERVERIFIKASI' && $account['hash_kata_sandi'] === null
  && !$account['status_mfa_aktif'] && $account['rahasia_mfa_terenkripsi'] === null, true),
  'Initial owners have neither a default password nor active access before MFA enrollment');
$check((int) $connection->query("SELECT COUNT(*) FROM log_peristiwa_keamanan
  WHERE jenis_peristiwa = 'STAFF_BOOTSTRAP_INVITATION'")->fetchColumn() === 2,
  'Both initial invitations record a security event in the same transaction');
$readMail = $connection->prepare('SELECT muatan_data_json FROM antrean_keluar WHERE id = ?');
$readMail->execute([$result['messageIds'][0]]);
$payload = json_decode($readMail->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$check(isset($payload['encrypted']) && !str_contains(json_encode($payload), '#activation='),
  'Raw invitation URLs are encrypted in the outbox');
$privateMail = json_decode($crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
preg_match('/#activation=([a-f0-9]{64})/', $privateMail['body'], $matches);
$oldToken = $matches[1];
$storedHash = $connection->query("SELECT hash_kode_atau_token FROM kode_verifikasi ORDER BY id LIMIT 1")->fetchColumn();
$check($storedHash === hash_hmac('sha256', $oldToken, $fixture['settings']['sessionSecret']) && $storedHash !== $oldToken,
  'The verification table stores only the HMAC of the activation token');
$rejects(static fn () => $service->bootstrap($owners), 'BOOTSTRAP_ALREADY_STARTED', 'A second apply cannot create additional owners');
$rejects(static fn () => $service->bootstrap([$owners[0], ['name' => 'Other Owner', 'email' => 'other@auth.example.test']], true),
  'BOOTSTRAP_OWNER_MISMATCH', 'Pending invitations cannot be transferred to a different owner');
$resent = $service->bootstrap(array_reverse($owners), true);
$check($resent['queued'] === 2 && (int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN'")->fetchColumn() === 2,
  'Explicit resend reuses only the two pending original accounts');
$check((int) $connection->query('SELECT COUNT(*) FROM kode_verifikasi WHERE waktu_dibatalkan IS NOT NULL')->fetchColumn() === 2,
  'Resend cancels both previous activation tokens');
$rejects(static fn () => $service->prepare($oldToken, $fixture['password']), 'INVITATION_UNAVAILABLE',
  'A cancelled initial token cannot start enrollment');
$processed = 0;
while ($processed < 8 && $outbox->deliverNext(new AuthFixtureMailTransport($fixture['directory']), 'auth.example.test'))
{
  $processed++;
}
$messages = array_map(static fn (string $line): array => json_decode($line, true, 16, JSON_THROW_ON_ERROR),
  file($fixture['directory'] . '/mail.jsonl', FILE_IGNORE_NEW_LINES));
$check(count($messages) === 2 && str_contains($messages[0]['htmlBody'], 'Undangan SuperAdmin')
  && !str_contains($messages[0]['body'], $fixture['password']),
  'Only current invitations are delivered, with a branded SuperAdmin action and no password');
$tokens = [];
foreach ($messages as $message)
{
  preg_match('/#activation=([a-f0-9]{64})/', $message['body'], $matches);
  $tokens[] = $matches[1];
}
$enrollment = $service->prepare($tokens[0], $fixture['password']);
$check($enrollment['public']['role'] === 'SUPERADMIN' && preg_match('/^[A-Z2-7]{32}$/D', $enrollment['public']['secret']) === 1,
  'Initial owners follow the same password and authenticator enrollment as invited staff');
$rejects(static fn () => $service->complete($enrollment['pending'], 'wrong'), 'MFA_INVALID',
  'Incorrect TOTP leaves bootstrap activation incomplete and retryable');
$activated = $service->complete($enrollment['pending'], (new TotpMfaService())->code($enrollment['public']['secret'], time()));
$check(count($activated['backupCodes']) === 10 && count(array_unique($activated['backupCodes'])) === 10,
  'A successfully enrolled SuperAdmin receives ten unique backup codes once');
$read = $connection->prepare('SELECT * FROM akun_pengguna WHERE id = ?');
$read->execute([$activated['accountId']]);
$account = $read->fetch(PDO::FETCH_ASSOC);
$hashes = json_decode($account['hash_kode_cadangan_mfa'], true, 16, JSON_THROW_ON_ERROR);
$check($account['status_akun'] === 'AKTIF' && $account['status_mfa_aktif']
  && !str_contains($account['rahasia_mfa_terenkripsi'], $enrollment['public']['secret'])
  && !str_contains($account['hash_kode_cadangan_mfa'], $activated['backupCodes'][0]) && count($hashes) === 10,
  'Activation stores encrypted TOTP and only backup-code hashes');
$rejects(static fn () => $service->prepare($tokens[0], $fixture['password']), 'INVITATION_UNAVAILABLE',
  'Successful owner activation consumes its invitation');
$remaining = $service->bootstrap($owners, true);
$check($remaining['queued'] === 1, 'Resend can recover only the remaining unactivated original owner');
$read->execute([$activated['accountId']]);
$unchanged = $read->fetch(PDO::FETCH_ASSOC);
$check($unchanged['hash_kata_sandi'] === $account['hash_kata_sandi']
  && $unchanged['rahasia_mfa_terenkripsi'] === $account['rahasia_mfa_terenkripsi']
  && $unchanged['hash_kode_cadangan_mfa'] === $account['hash_kode_cadangan_mfa'],
  'Recovering the pending second owner leaves active-owner credentials and backup codes untouched');
$rejects(static fn () => $service->prepare($tokens[1], $fixture['password']), 'INVITATION_UNAVAILABLE',
  'Reissuing the remaining invitation cancels its previous token');
$readMail->execute([$remaining['messageIds'][0]]);
$payload = json_decode($readMail->fetchColumn(), true, 16, JSON_THROW_ON_ERROR);
$message = json_decode($crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
preg_match('/#activation=([a-f0-9]{64})/', $message['body'], $matches);
$second = $service->prepare($matches[1], $fixture['password']);
$service->complete($second['pending'], (new TotpMfaService())->code($second['public']['secret'], time()));
$check((int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN'
  AND status_akun = 'AKTIF' AND status_mfa_aktif = 1")->fetchColumn() === 2,
  'Both named owners must enroll before the minimum two active SuperAdmins is satisfied');
$rejects(static fn () => $service->bootstrap($owners, true), 'BOOTSTRAP_CLOSED',
  'Once both owners activate, CLI resend cannot reset or replace any SuperAdmin');
$report = ['passed' => true, 'count' => count($checks), 'engine' => str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql',
  'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
file_put_contents($fixture['root'] . '/storage/reports/foundation/staff-bootstrap-' . $report['engine'] . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'engine' => $report['engine']], JSON_THROW_ON_ERROR) . PHP_EOL;
