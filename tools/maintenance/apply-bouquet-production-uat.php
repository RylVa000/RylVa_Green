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
  if (AppConfig::get('APP_ENV') !== 'staging' || rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id'
    || !AppConfig::boolean('BACKEND_ENABLED'))
  {
    fwrite(STDERR, "Migrasi hanya tersedia untuk aplikasi staging UAT.\n");
    exit(1);
  }
  $connection = DatabaseConnection::get();
  $exists = $connection->prepare("SELECT COUNT(*) FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE() AND TABLE_NAME = ? AND ENGINE = 'InnoDB'");
  $tables = ['profil_resep_buket', 'bahan_konfigurasi_buket', 'rakitan_buket_keranjang', 'tindakan_produksi_buket', 'aksi_rakitan_buket'];
  foreach (SqlScript::statements(file_get_contents($sqlFile)) as $statement)
  {
    if (!preg_match('/\ACREATE TABLE IF NOT EXISTS ([a-z_]+)\b/', trim($statement), $match) || !in_array($match[1], $tables, true))
    {
      throw new RuntimeException('Migration contains an unsupported statement.');
    }
    $exists->execute([$match[1]]);
    if ((int) $exists->fetchColumn() === 0)
    {
      $connection->exec($statement);
    }
  }
  foreach ($tables as $table)
  {
    $exists->execute([$table]);
    if ((int) $exists->fetchColumn() !== 1)
    {
      throw new RuntimeException('Bouquet table missing or incompatible.');
    }
  }
  $connection->query('SELECT resep_buket_id, versi, konfigurasi_json FROM profil_resep_buket LIMIT 0');
  $connection->query('SELECT resep_buket_id, bahan_produksi_id FROM bahan_konfigurasi_buket LIMIT 0');
  $connection->query('SELECT item_keranjang_id, resep_buket_id, konfigurasi_json, harga_disetujui, versi_disetujui FROM rakitan_buket_keranjang LIMIT 0');
  $connection->query('SELECT kunci, produksi_buket_id, sidik FROM tindakan_produksi_buket LIMIT 0');
  $connection->query('SELECT kunci, akun_pengguna_id, sidik FROM aksi_rakitan_buket LIMIT 0');
  echo "BUKET_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi buket belum selesai. Periksa izin CREATE TABLE database UAT atau jalankan 0008_bouquet_production.sql lewat pengelola database UAT, lalu ulangi installer.\n");
  exit(1);
}
