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
    throw new RuntimeException('Migrasi hanya untuk UAT.');
  }
  $connection = DatabaseConnection::get();
  $exists = $connection->query("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
    AND TABLE_NAME = 'kapasitas_slot_tanggal' AND ENGINE = 'InnoDB'");
  if ((int) $exists->fetchColumn() === 0)
  {
    $statements = SqlScript::statements(file_get_contents($sqlFile));
    if (count($statements) !== 1 || !preg_match('/\ACREATE TABLE IF NOT EXISTS kapasitas_slot_tanggal\b/', trim($statements[0])))
    {
      throw new RuntimeException('Berkas migrasi tidak sesuai.');
    }
    $connection->exec($statements[0]);
  }
  $connection->query('SELECT tanggal_pengiriman, slot_pengiriman_id, kapasitas_pesanan FROM kapasitas_slot_tanggal LIMIT 0');
  $constraint = $connection->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'kapasitas_slot_tanggal'
      AND REFERENCED_TABLE_NAME = 'slot_pengiriman' AND DELETE_RULE = 'CASCADE'");
  if ((int) $constraint->fetchColumn() !== 1)
  {
    throw new RuntimeException('Relasi kapasitas belum sesuai.');
  }
  echo "KAPASITAS_TANGGAL_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi kapasitas belum selesai. Periksa izin database UAT atau impor 0012_delivery_slot_daily_capacity.sql lalu ulangi installer.\n");
  exit(1);
}
