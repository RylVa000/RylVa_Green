<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogReader;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Http\HttpException;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$reader = new AuditLogReader($connection);
$writer = new AuditLogService($connection);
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
    $check($error->errorCode === $code, 'Audit reader refuses ' . $code);
    return;
  }
  throw new RuntimeException('Expected audit refusal: ' . $code);
};
$accounts = $connection->query("SELECT id, peran FROM akun_pengguna WHERE peran IN ('ADMIN', 'SUPERADMIN')")->fetchAll(PDO::FETCH_ASSOC);
$admin = array_values(array_filter($accounts, static fn (array $row): bool => $row['peran'] === 'ADMIN'))[0];
$superadmin = array_values(array_filter($accounts, static fn (array $row): bool => $row['peran'] === 'SUPERADMIN'))[0];
$entry = static fn (array $actor, int $index): array => [
  'actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => 'AUDIT_FIXTURE_CREATED',
  'objectType' => 'akun_pengguna', 'objectId' => $index, 'result' => $index % 2 ? 'BERHASIL' : 'DITOLAK',
  'before' => ['status' => 'BELUM_TERVERIFIKASI'], 'after' => ['status' => 'AKTIF'],
  'reason' => '<script>synthetic audit text</script>',
];
$ids = [];
for ($index = 1; $index <= 25; $index++)
{
  $ids[] = $writer->recordStandalone($entry($index % 2 ? $admin : $superadmin, $index))['id'];
}
$rejects(static fn () => $reader->list(['id' => 1, 'peran' => 'CUSTOMER'], []), 'ACCESS_DENIED');
$list = $reader->list($superadmin, []);
$check($list['scope'] === 'all' && count($list['entries']) === 20 && $list['total'] === 25 && $list['pageCount'] === 2,
  'SuperAdmin sees all actors with bounded server pagination');
$second = $reader->list($superadmin, ['page' => '2', 'snapshotId' => (string) $list['snapshotId']]);
$check(count($second['entries']) === 5 && $second['total'] === 25
  && array_intersect(array_column($list['entries'], 'id'), array_column($second['entries'], 'id')) === [],
  'A stable snapshot prevents the audit accesses themselves from shifting pagination');
$own = $reader->list($admin, []);
$check($own['scope'] === 'self' && array_filter($own['entries'], static fn (array $row): bool => (int) $row['actorId'] !== (int) $admin['id']) === [],
  'Admin sees only its own events regardless of the requested role');
$rejects(static fn () => $reader->detail($admin, ['id' => (string) $ids[1], 'role' => 'SUPERADMIN']), 'AUDIT_ENTRY_NOT_FOUND');
$detail = $reader->detail($admin, ['id' => (string) $ids[0]]);
$check($detail['before']['status'] === 'BELUM_TERVERIFIKASI' && $detail['after']['status'] === 'AKTIF'
  && $detail['reason'] === '<script>synthetic audit text</script>', 'An owned detail returns its actual before, after and reason as data');
$failed = $reader->list($superadmin, ['result' => 'DITOLAK']);
$check($failed['total'] > 0 && array_filter($failed['entries'], static fn (array $row): bool => $row['result'] !== 'DITOLAK') === [],
  'Denied actions remain distinct from failures and success');
$empty = $reader->list($superadmin, ['search' => '%']);
$check($empty['total'] === 0, 'A percent in search is literal rather than an unbounded SQL wildcard');
$injected = $reader->list($superadmin, ['search' => "' OR 1=1 --"]);
$check($injected['total'] === 0, 'Search text is bound rather than interpolated into SQL');
$today = (new DateTimeImmutable('now', new DateTimeZone('Asia/Jakarta')))->format('Y-m-d');
$dated = $reader->list($superadmin, ['from' => $today, 'to' => $today]);
$check($dated['total'] > 0, 'Date filters use WIB day boundaries converted to database UTC');
foreach ([['from' => '2026-02-30'], ['from' => '2026-11-30', 'to' => '2026-11-01'],
  ['page' => '0'], ['page' => '10001'], ['result' => 'anything'], ['id' => ['1']], ['search' => ['x']]] as $query)
{
  if (isset($query['id']))
  {
    $rejects(static fn () => $reader->detail($superadmin, $query), 'VALIDATION_FAILED');
  }
  else
  {
    $rejects(static fn () => $reader->list($superadmin, $query), 'VALIDATION_FAILED');
  }
}
$accessCount = (int) $connection->query("SELECT COUNT(*) FROM log_audit WHERE kode_tindakan IN
  ('AUDIT_LIST_VIEWED', 'AUDIT_ENTRY_VIEWED', 'AUDIT_ENTRY_ACCESS_DENIED')")->fetchColumn();
$check($accessCount === 9, 'List, detail and refused cross-account reads each leave one audit entry');
$raw = $connection->prepare("INSERT INTO log_audit (waktu_kejadian, jenis_pelaku, peran_pelaku,
  kode_tindakan, jenis_objek, id_objek, nilai_sebelum_json, hasil_tindakan, hash_sebelumnya, hash_entri)
  VALUES (UTC_TIMESTAMP(), 'SISTEM', 'SYSTEM', 'LEGACY_FIXTURE_CREATED', 'akun_pengguna', 'legacy', ?, 'BERHASIL', ?, ?)");
$legacyId = $writer->run(static function (PDO $transaction, callable $record) use ($raw): int
{
  $raw->execute([json_encode(['nested' => ['token' => 'synthetic-private-value', 'status' => 'AKTIF']], JSON_THROW_ON_ERROR),
    AuditLogService::GENESIS_HASH, AuditLogService::GENESIS_HASH]);
  return (int) $transaction->lastInsertId();
});
$legacy = $reader->detail($superadmin, ['id' => (string) $legacyId]);
$check($legacy['before']['nested']['token'] === '[disembunyikan]' && $legacy['before']['nested']['status'] === 'AKTIF',
  'Sensitive keys in historical snapshots are redacted recursively without altering the stored audit');
$connection->exec("CREATE TRIGGER fixture_audit_read_block BEFORE INSERT ON log_audit FOR EACH ROW
  SIGNAL SQLSTATE '45000' SET MESSAGE_TEXT = 'FIXTURE_AUDIT_BLOCKED'");
try
{
  $reader->list($superadmin, []);
  throw new RuntimeException('Audit rows were returned without recording the read.');
}
catch (PDOException)
{
  $check(true, 'A failed audit access write prevents the reader from returning data');
}
finally
{
  $connection->exec('DROP TRIGGER fixture_audit_read_block');
}
$check((new AuditChainVerifier($connection))->verify()['valid'], 'Audit reading preserves the append-only hash chain');
$engine = str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql';
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'realEmailSent' => false, 'productionDatabaseTouched' => false];
file_put_contents($fixture['root'] . '/storage/reports/foundation/audit-reader-' . $engine . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'engine' => $engine, 'count' => count($checks)], JSON_THROW_ON_ERROR) . PHP_EOL;
