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
    throw new RuntimeException('Migrasi hanya tersedia untuk aplikasi staging UAT.');
  }
  $connection = DatabaseConnection::get();
  $exists = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'perangkat_pelanggan_diingat' AND ENGINE = 'InnoDB'");
  if ((int) $exists->fetchColumn() === 0)
  {
    $statements = SqlScript::statements(file_get_contents($sqlFile));
    if (count($statements) !== 1 || !preg_match('/\ACREATE TABLE IF NOT EXISTS perangkat_pelanggan_diingat\b/', trim($statements[0])))
    {
      throw new RuntimeException('Berkas migrasi perangkat tidak sesuai.');
    }
    $connection->exec($statements[0]);
  }
  $connection->query('SELECT id, sesi_login_id, hash_token, waktu_kedaluwarsa FROM perangkat_pelanggan_diingat LIMIT 0');
  $constraint = $connection->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'perangkat_pelanggan_diingat'
      AND REFERENCED_TABLE_NAME = 'sesi_login' AND DELETE_RULE = 'CASCADE'");
  if ((int) $constraint->fetchColumn() !== 1)
  {
    throw new RuntimeException('Relasi perangkat dan sesi tidak tersedia.');
  }
  $indexes = $connection->query("SELECT COUNT(*) FROM information_schema.STATISTICS
    WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = 'perangkat_pelanggan_diingat'
      AND NON_UNIQUE = 0 AND ((INDEX_NAME = 'uq_perangkat_diingat_sesi' AND COLUMN_NAME = 'sesi_login_id')
        OR (INDEX_NAME = 'uq_perangkat_diingat_token' AND COLUMN_NAME = 'hash_token'))");
  if ((int) $indexes->fetchColumn() !== 2)
  {
    throw new RuntimeException('Indeks perangkat yang diingat belum sesuai.');
  }
  echo "INGAT_SAYA_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi Ingat saya belum selesai. Periksa izin CREATE TABLE database UAT, atau impor 0010_customer_remember_device.sql di database UAT lalu ulangi installer.\n");
  exit(1);
}
