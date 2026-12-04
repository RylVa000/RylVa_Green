-- Pilih database RylVa di phpMyAdmin terlebih dahulu. Hanya SELECT metadata.
-- Acuan: 68 tabel, 10 view, 23 trigger, 136 foreign key, 10 view INVOKER.
-- Kueri terakhir harus kosong; setiap baris menunjukkan objek yang belum ditemukan.
-- Pilih database aplikasi di phpMyAdmin terlebih dahulu.
-- Hanya metadata: tidak membaca baris akun, produk, pesanan, atau kredensial.
SELECT
  VERSION() AS databaseVersion,
  (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_TYPE = 'BASE TABLE'
  ) AS baseTables,
  (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_TYPE = 'VIEW'
  ) AS views,
  (
    SELECT COUNT(*)
    FROM information_schema.TRIGGERS
    WHERE TRIGGER_SCHEMA = DATABASE()
  ) AS triggers,
  (
    SELECT COUNT(*)
    FROM information_schema.TABLES
    WHERE TABLE_SCHEMA = DATABASE()
      AND TABLE_NAME IN (
        'akun_pengguna',
        'sesi_login',
        'kode_verifikasi',
        'batas_laju_permintaan',
        'produk',
        'varian_produk',
        'stok_varian_produk'
      )
  ) AS coreTablesPresent;

SELECT
  (SELECT COUNT(*) FROM information_schema.REFERENTIAL_CONSTRAINTS WHERE CONSTRAINT_SCHEMA = DATABASE()) AS foreignKeys,
  (SELECT COUNT(*) FROM information_schema.VIEWS WHERE TABLE_SCHEMA = DATABASE() AND SECURITY_TYPE = 'INVOKER') AS invokerViews;

SELECT expected.objectType, expected.objectName AS missingObject
FROM (
  SELECT 'akun_pengguna' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'alamat_pengguna' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'antrean_keluar' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'atribut_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'bahan_produksi' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'batas_laju_permintaan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'batch_persediaan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'catatan_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'daftar_keinginan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'detail_resep_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'foto_komplain' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'foto_pengiriman' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'gambar_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'identitas_eksternal' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'item_daftar_keinginan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'item_keranjang_belanja' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'item_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kategori_pilihan_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kategori_pilihan_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kategori_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kebutuhan_bahan_buket_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kebutuhan_bahan_opsi_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'keranjang' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kode_verifikasi' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'komplain' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'komponen_paket_berkebun' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'konfigurasi_buket_keranjang' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'konfigurasi_buket_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'kunci_pekerjaan_terjadwal' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'log_audit' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'log_peristiwa_keamanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'lokasi_stok' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'nilai_atribut_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'nilai_atribut_varian' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'notifikasi' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'opsi_pilihan_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pengaturan_sistem' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pengembalian_dana' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pengiriman' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'percobaan_pembayaran_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'peristiwa_pembayaran' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'peristiwa_pengiriman' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'permintaan_pembatalan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'persetujuan_operasi_sensitif' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pilihan_atribut_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pilihan_buket_keranjang' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'pilihan_buket_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'poin_informasi_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'produksi_buket_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'rekonsiliasi_pembayaran_harian' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'relasi_produk_kategori' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'relasi_rekomendasi_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'resep_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'reservasi_stok_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'riwayat_perubahan_stok_bahan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'riwayat_perubahan_stok_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'riwayat_status_pesanan' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'riwayat_status_produksi_buket' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'sesi_login' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'slot_pengiriman' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'stok_bahan_produksi' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'stok_varian_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'tanggal_tutup' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'ulasan_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'varian_produk' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'zona_layanan_kurir' AS objectName, 'BASE TABLE' AS objectType
  UNION ALL
  SELECT 'bahan_florist' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'kategori' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'mutasi_stok_bahan' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'mutasi_stok_produk' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'snapshot_produk_pesanan' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'stok_bahan_florist' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'vw_ringkasan_dasbor_admin' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'vw_ringkasan_detail_produk' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'vw_stok_tersedia_checkout' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'vw_rekomendasi_produk_aktif' AS objectName, 'VIEW' AS objectType
  UNION ALL
  SELECT 'trg_catatan_pesanan_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_catatan_pesanan_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_komponen_paket_validasi_insert' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_komponen_paket_validasi_update' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_log_audit_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_log_audit_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_log_audit_sebelum_insert' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_pengembalian_dana_maker_checker_insert' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_pengembalian_dana_maker_checker_update' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_persetujuan_sensitif_dual_control' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_produk_cegah_hapus_bertransaksi' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_produk_cegah_stok_negatif' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_rekomendasi_cegah_diri_sendiri_insert' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_rekomendasi_cegah_diri_sendiri_update' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_stok_bahan_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_stok_bahan_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_stok_produk_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_stok_produk_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_status_pesanan_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_status_pesanan_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_status_produksi_cegah_hapus' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_riwayat_status_produksi_cegah_ubah' AS objectName, 'TRIGGER' AS objectType
  UNION ALL
  SELECT 'trg_varian_produk_cegah_stok_negatif' AS objectName, 'TRIGGER' AS objectType
) AS expected
LEFT JOIN (
  SELECT TABLE_NAME AS objectName, TABLE_TYPE AS objectType FROM information_schema.TABLES WHERE TABLE_SCHEMA = DATABASE()
  UNION ALL
  SELECT TRIGGER_NAME AS objectName, 'TRIGGER' AS objectType FROM information_schema.TRIGGERS WHERE TRIGGER_SCHEMA = DATABASE()
) AS actual ON actual.objectName = expected.objectName AND actual.objectType = expected.objectType
WHERE actual.objectName IS NULL
ORDER BY expected.objectType, expected.objectName;
