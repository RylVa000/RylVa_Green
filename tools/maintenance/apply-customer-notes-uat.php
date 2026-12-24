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
    AND TABLE_NAME = 'catatan_pelanggan' AND ENGINE = 'InnoDB'");
  if ((int) $exists->fetchColumn() === 0)
  {
    $statements = SqlScript::statements(file_get_contents($sqlFile));
    if (count($statements) !== 1 || !preg_match('/\ACREATE TABLE IF NOT EXISTS catatan_pelanggan\b/', trim($statements[0])))
    {
      throw new RuntimeException('Berkas migrasi tidak sesuai.');
    }
    $connection->exec($statements[0]);
  }
  $connection->query('SELECT id, akun_pelanggan_id, penulis_akun_id, isi_catatan, perlu_tindak_lanjut,
    sudah_ditindaklanjuti, hasil_tindak_lanjut, diselesaikan_oleh_akun_id, waktu_diselesaikan,
    status_dianonimkan, dibuat_pada FROM catatan_pelanggan LIMIT 0');
  $constraints = $connection->query("SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS
    WHERE CONSTRAINT_SCHEMA = DATABASE() AND TABLE_NAME = 'catatan_pelanggan'
      AND REFERENCED_TABLE_NAME = 'akun_pengguna' AND DELETE_RULE = 'RESTRICT'");
  if ((int) $constraints->fetchColumn() !== 3)
  {
    throw new RuntimeException('Relasi catatan pelanggan belum sesuai.');
  }
  echo "CATATAN_PELANGGAN_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi catatan pelanggan belum selesai. Periksa izin database UAT atau impor 0013_customer_operational_notes.sql lalu ulangi installer.\n");
  exit(1);
}
