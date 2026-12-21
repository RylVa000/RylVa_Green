<?php
declare(strict_types=1);

use RylvaGreen\Config\AppConfig;
use RylvaGreen\Infrastructure\Database\DatabaseConnection;
use RylvaGreen\Infrastructure\Database\SqlScript;

if (PHP_SAPI !== 'cli' || $argc !== 3)
{
  exit(2);
}
[$script, $root, $sqlFile] = $argv;
try
{
  require $root . '/vendor/autoload.php';
  AppConfig::boot($root . '/config/.env');
  if (AppConfig::get('APP_ENV') !== 'staging'
    || rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id'
    || !AppConfig::boolean('BACKEND_ENABLED'))
  {
    throw new RuntimeException('Migrasi khusus UAT.');
  }
  $connection = DatabaseConnection::get();
  $exists = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'cache_tarif_biteship' AND ENGINE = 'InnoDB'");
  if ((int) $exists->fetchColumn() === 0)
  {
    $statements = SqlScript::statements(file_get_contents($sqlFile));
    if (count($statements) !== 1 || !preg_match('/\ACREATE TABLE IF NOT EXISTS cache_tarif_biteship\b/', trim($statements[0])))
    {
      throw new RuntimeException('Berkas migrasi tidak sesuai.');
    }
    $connection->exec($statements[0]);
  }
  $connection->query('SELECT kunci, tarif_json, kedaluwarsa_pada FROM cache_tarif_biteship LIMIT 0');
  echo "BITESHIP_INSTANT_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi tarif Biteship belum selesai. Periksa izin database UAT atau impor 0011_biteship_instant_rates.sql, lalu ulangi installer.\n");
  exit(1);
}
