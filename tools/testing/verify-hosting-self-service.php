<?php
declare(strict_types=1);

// Tests only generated schemas on the workspace-owned loopback database servers.
$root = dirname(__DIR__, 2);
$engine = $argv[1] ?? 'mariadb';
$uat = ($argv[2] ?? '') === '--uat';
if (PHP_SAPI !== 'cli' || !in_array($engine, ['mysql', 'mariadb'], true)
  || count($argv) > 3 || (isset($argv[2]) && !$uat))
{
  throw new InvalidArgumentException('Choose the local mysql or mariadb test server.');
}
ini_set('zend.exception_ignore_args', '1');
umask(0077);
$client = $engine === 'mysql'
  ? 'C:/laragon/bin/mysql/mysql-8.4.3-winx64/bin/mysql.exe'
  : $root . '/storage/cache/mariadb-11.8.6/mariadb-11.8.6-winx64/bin/mariadb.exe';
$port = $engine === 'mysql' ? 13367 : 13368;
$adminArguments = $engine === 'mysql'
  ? ['--defaults-file=' . $root . '/storage/cache/foundation-mysql/admin.ini']
  : ['--no-defaults', '--protocol=TCP', '--host=127.0.0.1', '--port=13368', '--user=root'];

$runSql = static function (array $arguments, string $sql) use ($client, $root): array
{
  $process = proc_open([$client, ...$arguments, '--default-character-set=utf8mb4',
    '--batch', '--raw', '--skip-column-names'],
    [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, null, ['bypass_shell' => true]);
  if (!is_resource($process))
  {
    throw new RuntimeException('The local database client could not start.');
  }
  fwrite($pipes[0], $sql);
  fclose($pipes[0]);
  $output = stream_get_contents($pipes[1]);
  $error = stream_get_contents($pipes[2]);
  fclose($pipes[1]);
  fclose($pipes[2]);
  $exitCode = proc_close($process);
  preg_match('/ERROR\s+(\d+)\s+\(([A-Z0-9]{5})\)/', $error, $match);
  preg_match('/at line (\d+)/', $error, $lineMatch);
  preg_match('/Illegal mix of collations[^\r\n]*/', $error, $collationMatch);
  return ['exitCode' => $exitCode, 'output' => $output,
    'driverCode' => isset($match[1]) ? (int) $match[1] : null,
    'sqlState' => $match[2] ?? null, 'line' => $lineMatch[1] ?? null,
    'collationDetail' => $collationMatch[0] ?? null];
};
$runAdmin = static function (string $sql) use ($runSql, $adminArguments): string
{
  $result = $runSql($adminArguments, $sql);
  if ($result['exitCode'] !== 0)
  {
    throw new RuntimeException('Local database setup failed; driver=' . ($result['driverCode'] ?? 'unavailable'));
  }
  return trim($result['output']);
};
$identity = explode("\t", $runAdmin('SELECT @@datadir, @@port;'));
$normalizePath = static fn (string $path): string => strtolower(rtrim(str_replace('\\', '/', $path), '/'));
$expectedDataPath = $root . ($engine === 'mysql'
  ? '/storage/cache/foundation-mysql/data' : '/storage/cache/mariadb-11.8.6/data-test');
if ($normalizePath($identity[0] ?? '') !== $normalizePath($expectedDataPath)
  || (int) ($identity[1] ?? 0) !== $port)
{
  throw new RuntimeException('The database listener is not owned by this workspace.');
}

$token = bin2hex(random_bytes(6));
$database = 'rylva_host_probe_' . $token . '_test';
$username = 'rv_probe_' . $token;
$password = bin2hex(random_bytes(24));
$account = "'" . $username . "'@'127.0.0.1'";
$directory = $root . '/storage/cache/hosting-db-probe-' . $token;
mkdir($directory, 0700, true);
$configurationPath = $directory . '/client.ini';
file_put_contents($configurationPath, "[client]\nprotocol=TCP\nhost=127.0.0.1\nport=" . $port
  . "\nuser=" . $username . "\npassword=" . $password . "\n");
$arguments = ['--defaults-file=' . $configurationPath];
$checks = [];
$check = static function (bool $condition, string $message) use (&$checks): void
{
  if (!$condition)
  {
    throw new RuntimeException($message);
  }
  $checks[] = $message;
};
$probe = str_replace('`berryl_rylva_green`', '`' . $database . '`',
  file_get_contents($root . '/deploy/hosting-self-service/tes-db-hosting.sql'));
$cleanup = str_replace('`berryl_rylva_green`', '`' . $database . '`',
  file_get_contents($root . '/deploy/hosting-self-service/bersihkan-tes-db-hosting.sql'));
$databaseCreated = false;
$accountCreated = false;
$extraFiles = [];
try
{
  $runAdmin('CREATE DATABASE `' . $database . '` CHARACTER SET utf8mb4 COLLATE utf8mb4_unicode_ci;');
  $databaseCreated = true;
  $runAdmin('CREATE USER ' . $account . " IDENTIFIED BY '" . $password . "';");
  $accountCreated = true;
  $runAdmin('GRANT ALTER, ALTER ROUTINE, CREATE, CREATE ROUTINE, CREATE TEMPORARY TABLES,
    CREATE VIEW, DELETE, DROP, EVENT, EXECUTE, INDEX, INSERT, LOCK TABLES, REFERENCES,
    SELECT, SHOW VIEW, TRIGGER, UPDATE ON `' . $database . '`.* TO ' . $account . ';');
  $runAdmin('CREATE TABLE `' . $database . '`.business_guard (id INT PRIMARY KEY, payload VARCHAR(32));
    INSERT INTO `' . $database . "`.business_guard VALUES (1, 'preserve-business-data');");

  $result = $runSql($arguments, $probe);
  $check($result['exitCode'] === 0,
    'A schema-only account executes the complete SQL probe; driver=' . ($result['driverCode'] ?? 'none')
      . '; line=' . ($result['line'] ?? 'none') . '; ' . ($result['collationDetail'] ?? ''));
  foreach (['DB_OBJECTS=OK', 'DB_ROLLBACK=OK', 'DB_CHAIN_COMMIT=OK', 'DB_CLEANUP=OK', 'DB_PROBE=OK'] as $status)
  {
    $check(str_contains($result['output'], $status), $status);
  }
  $check(!str_contains($result['output'], '=FAIL'), 'All transaction and hash checks pass');
  $countObjects = static function () use ($runAdmin, $database): bool
  {
    return $runAdmin("SELECT (SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = '"
      . $database . "') = 1 AND (SELECT COUNT(*) FROM information_schema.ROUTINES WHERE ROUTINE_SCHEMA = '"
      . $database . "') = 0 AND (SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '"
      . $database . "') = 0;") === '1';
  };
  $check($countObjects(), 'The probe removes only its objects and preserves the sentinel table');

  $repeat = $runSql($arguments, $probe);
  $check($repeat['exitCode'] === 0 && str_contains($repeat['output'], 'DB_PROBE=OK'),
    'The same probe can run again after successful cleanup');
  $runAdmin('REVOKE CREATE ROUTINE ON `' . $database . '`.* FROM ' . $account . ';');
  $denied = $runSql($arguments, $probe);
  $check($denied['exitCode'] !== 0 && in_array($denied['driverCode'], [1044, 1142, 1227, 1370], true),
    'A missing CREATE ROUTINE privilege stops the import');
  $partial = $runAdmin("SELECT COUNT(*) FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = '" . $database . "';");
  $check($partial === '3', 'The failure case exercises cleanup after partially committed DDL');
  for ($attempt = 0; $attempt < 2; $attempt++)
  {
    $cleaned = $runSql($arguments, $cleanup);
    $check($cleaned['exitCode'] === 0 && str_contains($cleaned['output'], 'DB_CLEANUP=OK') && $countObjects(),
      'Dedicated cleanup succeeds after partial failure and on repetition ' . ($attempt + 1));
  }
  $check($runAdmin('SELECT payload FROM `' . $database . '`.business_guard WHERE id = 1;') === 'preserve-business-data',
    'Existing sentinel data remains unchanged after every scenario');
  $check($runAdmin("SELECT IS_FREE_LOCK(CONCAT('rv-host-probe-', LEFT(SHA2('" . $database . "', 256), 40)));") === '1',
    'Both normal completion and failed connections release the probe lock');
  if ($uat)
  {
    require $root . '/vendor/autoload.php';
    $qualifiedMigrations = RylvaGreen\Infrastructure\Database\UatMigrationPlan::scripts($root, $database);
    $invalidIdentifierRejected = false;
    try
    {
      RylvaGreen\Infrastructure\Database\UatMigrationPlan::scripts($root, 'invalid`; DROP DATABASE other;');
    }
    catch (InvalidArgumentException)
    {
      $invalidIdentifierRejected = true;
    }
    $check($invalidIdentifierRejected, 'The offline migration plan rejects SQL in database identifiers');
    $runAdmin('GRANT CREATE ROUTINE ON `' . $database . '`.* TO ' . $account . ';');
    $baseline = $runSql($arguments, 'USE `' . $database . '`;' . "\n"
      . file_get_contents($root . '/database/schema/rylva-staging-structure.sql'));
    $check($baseline['exitCode'] === 0, 'The UAT fixture imports the empty application baseline with schema-only privileges');
    $inventory = str_replace(['`berryl_rylva_green`', "'berryl_rylva_green'"],
      ['`' . $database . '`', "'" . $database . "'"],
      file_get_contents($root . '/deploy/hosting-self-service/preflight-hosting-uat.sql'));
    $inventoryStatements = RylvaGreen\Infrastructure\Database\SqlScript::statements($inventory);
    foreach ($inventoryStatements as $statement)
    {
      if (!preg_match('/^\s*SELECT\b/i', $statement))
      {
        throw new RuntimeException('The hosting UAT inventory must remain read-only.');
      }
    }
    $wrongSchema = $runSql($arguments, 'USE information_schema; SELECT COUNT(*) FROM stok_varian_produk;');
    $check($wrongSchema['exitCode'] !== 0 && $wrongSchema['driverCode'] === 1109,
      'An unqualified stock query reproduces error 1109 when information_schema is active');
    foreach ($inventoryStatements as $index => $statement)
    {
      $separate = $runSql($arguments, 'USE information_schema;' . "\n" . $statement . ';');
      $check($separate['exitCode'] === 0,
        'Qualified inventory statement ' . ($index + 1) . ' works independently with information_schema active');
    }
    $before = $runSql($arguments, $inventory);
    $check($before['exitCode'] === 0, 'The read-only inventory runs before all four migrations');
    foreach (['M0002=MISSING', 'M0003=MISSING', 'M0004=MISSING', 'M0005=MISSING'] as $status)
    {
      $check(str_contains($before['output'], $status), $status);
    }
    $envPath = $directory . '/uat.env';
    $environment = ['APP_ENV' => 'staging', 'APP_DEBUG' => 'false', 'APP_TIMEZONE' => 'UTC',
      'APP_BASE_URL' => 'https://fixture.example.test', 'DB_HOST' => '127.0.0.1',
      'DB_PORT' => (string) $port, 'DB_NAME' => $database, 'DB_USER' => $username, 'DB_PASSWORD' => $password];
    file_put_contents($envPath, RylvaGreen\Config\EnvironmentFile::encode($environment));
    $extraFiles[] = $envPath;
    $runAudit = static function (array $arguments = []) use ($root, $envPath, $environment): array
    {
      $childEnvironment = getenv();
      foreach (array_keys($environment) as $key)
      {
        unset($childEnvironment[$key]);
      }
      $childEnvironment['RYLVA_ENV_FILE'] = $envPath;
      $process = proc_open([PHP_BINARY, $root . '/tools/maintenance/check-uat-audit.php', ...$arguments],
        [['pipe', 'r'], ['pipe', 'w'], ['pipe', 'w']], $pipes, $root, $childEnvironment, ['bypass_shell' => true]);
      if (!is_resource($process))
      {
        throw new RuntimeException('The UAT read-only checker could not start.');
      }
      fclose($pipes[0]);
      $output = stream_get_contents($pipes[1]);
      stream_get_contents($pipes[2]);
      fclose($pipes[1]);
      fclose($pipes[2]);
      return ['exitCode' => proc_close($process), 'result' => json_decode($output, true)];
    };
    $legacyCheck = $runAudit();
    $check($legacyCheck['exitCode'] === 0 && $legacyCheck['result']['valid']
      && $legacyCheck['result']['anchor'] === 'absent' && $legacyCheck['result']['readOnly'],
      'The UAT checker verifies legacy audit without writing a baseline');
    foreach (['0002_security_runtime.sql', '0003_customer_deletion_request.sql'] as $migration)
    {
      $script = $qualifiedMigrations[$migration]
        ?? file_get_contents($root . '/database/migrations/' . $migration);
      $context = isset($qualifiedMigrations[$migration]) ? 'information_schema' : $database;
      $result = $runSql($arguments, 'USE `' . $context . '`;' . "\n" . $script);
      $check($result['exitCode'] === 0, 'The schema account applies ' . $migration);
    }
    $stockStatements = RylvaGreen\Infrastructure\Database\SqlScript::statements(
      $qualifiedMigrations['0004_stock_balance_guards.sql']);
    $firstStock = $runSql($arguments, 'USE information_schema;' . $stockStatements[0] . ';');
    $partialInventory = $runSql($arguments, $inventory);
    $check($firstStock['exitCode'] === 0 && $partialInventory['exitCode'] === 0
      && str_contains($partialInventory['output'], 'M0004=PARTIAL'),
      'The inventory distinguishes partially applied stock DDL from a missing migration');
    $stockResult = $runSql($arguments, 'USE information_schema;'
      . implode(";\n", array_slice($stockStatements, 1)) . ';');
    $auditResult = $runSql($arguments, 'USE information_schema;' . "\n"
      . $qualifiedMigrations['0005_audit_hash_v2.sql']);
    $check($stockResult['exitCode'] === 0 && $auditResult['exitCode'] === 0,
      'The schema account applies the remaining stock guards and audit v2 without another definer');
    $after = $runSql($arguments, $inventory);
    $check($after['exitCode'] === 0, 'The same read-only inventory runs after all migrations');
    foreach (['M0002=PRESENT', 'M0003=PRESENT', 'M0004=PRESENT', 'M0005=PRESENT'] as $status)
    {
      $check(str_contains($after['output'], $status), $status);
    }
    foreach (['stok_duplikat', 'batch_duplikat', 'stok_negatif', 'batch_negatif',
      'pasangan_varian_stok', 'pasangan_varian_batch'] as $status)
    {
      $check(str_contains($after['output'], $status . "\t0"), 'Empty fixture has no ' . $status);
    }
    $pdo = new PDO('mysql:host=127.0.0.1;port=' . $port . ';dbname=' . $database . ';charset=utf8mb4',
      $username, $password, [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION]);
    $receipt = (new RylvaGreen\Domain\Audit\Services\AuditLogService($pdo))->recordStandalone([
      'actorType' => 'SISTEM', 'role' => 'SYSTEM', 'action' => 'UAT_CHECK_TEST',
      'objectType' => 'hosting_probe', 'objectId' => '1', 'reason' => 'Uji akun sendiri 🌱',
    ]);
    $anchorPath = $directory . '/anchor.json';
    file_put_contents($anchorPath, json_encode($receipt, JSON_THROW_ON_ERROR));
    $extraFiles[] = $anchorPath;
    $verified = $runAudit(['--anchor=' . $anchorPath]);
    $check($verified['exitCode'] === 0 && $verified['result']['valid']
      && $verified['result']['checked'] === 1 && $verified['result']['anchor'] === 'used'
      && $verified['result']['productionAuditIsolation'] === false,
      'The checker verifies an actual v2 entry and trusted anchor without claiming production isolation');
    file_put_contents($anchorPath, json_encode(['id' => $receipt['id'], 'hash' => str_repeat('0', 64)], JSON_THROW_ON_ERROR));
    $mismatch = $runAudit(['--anchor=' . $anchorPath]);
    $check($mismatch['exitCode'] === 2 && !$mismatch['result']['valid']
      && $mismatch['result']['reason'] === 'ANCHOR_HASH_MISMATCH',
      'The checker propagates a trusted-anchor mismatch as exit 2');
    $check($runAudit(['--anchor=' . $directory . '/missing.json'])['exitCode'] === 1,
      'An explicit missing anchor is never silently ignored');
    file_put_contents($envPath, RylvaGreen\Config\EnvironmentFile::encode([...$environment, 'APP_ENV' => 'production']));
    $check($runAudit()['exitCode'] === 1, 'The UAT checker refuses use as a production privilege gate');
    $check((int) $pdo->query('SELECT COUNT(*) FROM log_audit')->fetchColumn() === 1,
      'Read-only checker success and failures never append audit or create extra entries');
  }
  $report = ['passed' => true, 'engine' => $engine, 'checks' => $checks,
    'probeSha256' => hash_file('sha256', $root . '/deploy/hosting-self-service/tes-db-hosting.sql'),
    'cleanupSha256' => hash_file('sha256', $root . '/deploy/hosting-self-service/bersihkan-tes-db-hosting.sql'),
    'remoteOperations' => 0];
  if ($uat)
  {
    $report['qualifiedMigrationHashes'] = array_map(
      static fn (string $script): string => hash('sha256', $script), $qualifiedMigrations
    );
    $report['uatPreflightSha256'] = hash_file('sha256',
      $root . '/deploy/hosting-self-service/preflight-hosting-uat.sql');
  }
}
finally
{
  foreach ($extraFiles as $file)
  {
    unlink($file);
  }
  if ($databaseCreated)
  {
    $runAdmin('DROP DATABASE `' . $database . '`;');
  }
  if ($accountCreated)
  {
    $runAdmin('DROP USER ' . $account . ';');
  }
  unlink($configurationPath);
}
$reportPath = $root . '/storage/reports/staging/self-service-' . ($uat ? 'uat-' : '') . 'test-' . $engine . '.json';
file_put_contents($reportPath, json_encode($report, JSON_PRETTY_PRINT | JSON_UNESCAPED_SLASHES | JSON_THROW_ON_ERROR));
echo json_encode(['passed' => true, 'engine' => $engine, 'checks' => count($checks),
  'report' => str_replace('\\', '/', $reportPath)], JSON_THROW_ON_ERROR) . PHP_EOL;
