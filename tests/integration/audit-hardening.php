<?php
declare(strict_types=1);

use RylvaGreen\Domain\Audit\Services\AuditChainVerifier;
use RylvaGreen\Domain\Audit\Services\AuditLogReader;
use RylvaGreen\Domain\Audit\Services\AuditLogService;
use RylvaGreen\Infrastructure\Database\AuditPrivilegePlan;
use RylvaGreen\Infrastructure\Database\AuditPrivilegeInspector;
use RylvaGreen\Infrastructure\Database\SqlScript;

require dirname(__DIR__) . '/fixtures/auth-runtime.php';
$fixture = authFixture();
$connection = authFixtureConnection($fixture);
$root = $fixture['root'];
$engine = str_contains($fixture['database'], '_mariadb_') ? 'mariadb' : 'mysql';
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks, $root, $engine): void
{
  if (!$condition)
  {
    file_put_contents($root . '/storage/reports/foundation/audit-hardening-' . $engine . '.json',
      json_encode(['passed' => false, 'failedCheck' => $message, 'checks' => $checks], JSON_THROW_ON_ERROR));
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$denied = static function (PDO $client, string $sql) use ($check): void
{
  try
  {
    $client->exec($sql);
  }
  catch (PDOException $error)
  {
    $check(in_array((int) ($error->errorInfo[1] ?? 0), [1044, 1142, 1143, 1227, 1370], true),
      'Restricted database account rejects ' . strtok($sql, ' '));
    return;
  }
  throw new RuntimeException('A restricted database account executed a forbidden statement.');
};
$actor = $connection->query("SELECT id, peran FROM akun_pengguna WHERE peran = 'SUPERADMIN' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
$check((new AuditChainVerifier($connection))->verify(['id' => 0, 'hash' => AuditLogService::GENESIS_HASH])['valid'],
  'An explicitly anchored empty chain verifies before the first entry');
$legacy = $connection->prepare("INSERT INTO log_audit (jenis_pelaku, pelaku_akun_id, peran_pelaku,
  kode_tindakan, jenis_objek, id_objek, alasan_tindakan, id_permintaan, hash_sebelumnya, hash_entri)
  VALUES ('PENGGUNA', ?, 'SUPERADMIN', 'LEGACY_AUDIT_FIXTURE', 'akun_pengguna', ?, ?, ?, ?, ?)");
$legacy->execute([$actor['id'], $actor['id'], 'Alasan historis', 'legacy-request',
  AuditLogService::GENESIS_HASH, AuditLogService::GENESIS_HASH]);
$oldRows = $connection->query('SELECT * FROM log_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
$oldResult = (new AuditChainVerifier($connection))->verify();
$anchor = ['id' => $oldResult['lastId'], 'hash' => $oldResult['lastHash']];
$check($oldResult['valid'] && $oldResult['checked'] === 1, 'A pre-migration v1 chain verifies independently');
$migration = file_get_contents($root . '/database/migrations/0005_audit_hash_v2.sql');
foreach (SqlScript::statements($migration) as $statement)
{
  $connection->exec($statement);
}
$afterMigration = $connection->query('SELECT * FROM log_audit ORDER BY id')->fetchAll(PDO::FETCH_ASSOC);
foreach ($afterMigration as &$row)
{
  $check((int) $row['versi_hash'] === 1, 'Historical rows retain hash version 1');
  unset($row['versi_hash']);
}
unset($row);
$check($oldRows === $afterMigration, 'Migration preserves every historical field, ID and hash byte-for-byte');
$check((new AuditChainVerifier($connection))->verify($anchor)['valid'], 'The external pre-migration anchor remains valid');

$entry = static fn (string $action, array $extra = []): array => [...[
  'actorId' => (int) $actor['id'], 'role' => $actor['peran'], 'action' => $action,
  'objectType' => 'akun_pengguna', 'objectId' => (string) $actor['id'],
  'before' => ['nama' => 'Hijau | bunga 🌿', 'catatan' => 'NULL'],
  'after' => ['nama' => 'Édisi baru', 'pilihan' => ['a|b', '', null]],
  'reason' => 'Alasan | berbeda 🌿', 'requestId' => 'request-v2', 'ip' => '2001:db8::1',
], ...$extra];
$writer = new AuditLogService($connection);
$first = $writer->recordStandalone($entry('V2_FIRST_ENTRY'));
$row = $connection->query('SELECT versi_hash, hash_sebelumnya FROM log_audit WHERE id = ' . $first['id'])->fetch(PDO::FETCH_ASSOC);
$check((int) $row['versi_hash'] === 2 && $row['hash_sebelumnya'] === $anchor['hash'],
  'A v2 entry links to the original v1 tail without rehashing history');
foreach ([['before' => null, 'after' => [], 'reason' => null, 'requestId' => null],
  ['before' => ['note' => str_repeat('x|', 7000)], 'reason' => 'NULL', 'requestId' => 'NULL']] as $extra)
{
  $writer->recordStandalone($entry('V2_ENCODING_ENTRY', $extra));
}
$check((new AuditChainVerifier($connection))->verify($anchor)['valid'],
  'SQL and PHP v2 hashes agree for Unicode, separators, NULL, empty JSON and large snapshots');
try
{
  $legacy->execute([$actor['id'], $actor['id'], null, null, AuditLogService::GENESIS_HASH, AuditLogService::GENESIS_HASH]);
  throw new RuntimeException('A direct writer bypassed the chain lock.');
}
catch (PDOException $error)
{
  $check(str_contains($error->getMessage(), 'AUDIT_CHAIN_LOCK_REQUIRED'), 'The trigger refuses insertion without the connection-owned chain lock');
}
$forcedId = $writer->run(static function (PDO $transaction, callable $record) use ($legacy, $actor): int
{
  $legacy->execute([$actor['id'], $actor['id'], null, null, AuditLogService::GENESIS_HASH, AuditLogService::GENESIS_HASH]);
  return (int) $transaction->lastInsertId();
});
$check((int) $connection->query('SELECT versi_hash FROM log_audit WHERE id = ' . $forcedId)->fetchColumn() === 2,
  'An insert using the historical shape is still forced to hash version 2');

$admin = $connection;
$ci = getenv('GITHUB_ACTIONS') === 'true';
$adminCommand = $ci
  ? [getenv('MYSQL_CLIENT_BIN') ?: 'mysql', '--protocol=TCP', '--host=127.0.0.1', '--port=13367', '--user=root']
  : ($engine === 'mysql'
    ? ['C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe', '--defaults-file=' . $root . '/storage/cache/foundation-mysql/admin.ini']
    : [$root . '/storage/cache/mariadb-11.8.6/mariadb-11.8.6-winx64/bin/mariadb.exe', '--protocol=TCP', '--host=127.0.0.1', '--port=13368', '--user=root']);
$rootSql = static function (string $sql) use ($adminCommand, $root, $fixture): string
{
  $process = proc_open([...$adminCommand, '--batch', '--raw', '--skip-column-names', $fixture['database']],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
  if (!is_resource($process))
  {
    throw new RuntimeException('The isolated administrative client could not start.');
  }
  fwrite($pipes[0], $sql);
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  if (proc_close($process) !== 0)
  {
    throw new RuntimeException('The isolated administrative SQL failed.');
  }
  return $output;
};
$dataPath = strtolower(rtrim(str_replace('\\', '/', trim($rootSql('SELECT @@datadir;'))), '/'));
$expectedPath = strtolower($root . ($engine === 'mysql' ? '/storage/cache/foundation-mysql/data' : '/storage/cache/mariadb-11.8.6/data-test'));
$check(getenv('GITHUB_ACTIONS') === 'true' || $dataPath === strtolower(str_replace('\\', '/', $expectedPath)),
  'Administrative grants target only the verified workspace test server');
// A published CI container port can see a bridge address rather than loopback.
$accountHost = $ci ? strtolower(trim($rootSql("SELECT SUBSTRING_INDEX(USER(), '@', -1);"))) : '127.0.0.1';
if (preg_match('/^[A-Za-z0-9.:-]{1,255}$/D', $accountHost) !== 1)
{
  throw new RuntimeException('The isolated test client has an unexpected database peer identity.');
}
$suffix = bin2hex(random_bytes(4));
$accounts = [];
$identities = [];
foreach (['runtime', 'writer', 'owner', 'verifier'] as $role)
{
  $accounts[$role] = ['user' => 'audit_' . $role . '_' . $suffix, 'host' => $accountHost];
  $identities[$role] = "'" . $accounts[$role]['user'] . "'@'" . $accountHost . "'";
}
$password = bin2hex(random_bytes(24));
$createdUsers = [];
try
{
  foreach (['runtime', 'verifier'] as $role)
  {
    $identity = $identities[$role];
    $rootSql('CREATE USER ' . $identity . " IDENTIFIED BY '" . $password . "';");
    $createdUsers[] = $identity;
  }
  $plan = AuditPrivilegePlan::build($fixture['database'], $accounts,
    file_get_contents($root . '/database/schema/rylva-staging-structure.sql'), $migration);
  foreach (['owner', 'writer'] as $role)
  {
    $createdUsers[] = $identities[$role];
  }
  $rootSql("DELIMITER $$\n" . implode("$$\n", $plan) . "$$\nDELIMITER ;\n");
  $ownerIdentity = $accounts['owner']['user'] . '@' . $accountHost;
  $writerIdentity = $accounts['writer']['user'] . '@' . $accountHost;
  $triggerDefiners = $admin->query("SELECT DEFINER FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE() AND EVENT_OBJECT_TABLE = 'log_audit'")->fetchAll(PDO::FETCH_COLUMN);
  $check(count($triggerDefiners) === 3 && array_unique($triggerDefiners) === [$ownerIdentity],
    'All three audit triggers use the locked owner rather than the migration account');
  $procedure = $admin->query("SELECT DEFINER, SECURITY_TYPE FROM information_schema.ROUTINES
    WHERE ROUTINE_SCHEMA = DATABASE() AND ROUTINE_NAME = 'audit_append'")->fetch(PDO::FETCH_ASSOC);
  $check($procedure['DEFINER'] === $writerIdentity && $procedure['SECURITY_TYPE'] === 'DEFINER',
    'The append procedure executes only as the INSERT-only writer definer');
  $view = $admin->query("SELECT DEFINER, SECURITY_TYPE, IS_UPDATABLE FROM information_schema.VIEWS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'vw_log_audit'")->fetch(PDO::FETCH_ASSOC);
  $check($view['DEFINER'] === $ownerIdentity && $view['SECURITY_TYPE'] === 'DEFINER' && $view['IS_UPDATABLE'] === 'NO',
    'The audit view uses the locked owner and is non-updatable');
  $connect = static fn (string $role): PDO => new PDO('mysql:host=127.0.0.1;port=' . (int) $fixture['connection']['port']
    . ';dbname=' . $fixture['database'] . ';charset=utf8mb4', $accounts[$role]['user'], $password,
    [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
  $runtime = $connect('runtime');
  $runtime->exec("SET time_zone = '+00:00'");
  $readOnly = $connect('verifier');
  $readOnly->exec("SET time_zone = '+00:00'");
  $runtimeInspection = AuditPrivilegeInspector::inspect($runtime, 'runtime');
  if (!$runtimeInspection['safe'])
  {
    // Only grant type/target; MariaDB's remaining text may include a password hash.
    $grantShapes = array_map(static function (string $grant): string
    {
      return preg_match('/^(GRANT .+? ON .+?) TO /', $grant, $match) === 1 ? $match[1] : 'UNPARSED_GRANT';
    }, $runtime->query('SHOW GRANTS')->fetchAll(PDO::FETCH_COLUMN));
    file_put_contents($root . '/storage/reports/foundation/audit-privilege-diagnostic-' . $engine . '.json',
      json_encode(['inspection' => $runtimeInspection, 'shapes' => $grantShapes], JSON_THROW_ON_ERROR));
  }
  $check($runtimeInspection['safe'], 'Read-only privilege inspection accepts the restricted runtime account');
  $check(AuditPrivilegeInspector::inspect($readOnly, 'verifier')['safe'], 'Read-only privilege inspection accepts the audit-only verifier account');
  $check(!AuditPrivilegeInspector::inspect($connection, 'runtime')['safe'], 'A migration account with broad database privileges cannot pass the runtime gate');
  $restrictedWriter = new AuditLogService($runtime);
  $restrictedWriter->recordStandalone($entry('RESTRICTED_WRITER_ENTRY'));
  $check((new AuditChainVerifier($readOnly))->verify($anchor)['valid'],
    'Runtime can append through the definer gateway and the read-only verifier checks the mixed chain');
  $reader = new AuditLogReader($runtime);
  $check($reader->list($actor, [])['scope'] === 'all', 'SuperAdmin reader works through the non-updatable audit view');
  $adminActor = $runtime->query("SELECT id, peran FROM akun_pengguna WHERE peran = 'ADMIN' LIMIT 1")->fetch(PDO::FETCH_ASSOC);
  $own = $reader->list($adminActor, []);
  $check($own['scope'] === 'self' && $own['total'] === 0, 'Admin scope stays enforced with least-privilege database grants');
  $original = $runtime->query('SELECT nama_lengkap FROM akun_pengguna WHERE id = ' . (int) $actor['id'])->fetchColumn();
  try
  {
    $restrictedWriter->run(static function (PDO $transaction, callable $record) use ($actor, $entry): void
    {
      $transaction->exec("UPDATE akun_pengguna SET nama_lengkap = 'Rolled back fixture' WHERE id = " . (int) $actor['id']);
      $record($entry('RESTRICTED_ROLLBACK_ENTRY'));
      throw new RuntimeException('Expected synthetic rollback.');
    });
  }
  catch (RuntimeException $error)
  {
    $check($error->getMessage() === 'Expected synthetic rollback.', 'The business error propagates through the restricted gateway');
  }
  $check($runtime->query('SELECT nama_lengkap FROM akun_pengguna WHERE id = ' . (int) $actor['id'])->fetchColumn() === $original
    && (int) $runtime->query("SELECT COUNT(*) FROM vw_log_audit WHERE kode_tindakan = 'RESTRICTED_ROLLBACK_ENTRY'")->fetchColumn() === 0,
    'Business and audit roll back together without a second audit connection');
  $committed = $restrictedWriter->run(static function (PDO $transaction, callable $record) use ($actor, $entry): array
  {
    $transaction->exec("UPDATE akun_pengguna SET nama_lengkap = 'Committed fixture' WHERE id = " . (int) $actor['id']);
    return $record($entry('RESTRICTED_COMMITTED_ENTRY'));
  });
  $check($committed['id'] > 0 && $runtime->query('SELECT nama_lengkap FROM akun_pengguna WHERE id = ' . (int) $actor['id'])->fetchColumn() === 'Committed fixture',
    'Business and audit commit together through the insert-only definer');
  foreach ([
    'SELECT * FROM log_audit',
    "INSERT INTO log_audit (peran_pelaku) VALUES ('SYSTEM')",
    "UPDATE log_audit SET alasan_tindakan = 'changed' WHERE id = 1",
    'DELETE FROM log_audit WHERE id = 1',
    'TRUNCATE TABLE log_audit',
    'ALTER TABLE log_audit ADD COLUMN forbidden INT',
    'DROP TABLE log_audit',
    'DROP TRIGGER trg_log_audit_sebelum_insert',
    'DROP PROCEDURE audit_append',
    'DROP VIEW vw_log_audit',
    "UPDATE vw_log_audit SET alasan_tindakan = 'changed' WHERE id = 1",
    'DELETE FROM vw_log_audit WHERE id = 1',
    'CREATE TABLE forbidden_fixture (id INT)',
    'GRANT SELECT ON log_audit TO ' . $identities['runtime'],
  ] as $sql)
  {
    $denied($runtime, $sql);
  }
  foreach (["CALL audit_append('SISTEM', NULL, 'SYSTEM', 'FORBIDDEN_CALL', 'akun_pengguna', '1', NULL, NULL, NULL, 'BERHASIL', '127.0.0.1', NULL)",
    'DELETE FROM akun_pengguna WHERE id = 0', 'SELECT * FROM log_audit',
    "INSERT INTO log_audit (peran_pelaku) VALUES ('SYSTEM')"] as $sql)
  {
    $denied($readOnly, $sql);
  }
  foreach (['writer', 'owner'] as $role)
  {
    $definition = $rootSql('SHOW CREATE USER ' . $identities[$role] . ';');
    $check(str_contains($definition, 'ACCOUNT LOCK'), 'The ' . $role . ' definer cannot sign in');
  }
  $grants = explode("\n", trim($rootSql('SHOW GRANTS FOR ' . $identities['writer'] . ';')));
  $check(count(array_filter($grants, static fn (string $grant): bool => str_contains($grant, ' ON ') && str_contains($grant, 'log_audit')
    && !str_contains($grant, 'GRANT INSERT ON '))) === 0, 'The writer definer has only INSERT on the physical audit table');
  try
  {
    $runtime->exec("CALL audit_append('SISTEM', NULL, 'SYSTEM', 'FORBIDDEN_CALL', 'akun_pengguna', '1', NULL, NULL, NULL, 'BERHASIL', '127.0.0.1', NULL)");
    throw new RuntimeException('The gateway bypassed the serialized writer.');
  }
  catch (PDOException $error)
  {
    $check(str_contains($error->getMessage(), 'AUDIT_CHAIN_LOCK_REQUIRED'), 'Even EXECUTE permission cannot bypass chain serialization');
  }
  // Force a batch boundary so version tracking also spans verifier batches.
  $restrictedWriter->run(static function (PDO $transaction, callable $record) use ($entry): void
  {
    for ($index = 0; $index < 1002; $index++)
    {
      $record($entry('BATCH_BOUNDARY_ENTRY', ['before' => null, 'after' => null]));
    }
  });
  $valid = (new AuditChainVerifier($readOnly))->verify($anchor);
  $check($valid['valid'] && $valid['checked'] > 1000, 'Full mixed-version verification crosses a 1000-row batch boundary');
  $anchorDirectory = $fixture['directory'] . '/audit-anchor';
  $runCli = static function (string $file, array $arguments = [], string $role = 'verifier') use ($root, $fixture, $accounts, $password, $anchorDirectory): array
  {
    $environment = array_merge(getenv(), [
      'RYLVA_ENV_FILE' => $fixture['directory'] . '/.env', 'APP_ENV' => 'testing',
      'DB_HOST' => '127.0.0.1', 'DB_PORT' => (string) $fixture['connection']['port'],
      'DB_NAME' => $fixture['database'], 'DB_USER' => $accounts[$role]['user'], 'DB_PASSWORD' => $password,
      'AUDIT_ANCHOR_DIRECTORY' => $anchorDirectory,
    ]);
    $process = proc_open([PHP_BINARY, '-d', 'display_errors=0', $root . '/' . $file, ...$arguments],
      [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $environment, ['bypass_shell' => true]);
    if (!is_resource($process))
    {
      throw new RuntimeException('The isolated audit CLI could not start.');
    }
    fclose($pipes[0]);
    $output = stream_get_contents($pipes[1]);
    stream_get_contents($pipes[2]);
    fclose($pipes[1]);
    fclose($pipes[2]);
    return ['exit' => proc_close($process), 'output' => $output];
  };
  foreach (['runtime', 'verifier'] as $role)
  {
    $inspection = $runCli('tools/maintenance/check-audit-privileges.php', ['--mode=' . $role], $role);
    $check($inspection['exit'] === 0 && json_decode($inspection['output'], true, 16, JSON_THROW_ON_ERROR)['safe']
      && !str_contains($inspection['output'], $password), 'The ' . $role . ' CLI gate returns safe metadata without raw grants or credentials');
  }
  $rootSql('GRANT SELECT ON `' . $fixture['database'] . '`.* TO ' . $identities['runtime'] . ';');
  $check(!AuditPrivilegeInspector::inspect($runtime, 'runtime')['safe'], 'An inherited schema-level grant is detected even when table grants look safe');
  $rootSql('REVOKE SELECT ON `' . $fixture['database'] . '`.* FROM ' . $identities['runtime'] . ';');
  $check(AuditPrivilegeInspector::inspect($runtime, 'runtime')['safe'], 'Removing the broad grant restores the least-privilege gate');
  $anchorPath = $anchorDirectory . '/chain-anchor.json';
  $uninitialized = $runCli('bin/cron/audit-chain-verify.php');
  $check($uninitialized['exit'] === 1 && !is_file($anchorPath), 'Cron refuses to silently initialize a missing anchor');
  $initialized = $runCli('bin/cron/audit-chain-verify.php', ['--initialize-anchor']);
  $anchorBytes = (string) file_get_contents($anchorPath);
  $cronAnchor = json_decode($anchorBytes, true, 16, JSON_THROW_ON_ERROR);
  $check($initialized['exit'] === 0 && $cronAnchor['id'] === $valid['lastId'] && $cronAnchor['hash'] === $valid['lastHash'],
    'Explicit cron initialization stores the verified tail using the read-only account');
  $normal = $runCli('bin/cron/audit-chain-verify.php');
  $check($normal['exit'] === 0 && json_decode($normal['output'], true, 16, JSON_THROW_ON_ERROR)['anchor'] === 'used',
    'Subsequent cron runs verify the existing external anchor');
  $anchorBytes = (string) file_get_contents($anchorPath);
  $check($runCli('bin/cron/audit-chain-verify.php', ['--initialize-anchor'])['exit'] === 1
    && file_get_contents($anchorPath) === $anchorBytes, 'Initialization cannot overwrite an existing anchor');
  $jobLock = fopen($anchorDirectory . '/verify.lock', 'c');
  flock($jobLock, LOCK_EX);
  $check($runCli('bin/cron/audit-chain-verify.php')['exit'] === 1 && file_get_contents($anchorPath) === $anchorBytes,
    'Concurrent cron processes cannot overwrite an anchor held by another verifier');
  flock($jobLock, LOCK_UN);
  fclose($jobLock);
  file_put_contents($anchorPath, '{invalid-anchor');
  $check($runCli('bin/cron/audit-chain-verify.php')['exit'] === 1 && file_get_contents($anchorPath) === '{invalid-anchor',
    'A corrupt anchor is preserved for investigation instead of being replaced');
  unlink($anchorPath);
  $check($runCli('bin/cron/audit-chain-verify.php')['exit'] === 1 && !is_file($anchorPath),
    'A deleted anchor causes cron failure without automatic rebaselining');
  file_put_contents($anchorPath, $anchorBytes);
  $tailId = $valid['lastId'];
  $tail = $admin->query('SELECT * FROM log_audit WHERE id = ' . $tailId)->fetch(PDO::FETCH_ASSOC);
  $admin->exec('DROP TRIGGER trg_log_audit_cegah_ubah');
  foreach (['alasan_tindakan' => 'Changed | reason 🌿', 'id_permintaan' => 'changed-request',
    'nilai_sesudah_json' => '{"changed":true}', 'alamat_ip_pelaku' => '203.0.113.9'] as $column => $changed)
  {
    $update = $admin->prepare('UPDATE log_audit SET `' . $column . '` = ? WHERE id = ?');
    $update->execute([$changed, $tailId]);
    $tampered = (new AuditChainVerifier($readOnly))->verify(['id' => $tailId, 'hash' => $tail['hash_entri']]);
    $check(!$tampered['valid'] && $tampered['reason'] === 'ENTRY_HASH_MISMATCH' && $tampered['brokenAtId'] === $tailId,
      'V2 detects a privileged edit to ' . $column . ' even with a matching stored tail hash');
    if ($column === 'alasan_tindakan')
    {
      $cronFailure = $runCli('bin/cron/audit-chain-verify.php');
      $check($cronFailure['exit'] === 2 && !json_decode($cronFailure['output'], true, 16, JSON_THROW_ON_ERROR)['valid']
        && file_get_contents($anchorPath) === $anchorBytes,
        'Read-only cron reports tampering with exit 2 and preserves the trusted anchor even when security-event insertion is forbidden');
    }
    $update->execute([$tail[$column], $tailId]);
  }
  $admin->exec('UPDATE log_audit SET versi_hash = 1 WHERE id = ' . $tailId);
  $downgraded = (new AuditChainVerifier($readOnly))->verify();
  $check(!$downgraded['valid'] && $downgraded['reason'] === 'HASH_VERSION_INVALID', 'A hash-version downgrade after v2 is refused across batch boundaries');
  $admin->exec('UPDATE log_audit SET versi_hash = 2 WHERE id = ' . $tailId);
  $check((new AuditChainVerifier($readOnly))->verify($anchor)['valid'], 'Restoring only synthetic tamper changes returns the fixture chain to valid');
  $check($runCli('bin/cron/audit-chain-verify.php')['exit'] === 0, 'Read-only cron recovers after synthetic tampering is restored');
}
finally
{
  // This database was freshly generated and its loopback datadir was verified above.
  // Drop objects before their definers. Keep this selected database until all root calls finish.
  $admin->exec('DROP PROCEDURE IF EXISTS audit_append');
  $admin->exec('DROP VIEW IF EXISTS vw_log_audit');
  $admin->exec('DROP TABLE IF EXISTS log_audit');
  foreach (array_reverse($createdUsers) as $identity)
  {
    $rootSql('DROP USER IF EXISTS ' . $identity . ';');
  }
  $admin->exec('DROP DATABASE `' . $fixture['database'] . '`');
}
$report = ['passed' => true, 'count' => count($checks), 'checks' => $checks,
  'realEmailSent' => false, 'productionDatabaseTouched' => false, 'temporaryAccountsRemoved' => true];
file_put_contents($root . '/storage/reports/foundation/audit-hardening-' . $engine . '.json',
  json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_UNICODE | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'count' => count($checks), 'engine' => $engine], JSON_THROW_ON_ERROR) . PHP_EOL;
