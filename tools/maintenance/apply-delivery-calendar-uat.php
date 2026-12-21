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
$connection = null;
try
{
  require $root . '/vendor/autoload.php';
  AppConfig::boot($root . '/config/.env');
  if (AppConfig::get('APP_ENV') !== 'staging' || rtrim(AppConfig::get('APP_BASE_URL', ''), '/') !== 'https://uat.rylvagreen.biz.id'
    || !AppConfig::boolean('BACKEND_ENABLED'))
  {
    throw new RuntimeException('Migrasi hanya tersedia untuk aplikasi staging UAT.');
  }
  $connection = DatabaseConnection::get();
  $connection->query('SELECT tanggal_libur, keterangan_tutup, ditetapkan_oleh_akun_id FROM tanggal_tutup LIMIT 0');
  $connection->query('SELECT kode_slot, jam_mulai_wib, lead_time_minimum_jam, kuota_maksimum_pesanan_harian FROM slot_pengiriman LIMIT 0');
  $connection->query('SELECT pesanan_id, jenis_catatan, kanal_komunikasi, waktu_kesepakatan_pelanggan FROM catatan_pesanan LIMIT 0');
  $statements = SqlScript::statements(file_get_contents($sqlFile));
  if (count($statements) !== 1 || !preg_match('/\AINSERT INTO slot_pengiriman\b/', trim($statements[0])))
  {
    throw new RuntimeException('Berkas inisialisasi slot tidak sesuai.');
  }
  $connection->beginTransaction();
  $connection->exec($statements[0]);
  if ((int) $connection->query("SELECT COUNT(*) FROM slot_pengiriman WHERE kode_slot IN ('PAGI', 'SIANG', 'SORE')")->fetchColumn() !== 3)
  {
    throw new RuntimeException('Slot pengiriman belum lengkap.');
  }
  $connection->commit();
  echo "KALENDER_SCHEMA=OK\n";
}
catch (Throwable)
{
  if ($connection?->inTransaction())
  {
    $connection->rollBack();
  }
  fwrite(STDERR, "Inisialisasi kalender belum selesai. Periksa konfigurasi database UAT dan izin slot_pengiriman.\n");
  exit(1);
}
