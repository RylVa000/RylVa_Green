-- Hanya metadata. Nama database berasal dari konfigurasi aplikasi.
-- Tidak bergantung pada pilihan database aktif di phpMyAdmin.
SELECT DATABASE() AS databaseAktif, 'berryl_rylva_green' AS databaseAplikasi;

-- Selalu empat baris. Periksa status tiap kolom, bukan hanya jumlah baris.
SELECT
  expected.tableName AS TABLE_NAME,
  expected.columnName AS COLUMN_NAME,
  CASE WHEN actual.COLUMN_NAME IS NULL THEN 'Belum ditemukan' ELSE 'Tersedia' END AS statusKolom,
  actual.DATA_TYPE AS tipeData
FROM (
  SELECT 'sesi_login' AS tableName, 'muatan_sesi' AS columnName
  UNION ALL
  SELECT 'akun_pengguna', 'counter_mfa_terakhir'
  UNION ALL
  SELECT 'akun_pengguna', 'waktu_gagal_login_pertama'
  UNION ALL
  SELECT 'akun_pengguna', 'versi_profil'
) AS expected
LEFT JOIN information_schema.COLUMNS AS actual
  ON actual.TABLE_SCHEMA = 'berryl_rylva_green'
  AND actual.TABLE_NAME = expected.tableName
  AND actual.COLUMN_NAME = expected.columnName
ORDER BY expected.tableName, expected.columnName;
