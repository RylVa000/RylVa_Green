<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$service = new AuditLogService($connection);
$verifier = new AuditChainVerifier($connection);
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$throws = static function (callable $operation, string $class, string $message) use ($check): void
{
  try
  {
    $operation();
  }
  catch (Throwable $error)
  {
    $check($error instanceof $class, $message);
    return;
  }
  throw new RuntimeException($message);
};
$actorId = (int) $connection->query("SELECT id FROM akun_pengguna WHERE peran = 'SUPERADMIN' ORDER BY id LIMIT 1")->fetchColumn();
$entry = static fn (string $action, array $extra = []): array => [...[
  'actorId' => $actorId, 'role' => 'SUPERADMIN', 'action' => $action, 'objectType' => 'akun_pengguna',
  'objectId' => (string) $actorId, 'before' => ['status' => 'AKTIF'], 'after' => ['status' => 'DINONAKTIFKAN'],
  'reason' => 'Pengujian rantai audit', 'ip' => '203.0.113.7', 'requestId' => 'audit-test',
], ...$extra];
$baseline = $verifier->verify();
$check($baseline['valid'] === true, 'The fixture chain verifies before any new entry is written');
$baselineCount = $baseline['checked'];
$previousHash = $baseline['lastHash'] ?? AuditLogService::GENESIS_HASH;
$first = $service->recordStandalone($entry('PENGUJIAN_SATU'));
$second = $service->recordStandalone($entry('PENGUJIAN_DUA', ['result' => 'DITOLAK']));
$link = $connection->prepare('SELECT hash_sebelumnya, hash_entri FROM log_audit WHERE id = ?');
$link->execute([$first['id']]);
$firstRow = $link->fetch(PDO::FETCH_ASSOC);
$link->execute([$second['id']]);
$secondRow = $link->fetch(PDO::FETCH_ASSOC);
$check($firstRow['hash_sebelumnya'] === $previousHash && $firstRow['hash_entri'] === $first['hash']
  && $secondRow['hash_sebelumnya'] === $first['hash'] && $secondRow['hash_entri'] === $second['hash'],
  'A new entry links to the previous chain tail and each later entry links to its predecessor');
$sourceEntry = $service->recordStandalone([...$entry('PENGUJIAN_SISTEM'), 'actorType' => 'SISTEM', 'actorId' => null,
  'role' => 'SYSTEM', 'before' => null, 'after' => null, 'reason' => null]);
$check($verifier->verify() === ['valid' => true, 'checked' => $baselineCount + 3, 'lastId' => $sourceEntry['id'],
  'lastHash' => $sourceEntry['hash'], 'brokenAtId' => null, 'reason' => null],
  'The independent PHP verifier reproduces the database trigger hash for user, rejected and system entries');
$name = 'Nama Audit Atomik';
$original = (string) $connection->query("SELECT nama_lengkap FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn();
$throws(static fn () => $service->run(static function (PDO $transaction, callable $record) use ($entry, $name): void
{
  $update = $transaction->prepare("UPDATE akun_pengguna SET nama_lengkap = ? WHERE email = 'customer@auth.example.test'");
  $update->execute([$name]);
  $record($entry('PENGUJIAN_ATOMIK'));
  throw new HttpException(409, 'TEST_CONFLICT', 'Konflik uji.');
}), HttpException::class, 'A failing operation propagates its original error');
$check((string) $connection->query("SELECT nama_lengkap FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn() === $original
  && (int) $connection->query("SELECT COUNT(*) FROM log_audit WHERE kode_tindakan = 'PENGUJIAN_ATOMIK'")->fetchColumn() === 0,
  'A rolled-back operation leaves neither the business change nor its audit entry');
$committed = $service->run(static function (PDO $transaction, callable $record) use ($entry, $name): array
{
  $update = $transaction->prepare("UPDATE akun_pengguna SET nama_lengkap = ? WHERE email = 'customer@auth.example.test'");
  $update->execute([$name]);
  return $record($entry('PENGUJIAN_ATOMIK'));
});
$check((string) $connection->query("SELECT nama_lengkap FROM akun_pengguna WHERE email = 'customer@auth.example.test'")->fetchColumn() === $name
  && $verifier->verify()['checked'] === $baselineCount + 4 && $committed['id'] > $sourceEntry['id'],
  'A committed operation stores the business change and its audit entry together');
$service->recordBestEffort($entry('PENGUJIAN_DITOLAK', ['result' => 'DITOLAK', 'before' => null, 'after' => null]));
$check((int) $connection->query("SELECT COUNT(*) FROM log_audit WHERE kode_tindakan = 'PENGUJIAN_DITOLAK' AND hasil_tindakan = 'DITOLAK'")->fetchColumn() === 1,
  'A denial can be recorded after the business transaction rolled back');
$other = new AuditLogService(authFixtureConnection($fixture), 1);
$service->run(static function (PDO $transaction, callable $record) use ($other, $entry, $check, $throws): void
{
  $throws(static fn () => $other->recordStandalone($entry('PENGUJIAN_SERENTAK')), HttpException::class,
    'A second connection cannot write to the chain while a transaction holds the chain lock');
  $record($entry('PENGUJIAN_PEMEGANG_KUNCI'));
});
$check($other->recordStandalone($entry('PENGUJIAN_SETELAH_KUNCI'))['id'] > 0,
  'The chain lock is released after commit and the other connection can then write');
$throws(static fn () => $service->run(static fn (PDO $transaction, callable $record): mixed
  => $service->run(static fn (): null => null)), LogicException::class,
  'Nested audited transactions are refused');
$check(!$connection->inTransaction(), 'The refused nested call leaves no open transaction behind');
foreach ([
  'a secret key in a snapshot' => ['after' => ['profile' => ['rahasia_mfa' => 'x']]],
  'a password key in a snapshot' => ['before' => ['password' => 'x']],
  'an unknown entry field' => ['unexpected' => 'x'],
  'a lowercase action code' => ['action' => 'ubah_harga'],
  'a user actor without an account id' => ['actorId' => null],
  'a system role used by a user actor' => ['role' => 'SYSTEM'],
  'an unknown result' => ['result' => 'MUNGKIN'],
  'an oversize snapshot' => ['after' => ['catatan' => str_repeat('a', 20000)]],
  'a control character in the reason' => ['reason' => "baris\x00baru"],
] as $label => $extra)
{
  $throws(static fn () => $service->recordStandalone($entry('PENGUJIAN_TOLAK', $extra)), LogicException::class,
    'The writer refuses ' . $label);
}
$check($verifier->verify()['valid'] === true && (int) $connection->query("SELECT COUNT(*) FROM log_audit WHERE kode_tindakan = 'PENGUJIAN_TOLAK'")->fetchColumn() === 0,
  'Refused entries leave no row and keep the chain valid');
$invalidRequest = $service->recordStandalone($entry('PENGUJIAN_ID_PERMINTAAN', ['requestId' => "bad id\n", 'ip' => 'not-an-ip']));
$stored = $connection->prepare('SELECT id_permintaan, alamat_ip_pelaku FROM log_audit WHERE id = ?');
$stored->execute([$invalidRequest['id']]);
$check($stored->fetch(PDO::FETCH_NUM) === [null, '0.0.0.0'],
  'An unsafe request id is discarded and an invalid client address is stored as 0.0.0.0');
foreach (['UPDATE log_audit SET alasan_tindakan = \'x\' WHERE id = ' . $first['id'], 'DELETE FROM log_audit WHERE id = ' . $first['id']] as $statement)
{
  try
  {
    $connection->exec($statement);
    throw new RuntimeException('The database allowed a log_audit mutation.');
  }
  catch (PDOException $error)
  {
    $check(str_contains($error->getMessage(), 'PELANGGARAN_KEAMANAN_BR12'),
      'Database triggers refuse ' . strtok($statement, ' ') . ' on log_audit');
  }
}
$anchorEntry = $service->recordStandalone($entry('PENGUJIAN_JANGKAR'));
$anchor = ['id' => $anchorEntry['id'], 'hash' => $anchorEntry['hash']];
$tail = $service->recordStandalone($entry('PENGUJIAN_EKOR'));
$resumed = $verifier->verify($anchor);
$check($resumed['valid'] && $resumed['checked'] === (int) $connection->query('SELECT COUNT(*) FROM log_audit')->fetchColumn()
  && $resumed['lastId'] === $tail['id'],
  'Verification checks the stored anchor and still scans every historical entry');
// The remaining checks alter a guarded, generated fixture to prove each tamper mode is detected.
$connection->exec('DROP TRIGGER `trg_log_audit_cegah_hapus`');
$connection->exec('DROP TRIGGER `trg_log_audit_cegah_ubah`');
$connection->exec('DELETE FROM log_audit WHERE id = ' . $tail['id']);
$truncated = $verifier->verify(['id' => $tail['id'], 'hash' => $tail['hash']]);
$check($truncated['valid'] === false && $truncated['reason'] === 'ANCHOR_MISSING' && $truncated['brokenAtId'] === $tail['id'],
  'Truncating the tail is detected by the stored anchor');
$wrongAnchor = $verifier->verify(['id' => $anchor['id'], 'hash' => str_repeat('a', 64)]);
$check($wrongAnchor['valid'] === false && $wrongAnchor['reason'] === 'ANCHOR_HASH_MISMATCH',
  'A rewritten anchored entry is detected');
$connection->exec('DELETE FROM log_audit WHERE id = ' . $second['id']);
$broken = $verifier->verify();
$check($broken['valid'] === false && $broken['reason'] === 'CHAIN_LINK_BROKEN' && $broken['brokenAtId'] === $sourceEntry['id']
  && $broken['checked'] === $baselineCount + 1,
  'Deleting a middle entry breaks the link at the following entry');
$connection->exec("UPDATE log_audit SET kode_tindakan = 'DIUBAH_DIAM_DIAM' WHERE id = " . $first['id']);
$tampered = $verifier->verify();
$check($tampered['valid'] === false && $tampered['reason'] === 'ENTRY_HASH_MISMATCH' && $tampered['brokenAtId'] === $first['id']
  && $tampered['checked'] === $baselineCount,
  'Editing a hashed column is detected at the edited entry');
$anchoredTampering = $verifier->verify(['id' => $invalidRequest['id'], 'hash' => $invalidRequest['hash']]);
$check(!$anchoredTampering['valid'] && $anchoredTampering['reason'] === 'ENTRY_HASH_MISMATCH',
  'A valid later anchor does not hide changes to earlier entries');
$report = ['passed' => true, 'count' => count($checks), 'engine' => str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql',
  'checks' => $checks, 'realEmailSent' => false, 'productionDatabaseTouched' => false];
file_put_contents($fixture['root'] . '/storage/reports/foundation/audit-chain-' . $report['engine'] . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'engine' => $report['engine']], JSON_THROW_ON_ERROR) . PHP_EOL;
