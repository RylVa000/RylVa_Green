<?php
declare(strict_types=1);

use RylvaGreen\Domain\Accounts\Services\StaffEnrollmentService;
use RylvaGreen\Domain\Accounts\Services\CustomerAuthService;
use RylvaGreen\Domain\Accounts\Services\EmailChallengeService;
use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Infrastructure\Mail\AuthMailOutbox;
use RylvaGreen\Infrastructure\Security\PasswordPolicy;
use RylvaGreen\Infrastructure\Security\PasswordHasher;
use RylvaGreen\Infrastructure\Security\SecretBoxCrypto;
use RylvaGreen\Infrastructure\Security\TotpMfaService;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$projectRoot = dirname(__DIR__, 2);
$tool = $projectRoot . '/tools/maintenance/convert-initial-staff-owners.php';
$root = $fixture['directory'] . '/owner-conversion-release';
foreach (['config', 'vendor', 'storage/audit'] as $directory)
{
  mkdir($root . '/' . $directory, 0700, true);
}
file_put_contents($root . '/vendor/autoload.php', '<?php require '
  . var_export($projectRoot . '/vendor/autoload.php', true) . ';');
$owners = [['name' => 'Owner One', 'email' => 'owner-one@conversion.example.test'],
  ['name' => 'Owner Two', 'email' => 'owner-two@conversion.example.test']];
$writeOwners = static function (array $values) use ($root): void
{
  file_put_contents($root . '/config/staff-bootstrap.local.json', json_encode(['owners' => $values], JSON_THROW_ON_ERROR));
};
$writeOwners($owners);
$environment = [
  'APP_ENV' => 'testing', 'APP_BASE_URL' => 'https://auth.example.test', 'BACKEND_ENABLED' => 'true',
  'APP_KEY' => $fixture['settings']['appKey'], 'SESSION_SECRET' => $fixture['settings']['sessionSecret'],
  'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $fixture['connection']['port'],
  'DB_NAME' => $fixture['database'], 'DB_USER' => $fixture['connection']['user'],
  'DB_PASSWORD' => $fixture['connection']['password'], 'SMTP_HOST' => 'smtp.example.test',
  'SMTP_PORT' => '587', 'SMTP_USER' => 'isolated-fixture', 'SMTP_PASSWORD' => 'isolated-no-network',
  'EMAIL_FROM' => 'fixture@conversion.example.test', 'SMTP_ENCRYPTION' => 'tls',
];
$writeEnvironment = static function (array $values) use ($root): void
{
  $text = '';
  foreach ($values as $key => $value)
  {
    $text .= $key . '=' . json_encode($value, JSON_THROW_ON_ERROR | JSON_UNESCAPED_SLASHES) . "\n";
  }
  file_put_contents($root . '/config/.env', $text);
};
$writeEnvironment($environment);
$run = static function (string $mode, array $extra = []) use ($tool, $root, $projectRoot): array
{
  $process = proc_open([PHP_BINARY, $tool, '--root=' . $root, $mode, ...$extra],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $projectRoot);
  if (!is_resource($process))
  {
    throw new RuntimeException('The isolated conversion process could not start.');
  }
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  $errors = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  return ['status' => proc_close($process), 'data' => json_decode($output, true, 32, JSON_THROW_ON_ERROR),
    'raw' => $output, 'errors' => $errors];
};
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
// Only the generated, loopback-guarded fixture is modified by these tests.
$connection->exec("DELETE FROM akun_pengguna WHERE peran = 'SUPERADMIN'");
$insert = $connection->prepare("INSERT INTO akun_pengguna
  (email, nama_lengkap, nomor_telepon, peran, status_akun, hash_kata_sandi, versi_profil)
  VALUES (?, ?, '+628123456789', 'CUSTOMER', 'AKTIF', ?, 4)");
$ids = [];
foreach ($owners as $owner)
{
  $insert->execute([$owner['email'], $owner['name'], password_hash($fixture['password'], PASSWORD_BCRYPT)]);
  $ids[] = (int) $connection->lastInsertId();
}
$prefix = (new AuditLogService($connection))->recordStandalone([
  'actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'FIXTURE_BASELINE',
  'objectType' => 'fixture', 'objectId' => 'owner-conversion', 'result' => 'BERHASIL',
]);
$anchor = ['id' => $prefix['id'], 'hash' => $prefix['hash']];
$anchorPath = $root . '/storage/audit/chain-anchor.json';
$anchorSource = json_encode($anchor, JSON_THROW_ON_ERROR);
file_put_contents($anchorPath, $anchorSource);
$snapshot = static function () use ($connection, $ids): string
{
  return json_encode([
    $connection->query('SELECT * FROM akun_pengguna WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll(),
    $connection->query('SELECT * FROM kode_verifikasi ORDER BY id')->fetchAll(),
    $connection->query('SELECT * FROM sesi_login ORDER BY id')->fetchAll(),
    $connection->query('SELECT * FROM antrean_keluar ORDER BY id')->fetchAll(),
    $connection->query('SELECT * FROM log_audit ORDER BY id')->fetchAll(),
  ], JSON_THROW_ON_ERROR);
};
$before = $snapshot();
$result = $run('--check');
$check($result['status'] === 0 && $result['data']['conversionAvailable'], 'Two configured active customers are eligible in the guarded UAT fixture');
$check($snapshot() === $before && file_get_contents($anchorPath) === $anchorSource,
  'The preview changes no accounts, sessions, challenges, outbox, audit or anchor');
foreach ($owners as $owner)
{
  $check(!str_contains($result['raw'], $owner['email']) && !str_contains($result['raw'], $owner['name']),
    'Preview omits each owner email and name: ' . count($checks));
}
$check(!str_contains($result['raw'], $fixture['settings']['appKey']) && !str_contains($result['raw'], $fixture['password']),
  'Preview output contains no application key or existing password');
foreach (['APP_ENV' => 'production', 'DB_HOST' => 'remote.example.test', 'DB_PORT' => '3306',
  'SMTP_PASSWORD' => '', 'SESSION_SECRET' => ''] as $key => $value)
{
  $writeEnvironment([...$environment, $key => $value]);
  $result = $run('--apply');
  $check($result['status'] !== 0 && $snapshot() === $before, 'Unsafe environment refuses conversion before mutations: ' . $key);
}
$writeEnvironment($environment);
$writeEnvironment([...$environment, 'APP_ENV' => 'staging', 'DB_NAME' => 'berryl_rylva_green',
  'APP_BASE_URL' => 'https://rylvagreen.biz.id']);
$result = $run('--apply');
$check($result['status'] !== 0 && ($result['data']['error'] ?? '') === 'ACTIVE_HOSTING_RELEASE_REQUIRED'
  && $snapshot() === $before, 'A staging root must match the active hosting gateway before any database connection');
$writeEnvironment($environment);
$result = $run('--force');
$check($result['status'] !== 0 && $snapshot() === $before, 'An unsupported force mode cannot bypass the guarded operation');
$check($run('--apply', ['--force'])['status'] !== 0 && $snapshot() === $before,
  'Extra arguments cannot bypass the explicit conversion mode');
$writeOwners([$owners[0]]);
$check($run('--apply')['status'] !== 0 && $snapshot() === $before, 'A single owner cannot be converted');
$writeOwners([$owners[0], $owners[0]]);
$check($run('--apply')['status'] !== 0 && $snapshot() === $before, 'Duplicate owner addresses cannot convert one account twice');
$writeOwners([$owners[0], [...$owners[1], 'email' => 'absent@conversion.example.test']]);
$check($run('--apply')['status'] !== 0 && $snapshot() === $before, 'A missing second owner cannot convert the first account');
$writeOwners($owners);
unlink($anchorPath);
$check($run('--apply')['status'] !== 0 && $snapshot() === $before, 'A missing trusted anchor is never initialized by the conversion');
file_put_contents($anchorPath, json_encode(['id' => $prefix['id'], 'hash' => str_repeat('a', 64)], JSON_THROW_ON_ERROR));
$result = $run('--apply');
$check($result['status'] === 2 && !$result['data']['auditValid'] && $snapshot() === $before,
  'An anchor mismatch blocks all account and invitation changes');
file_put_contents($anchorPath, $anchorSource);
foreach (['ADMIN', 'SUPERADMIN'] as $role)
{
  $connection->exec("UPDATE akun_pengguna SET peran = '" . $role . "' WHERE id = " . $ids[1]);
  $changed = $snapshot();
  $check($run('--apply')['status'] === 2 && $snapshot() === $changed, 'Existing privileged roles cannot be overwritten: ' . $role);
  $connection->exec("UPDATE akun_pengguna SET peran = 'CUSTOMER' WHERE id = " . $ids[1]);
}
$connection->exec("UPDATE akun_pengguna SET status_akun = 'DITANGGUHKAN' WHERE id = " . $ids[1]);
$changed = $snapshot();
$check($run('--apply')['status'] === 2 && $snapshot() === $changed, 'A suspended owner prevents conversion of either account');
$connection->exec("UPDATE akun_pengguna SET status_akun = 'AKTIF', waktu_permintaan_penghapusan = UTC_TIMESTAMP() WHERE id = " . $ids[1]);
$changed = $snapshot();
$check($run('--apply')['status'] === 2 && $snapshot() === $changed, 'An outstanding deletion request prevents initial conversion');
$connection->exec('UPDATE akun_pengguna SET waktu_permintaan_penghapusan = NULL WHERE id = ' . $ids[1]);
$order = $connection->prepare("INSERT INTO pesanan (nomor_pesanan, akun_pengguna_id, snapshot_alamat_pengiriman,
  kode_kurir_pilihan, layanan_kurir_pilihan, subtotal_produk_rupiah, biaya_pengiriman_rupiah, total_tagihan_rupiah)
  VALUES ('RV-CONVERSION-TEST', ?, '{}', 'MOCK', 'MOCK', 1000, 0, 1000)");
$order->execute([$ids[1]]);
$orderId = (int) $connection->lastInsertId();
$changed = $snapshot();
$check($run('--apply')['status'] === 2 && $snapshot() === $changed, 'Existing customer orders block this initial UAT conversion');
$connection->exec('DELETE FROM pesanan WHERE id = ' . $orderId);
$other = authFixtureConnection($fixture);
$lockName = 'rylva-initial-staff-' . substr(hash('sha256', $fixture['database']), 0, 40);
$lock = $other->prepare('SELECT GET_LOCK(?, 0)');
$lock->execute([$lockName]);
try
{
  $before = $snapshot();
  $check($run('--apply')['status'] !== 0 && $snapshot() === $before,
    'A competing initial bootstrap lock prevents concurrent conversion');
}
finally
{
  $release = $other->prepare('SELECT RELEASE_LOCK(?)');
  $release->execute([$lockName]);
}
$connection->exec("CREATE TRIGGER trg_conversion_second_owner_failure BEFORE UPDATE ON akun_pengguna
  FOR EACH ROW BEGIN IF NEW.id = " . $ids[1] . " AND NEW.peran = 'SUPERADMIN' THEN
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Isolated second-owner failure'; END IF; END");
$before = $snapshot();
$check($run('--apply')['status'] !== 0 && $snapshot() === $before,
  'Failure on the second owner rolls back the first owner, queued activation and audit atomically');
$connection->exec('DROP TRIGGER trg_conversion_second_owner_failure');
$connection->exec("CREATE TRIGGER trg_conversion_audit_failure BEFORE INSERT ON log_audit
  FOR EACH ROW SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'Isolated audit failure'");
$before = $snapshot();
$check($run('--apply')['status'] !== 0 && $snapshot() === $before, 'Audit failure rolls back account conversion and invitations');
$connection->exec('DROP TRIGGER trg_conversion_audit_failure');
$crypto = new SecretBoxCrypto($fixture['settings']['appKey']);
$retired = $connection->prepare('UPDATE akun_pengguna SET status_mfa_aktif = 1,
  rahasia_mfa_terenkripsi = ?, hash_kode_cadangan_mfa = ?, counter_mfa_terakhir = 123,
  jumlah_gagal_login_berturut = 3, waktu_gagal_login_pertama = UTC_TIMESTAMP(),
  waktu_terkunci_hingga = DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR) WHERE id = ?');
$retired->execute([$crypto->encrypt('retired-fixture-secret'), json_encode([hash('sha256', 'retired-backup')]), $ids[0]]);
$address = $connection->prepare("INSERT INTO alamat_pengguna (akun_pengguna_id, nama_penerima,
  nomor_telepon_penerima, alamat_lengkap, kelurahan, kecamatan, kota_kabupaten, provinsi, kode_pos)
  VALUES (?, 'Fixture Recipient', '+628123456789', 'Retained test address', 'Wilayah', 'Kecamatan', 'Kota', 'Provinsi', '12345')");
$address->execute([$ids[0]]);
$addressBefore = $connection->query('SELECT * FROM alamat_pengguna ORDER BY id')->fetchAll();
$session = $connection->prepare("INSERT INTO sesi_login (hash_id_sesi, akun_pengguna_id, token_csrf_sesi,
  alamat_ip_awal, prefiks_ip_terakhir, hash_agen_pengguna, waktu_kedaluwarsa, muatan_sesi)
  VALUES (?, ?, ?, '127.0.0.1', '127.0.0.0', ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 1 HOUR), 'old-customer-session')");
$challenge = $connection->prepare("INSERT INTO kode_verifikasi
  (akun_pengguna_id, tujuan_verifikasi, email_tujuan, hash_kode_atau_token, waktu_kedaluwarsa, alamat_ip_peminta)
  VALUES (?, 'PEMULIHAN_KATA_SANDI', ?, ?, DATE_ADD(UTC_TIMESTAMP(), INTERVAL 10 MINUTE), '127.0.0.1')");
foreach ($ids as $index => $id)
{
  $session->execute([hash('sha256', 'session-' . $id), $id, str_repeat('c', 64), str_repeat('d', 64)]);
  $challenge->execute([$id, $owners[$index]['email'], str_repeat('e', 64)]);
}
$identityBefore = $connection->query('SELECT id, email, nama_lengkap, nomor_telepon, dibuat_pada
  FROM akun_pengguna WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll();
$result = $run('--apply');
$check($result['status'] === 0 && ($result['data']['applied'] ?? false) && $result['data']['convertedAccounts'] === 2,
  'An explicit apply converts exactly the two configured existing accounts');
$check($connection->query('SELECT id, email, nama_lengkap, nomor_telepon, dibuat_pada
  FROM akun_pengguna WHERE id IN (' . implode(',', $ids) . ') ORDER BY id')->fetchAll() === $identityBefore,
  'Existing IDs, names, email addresses, phone numbers and creation dates are preserved');
$check($connection->query('SELECT * FROM alamat_pengguna ORDER BY id')->fetchAll() === $addressBefore,
  'Related customer address data remains intact');
$accounts = $connection->query("SELECT * FROM akun_pengguna WHERE peran = 'SUPERADMIN' ORDER BY id")->fetchAll();
$check(count($accounts) === 2 && array_reduce($accounts, static fn (bool $valid, array $account): bool => $valid
  && $account['status_akun'] === 'BELUM_TERVERIFIKASI' && $account['hash_kata_sandi'] === null
  && (int) $account['status_mfa_aktif'] === 0 && $account['rahasia_mfa_terenkripsi'] === null
  && $account['hash_kode_cadangan_mfa'] === null && (int) $account['versi_profil'] === 5, true),
  'Both accounts remain inactive for staff access until new credentials and MFA are enrolled');
$check(array_reduce($accounts, static fn (bool $valid, array $account): bool => $valid
  && $account['counter_mfa_terakhir'] === null && (int) $account['jumlah_gagal_login_berturut'] === 0
  && $account['waktu_gagal_login_pertama'] === null && $account['waktu_terkunci_hingga'] === null, true),
  'Retired MFA counters and customer login locks are cleared for fresh activation');
$check((int) $connection->query("SELECT COUNT(*) FROM sesi_login WHERE akun_pengguna_id IN (" . implode(',', $ids)
  . ') AND waktu_dicabut IS NOT NULL AND muatan_sesi IS NULL')->fetchColumn() === 2,
  'All old customer session payloads are cleared and sessions revoked');
$check((int) $connection->query("SELECT COUNT(*) FROM kode_verifikasi WHERE tujuan_verifikasi = 'PEMULIHAN_KATA_SANDI'
  AND waktu_dibatalkan IS NOT NULL")->fetchColumn() === 2, 'Old customer recovery challenges are invalidated');
$check((int) $connection->query("SELECT COUNT(*) FROM kode_verifikasi WHERE tujuan_verifikasi = 'AKTIVASI_AKUN_ADMIN'
  AND waktu_dibatalkan IS NULL")->fetchColumn() === 2, 'Exactly two fresh staff activation challenges are created');
$messages = $connection->query('SELECT * FROM antrean_keluar ORDER BY id')->fetchAll();
$check(count($messages) === 2 && count(array_filter($messages, static fn (array $message): bool =>
  $message['status_pengiriman_pesan'] === 'MENUNGGU_KIRIM')) === 2 && !$result['data']['mailSent'],
  'Exactly two encrypted invitations are queued without contacting SMTP');
$audit = (new AuditChainVerifier($connection))->verify($anchor);
$check($audit['valid'] && $audit['checked'] === 3 && file_get_contents($anchorPath) === $anchorSource,
  'Two atomic audit entries extend the existing chain without replacing its trusted anchor');
$before = $snapshot();
$check($run('--apply')['status'] === 2 && $snapshot() === $before, 'A second apply cannot convert again or enqueue duplicate invitations');
$outbox = new AuthMailOutbox($connection, $crypto);
$authentication = new CustomerAuthService($connection, new PasswordHasher(),
  new PasswordPolicy(static fn (): bool => false),
  new EmailChallengeService($connection, $outbox, $fixture['settings']['sessionSecret'], 'https://auth.example.test'),
  $outbox, 'TEST-v1', 'https://auth.example.test');
foreach ($owners as $owner)
{
  foreach (['PELANGGAN', 'STAF'] as $channel)
  {
    $denied = false;
    try
    {
      $authentication->login($owner['email'], $fixture['password'], $channel);
    }
    catch (RylvaGreen\Http\HttpException)
    {
      $denied = true;
    }
    $check($denied, 'Old credentials cannot log into either channel before activation: ' . $channel);
  }
}
$enrollment = new StaffEnrollmentService($connection, $crypto, new PasswordPolicy(static fn (): bool => false),
  new AuthMailOutbox($connection, $crypto), $fixture['settings']['sessionSecret'], 'https://auth.example.test');
foreach ($messages as $message)
{
  $payload = json_decode($message['muatan_data_json'], true, 16, JSON_THROW_ON_ERROR);
  $private = json_decode($crypto->decrypt($payload['encrypted']), true, 16, JSON_THROW_ON_ERROR);
  preg_match('/#activation=([a-f0-9]{64})/', $private['body'], $matches);
  $check(isset($matches[1]) && !str_contains($message['muatan_data_json'], $matches[1]), 'Activation token remains encrypted in the outbox');
  $prepared = $enrollment->prepare($matches[1], $fixture['password']);
  $activated = $enrollment->complete($prepared['pending'], (new TotpMfaService())->code($prepared['public']['secret'], time()));
  $check($activated['role'] === 'SUPERADMIN' && in_array($activated['accountId'], $ids, true)
    && count($activated['backupCodes']) === 10, 'The existing activation and TOTP flow completes for each retained account ID');
  $staff = $authentication->login($message['alamat_tujuan'], $fixture['password'], 'STAF');
  $check((int) $staff['id'] === $activated['accountId'] && $staff['peran'] === 'SUPERADMIN',
    'Activated staff credentials resolve to the original account identity');
}
$check((int) $connection->query("SELECT COUNT(*) FROM akun_pengguna WHERE peran = 'SUPERADMIN'
  AND status_akun = 'AKTIF' AND status_mfa_aktif = 1")->fetchColumn() === 2,
  'Both converted owners become active only after their own MFA enrollment');
$engine = str_starts_with($fixture['database'], 'rylva_green_schema_mariadb_') ? 'mariadb' : 'mysql';
$report = ['passed' => true, 'engine' => $engine,
  'count' => count($checks), 'checks' => $checks, 'toolSha256' => hash_file('sha256', $tool),
  'realEmailSent' => false, 'hostingOperations' => 0];
file_put_contents($projectRoot . '/storage/reports/foundation/initial-owner-conversion-' . $report['engine'] . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'engine' => $report['engine'], 'count' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
