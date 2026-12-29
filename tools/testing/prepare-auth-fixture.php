<?php
declare(strict_types=1);

// This setup accepts only a fresh database made by verify-hosting-schema.php.
$root = dirname(__DIR__, 2);
require $root . '/vendor/autoload.php';
$engine = $argv[1] ?? 'mysql';
if (!in_array($engine, ['mysql', 'mariadb'], true))
{
  throw new InvalidArgumentException('Choose a local test database engine.');
}
$report = json_decode(file_get_contents($root . '/storage/reports/staging/schema-' . $engine . '.json'), true, 16, JSON_THROW_ON_ERROR);
$name = $report['databaseName'];
if (!preg_match('/^rylva_green_schema_(mysql|mariadb)_[a-f0-9]{8}_test$/D', $name))
{
  throw new RuntimeException('Authentication fixtures require a generated test database.');
}
$client = parse_ini_file($root . '/storage/cache/schema-' . $name . '/client.ini');
if ($client['host'] !== '127.0.0.1' || !in_array((int) $client['port'], [13367, 13368], true))
{
  throw new RuntimeException('Only isolated loopback test listeners are supported.');
}
$connection = new PDO('mysql:host=127.0.0.1;port=' . (int) $client['port'] . ';dbname=' . $name . ';charset=utf8mb4',
  $client['user'], $client['password'], [PDO::ATTR_ERRMODE => PDO::ERRMODE_EXCEPTION, PDO::ATTR_EMULATE_PREPARES => false]);
$connection->exec("SET time_zone = '+00:00'");
$identity = $connection->query('SELECT @@datadir AS dataPath')->fetch(PDO::FETCH_ASSOC);
$expectedPath = $root . ($engine === 'mysql' ? '/storage/cache/foundation-mysql/data' : '/storage/cache/mariadb-11.8.6/data-test');
$normalizePath = static fn (string $value): string => strtolower(rtrim(preg_replace('~/+~', '/', str_replace('\\', '/', $value)), '/'));
if (getenv('GITHUB_ACTIONS') !== 'true' && $normalizePath($identity['dataPath']) !== $normalizePath($expectedPath))
{
  throw new RuntimeException('The test database is not owned by this workspace.');
}
if ((int) $connection->query('SELECT COUNT(*) FROM akun_pengguna')->fetchColumn() !== 0)
{
  throw new RuntimeException('Create a new empty test schema before running authentication fixtures.');
}
$assertRuntimeColumns = static function (int $available) use ($root, $name, $connection): void
{
  $sql = file_get_contents($root . '/docs/runbook/hosting-security-runtime-readonly.sql');
  $sql = str_replace('berryl_rylva_green', $name, $sql);
  $sql = preg_replace('/^[ \t]*--[^\r\n]*\r?$/m', '', $sql);
  $results = [];
  foreach (explode(';', $sql) as $statement)
  {
    if (trim($statement) !== '')
    {
      if (!preg_match('/^\s*SELECT\b/i', $statement))
      {
        throw new RuntimeException('The runtime column check must remain read-only.');
      }
      $results[] = $connection->query($statement)->fetchAll(PDO::FETCH_ASSOC);
    }
  }
  $rows = $results[1] ?? [];
  $found = array_filter($rows, static fn (array $row): bool => $row['statusKolom'] === 'Tersedia');
  if (count($rows) !== 4 || count($found) !== $available)
  {
    throw new RuntimeException('The runtime column status query returned an unexpected result.');
  }
};
$assertRuntimeColumns(0);
$migration = preg_replace('/^[ \t]*--[^\r\n]*\r?$/m', '',
  file_get_contents($root . '/database/migrations/0002_security_runtime.sql'));
foreach (explode(';', $migration) as $sql)
{
  if (trim($sql) !== '')
  {
    $connection->exec($sql);
  }
}
$assertRuntimeColumns(4);
$connection->exec(file_get_contents($root . '/database/migrations/0003_customer_deletion_request.sql'));
foreach (RylvaGreen\Infrastructure\Database\SqlScript::statements(file_get_contents($root . '/database/migrations/0007_material_inventory.sql')) as $statement)
{
  $connection->exec($statement);
}
foreach (RylvaGreen\Infrastructure\Database\SqlScript::statements(file_get_contents($root . '/database/migrations/0008_bouquet_production.sql')) as $statement)
{
  $connection->exec($statement);
}
$connection->exec(file_get_contents($root . '/database/migrations/0010_customer_remember_device.sql'));
$connection->exec(file_get_contents($root . '/database/migrations/0011_biteship_instant_rates.sql'));
$connection->exec(file_get_contents($root . '/database/migrations/0012_delivery_slot_daily_capacity.sql'));
$connection->exec(file_get_contents($root . '/database/migrations/0013_customer_operational_notes.sql'));
$connection->exec(file_get_contents($root . '/database/migrations/0014_homepage_offers.sql'));
$connection->exec(file_get_contents($root . '/database/migrations/0015_homepage_offers_custom_color.sql'));
if (!in_array('--legacy-audit', $argv, true))
{
  foreach (RylvaGreen\Infrastructure\Database\SqlScript::statements(
    file_get_contents($root . '/database/migrations/0005_audit_hash_v2.sql')) as $statement)
  {
    $connection->exec($statement);
  }
}
$key = bin2hex(random_bytes(32));
$password = 'Fixture-' . bin2hex(random_bytes(12));
$totp = new RylvaGreen\Infrastructure\Security\TotpMfaService();
$secret = $totp->generateSecret();
$crypto = new RylvaGreen\Infrastructure\Security\SecretBoxCrypto($key);
$hash = (new RylvaGreen\Infrastructure\Security\PasswordHasher())->hash($password);
$insert = $connection->prepare('INSERT INTO akun_pengguna (email, nama_lengkap, nomor_telepon, peran, status_akun,
  hash_kata_sandi, status_mfa_aktif, rahasia_mfa_terenkripsi) VALUES (?, ?, ?, ?, ?, ?, ?, ?)');
$accounts = [
  ['customer', 'CUSTOMER', 'AKTIF'], ['unverified', 'CUSTOMER', 'BELUM_TERVERIFIKASI'],
  ['admin', 'ADMIN', 'AKTIF'], ['superadmin', 'SUPERADMIN', 'AKTIF'], ['suspended', 'CUSTOMER', 'DITANGGUHKAN'],
];
if (in_array('--with-order-reader', $argv, true))
{
  $accounts[] = ['customer-other', 'CUSTOMER', 'AKTIF'];
}
foreach ($accounts as [$prefix, $role, $status])
{
  $staff = $role !== 'CUSTOMER';
  $insert->execute([$prefix . '@auth.example.test', 'Local Test ' . $prefix, '+628123456789', $role, $status, $hash,
    $staff ? 1 : 0, $staff ? $crypto->encrypt($secret) : null]);
}
$directory = $root . '/storage/cache/auth-' . bin2hex(random_bytes(8));
mkdir($directory, 0700, true);
$fixture = [
  'root' => $root, 'directory' => $directory, 'database' => $name, 'connection' => $client,
  'settings' => ['appKey' => $key, 'sessionSecret' => bin2hex(random_bytes(32)), 'policyVersion' => 'TEST-v1',
    'loginIpFailureLimit' => 20, 'captchaProvider' => 'fixture', 'captchaSiteKey' => 'fixture-only'],
  'password' => $password, 'totpSecret' => $secret,
];
$file = $directory . '/settings.json';
file_put_contents($file, json_encode($fixture, JSON_THROW_ON_ERROR));
$environment = "APP_ENV=testing\nAPP_BASE_URL=http://127.0.0.1\nAPP_TIMEZONE=UTC\n"
  . "DB_HOST=127.0.0.1\nDB_PORT=" . (int) $client['port'] . "\nDB_NAME=" . $name . "\nDB_USER=local_fixture\n";
file_put_contents($directory . '/.env', $environment);
echo json_encode(['fixtureFile' => $file], JSON_THROW_ON_ERROR) . PHP_EOL;
