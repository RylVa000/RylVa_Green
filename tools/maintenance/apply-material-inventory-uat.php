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
  $tables = ['profil_bahan_produksi', 'batch_bahan_produksi', 'alokasi_bahan_produksi', 'detail_mutasi_bahan'];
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
      throw new RuntimeException('Material table missing or incompatible.');
    }
  }
  $connection->query('SELECT bahan_produksi_id, kelompok_ui, lacak_batch, kemasan_json, petunjuk_penyimpanan, catatan_bahan FROM profil_bahan_produksi LIMIT 0');
  $connection->query('SELECT id, bahan_produksi_id, lokasi_stok_id, nomor_batch, tanggal_terima, tanggal_kedaluwarsa, saldo, dialokasikan FROM batch_bahan_produksi LIMIT 0');
  $connection->query('SELECT id, bahan_produksi_id, lokasi_stok_id, batch_bahan_id, produksi_buket_pesanan_id, kebutuhan_bahan_id, jumlah, terpakai, dilepas, pengaju_akun_id, dibuat_pada FROM alokasi_bahan_produksi LIMIT 0');
  $connection->query('SELECT riwayat_id, jenis_ui, batch_bahan_id, alokasi_bahan_id, referensi_dokumen, fingerprint FROM detail_mutasi_bahan LIMIT 0');
  echo "MATERIAL_SCHEMA=OK\n";
}
catch (Throwable)
{
  fwrite(STDERR, "Migrasi bahan belum selesai. Periksa izin CREATE TABLE database UAT atau jalankan 0007_material_inventory.sql lewat pengelola database UAT, lalu ulangi installer.\n");
  exit(1);
}
